<?php

declare(strict_types=1);

/**
 * Prontidão para produção do NewDOC.
 *
 * Valida, sempre em diretório e banco SQLite temporários e isolados:
 *  1. segurança de configuração (document root, .env, CREDENTIALS_KEY, sessão e CSRF);
 *  2. volume e concorrência real entre processos PHP (sem "database is locked");
 *  3. ciclo completo de backup + restauração com documento criptografado.
 *
 * Garantias de isolamento:
 *  - DB_PATH, BACKUP_PATH e CREDENTIALS_KEY apontam para a pasta temporária durante toda a suíte
 *    e voltam ao valor anterior no final;
 *  - o backup é executado numa CÓPIA do projeto (app/, migrations, bin/backup.php), porque o
 *    BackupService lê documentos de NEWDOC_ROOT/storage/documents (caminho fixo);
 *  - só leitura de metadados (nome, tamanho, data) de storage/ real, para provar que nada mudou;
 *  - o conteúdo do .env real é lido apenas para validar configuração; nenhum valor é exibido.
 *
 * Nenhuma saída é enviada ao stdout antes do final: a sessão PHP em CLI falha se já houve saída.
 */

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\Audit;
use NewDoc\Config;
use NewDoc\CredentialCipher;
use NewDoc\Csrf;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Session;

// Volume (ajuste aqui se o servidor de produção for muito diferente).
const PR_COMPANIES = 300;
const PR_EXTENSIONS_PER_COMPANY = 8;
const PR_WORKLOAD_OPERATIONS = 400;
// Concorrência entre processos.
const PR_WRITER_PROCESSES = 4;
const PR_WRITES_PER_PROCESS = 60;
const PR_READER_PROCESSES = 3;
const PR_READS_PER_PROCESS = 150;
// Limites de tempo (generosos de propósito: disco lento e antivírus no Windows).
const PR_POPULATE_MAX_SECONDS = 30.0;
const PR_WORKLOAD_P95_MAX_MS = 500.0;
const PR_OPERATION_MAX_MS = 3000.0;
const PR_PROCESS_TIMEOUT_SECONDS = 120;
const PR_BACKUP_RESTORE_MAX_SECONDS = 180.0;

function prAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Prontidão para produção: ' . $message);
    }
}

function prParseEnv(string $path): array
{
    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($key === '') {
            continue;
        }
        if (
            strlen($value) >= 2
            && (($value[0] === '"' && $value[strlen($value) - 1] === '"')
                || ($value[0] === "'" && $value[strlen($value) - 1] === "'"))
        ) {
            $value = substr($value, 1, -1);
        }
        $values[$key] = $value;
    }

    return $values;
}

/** Normaliza para comparação: minúsculas, barras "/" e sem segmentos "." ou "..". */
function prNormalizePath(string $path): string
{
    $parts = [];
    foreach (explode('/', str_replace(chr(92), '/', strtolower($path))) as $segment) {
        if ($segment === '.') {
            continue;
        }
        if ($segment === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $segment;
    }

    return rtrim(implode('/', $parts), '/');
}

function prIsInside(string $path, string $directory): bool
{
    return str_starts_with(prNormalizePath($path) . '/', prNormalizePath($directory) . '/');
}

/** Mesma regra de Database::path() e BackupService::directory(): relativo = a partir da raiz. */
function prResolveConfiguredPath(string $configured, string $root): string
{
    $isAbsolute = str_starts_with($configured, DIRECTORY_SEPARATOR)
        || preg_match('/^[A-Za-z]:[\\\\\/]/', $configured) === 1;

    return $isAbsolute
        ? $configured
        : $root . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configured);
}

function prRemoveTreeOnce(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isLink() || $item->isFile()) {
            @unlink($item->getPathname());
        } elseif ($item->isDir()) {
            prRemoveTreeOnce($item->getPathname());
        }
    }
    @rmdir($path);
}

/** O Windows pode liberar handles SQLite/WAL alguns instantes depois do fechamento. */
function prRemoveTree(string $path): bool
{
    for ($attempt = 0; $attempt < 15; $attempt++) {
        prRemoveTreeOnce($path);
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        usleep(100000);
    }

    return !file_exists($path);
}

function prCopyTree(string $from, string $to): void
{
    if (!is_dir($to) && !mkdir($to, 0700, true) && !is_dir($to)) {
        throw new RuntimeException('Não foi possível criar a pasta temporária de teste.');
    }
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $item) {
        $target = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        if ($item->isDir() && !$item->isLink()) {
            prCopyTree($item->getPathname(), $target);
        } elseif ($item->isFile()) {
            prAssert(copy($item->getPathname(), $target), 'não foi possível copiar um arquivo para a cópia isolada do projeto.');
        }
    }
}

/** Metadados (nome, tamanho, data) de storage/ real: prova que o teste não o alterou. */
function prStorageSnapshot(string $root): array
{
    $storage = $root . DIRECTORY_SEPARATOR . 'storage';
    $snapshot = [];
    if (!is_dir($storage)) {
        return $snapshot;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $snapshot[substr($item->getPathname(), strlen($storage))] = ($item->isFile() ? $item->getSize() : 'dir') . '|' . $item->getMTime();
    }
    ksort($snapshot);

    return $snapshot;
}

function prPercentile(array $values, float $percentile): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $index = (int) ceil($percentile * count($values)) - 1;

    return (float) $values[max(0, min(count($values) - 1, $index))];
}

/**
 * Executa processos em paralelo com saída em arquivos (pipes não bloqueantes não funcionam no Windows).
 *
 * @param list<array{label:string,command:list<string>,cwd:?string}> $jobs
 * @return list<array{label:string,exit:int,stdout:string,stderr:string}>
 */
function prRunProcesses(array $jobs, string $directory, int $timeoutSeconds): array
{
    $running = [];
    foreach ($jobs as $index => $job) {
        $stdoutFile = $directory . DIRECTORY_SEPARATOR . 'job-' . $index . '.out';
        $stderrFile = $directory . DIRECTORY_SEPARATOR . 'job-' . $index . '.err';
        $process = proc_open(
            $job['command'],
            [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
            $job['cwd']
        );
        prAssert(is_resource($process), 'não foi possível iniciar o processo "' . $job['label'] . '".');
        fclose($pipes[0]);
        $running[$index] = [
            'process' => $process,
            'label' => $job['label'],
            'stdout' => $stdoutFile,
            'stderr' => $stderrFile,
            'exit' => null,
        ];
    }

    $deadline = microtime(true) + $timeoutSeconds;
    $timedOut = false;
    while (true) {
        $pending = 0;
        foreach (array_keys($running) as $index) {
            if ($running[$index]['exit'] !== null) {
                continue;
            }
            $status = proc_get_status($running[$index]['process']);
            if ($status['running']) {
                $pending++;
                continue;
            }
            // O código de saída só é confiável na primeira leitura após o término.
            $running[$index]['exit'] = (int) $status['exitcode'];
        }
        if ($pending === 0) {
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            foreach (array_keys($running) as $index) {
                if ($running[$index]['exit'] === null) {
                    proc_terminate($running[$index]['process']);
                    $running[$index]['exit'] = -2;
                }
            }
            break;
        }
        usleep(50000);
    }

    $results = [];
    foreach ($running as $entry) {
        proc_close($entry['process']);
        $results[] = [
            'label' => $entry['label'],
            'exit' => (int) $entry['exit'],
            'stdout' => (string) @file_get_contents($entry['stdout']),
            'stderr' => (string) @file_get_contents($entry['stderr']),
        ];
    }
    prAssert(!$timedOut, 'um processo excedeu ' . $timeoutSeconds . ' s (possível travamento do SQLite).');

    return $results;
}

/**
 * Impressão digital por tabela, independente da ordem das linhas (VACUUM pode renumerar rowid).
 *
 * @param list<string> $excludedTables
 * @return array<string,string>
 */
function prFingerprints(PDO $pdo, array $excludedTables = []): array
{
    $tables = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    $result = [];
    foreach ($tables as $table) {
        if (in_array($table, $excludedTables, true)) {
            continue;
        }
        $hashes = [];
        foreach ($pdo->query('SELECT * FROM "' . str_replace('"', '""', (string) $table) . '"') as $row) {
            $hashes[] = hash('sha256', serialize($row));
        }
        sort($hashes, SORT_STRING);
        $result[(string) $table] = count($hashes) . ':' . hash('sha256', implode('', $hashes));
    }

    return $result;
}

/** @return list<string> hashes ordenados das linhas de uma tabela. */
function prRowHashes(PDO $pdo, string $table): array
{
    $hashes = [];
    foreach ($pdo->query('SELECT * FROM "' . str_replace('"', '""', $table) . '"') as $row) {
        $hashes[] = hash('sha256', serialize($row));
    }
    sort($hashes, SORT_STRING);

    return $hashes;
}

function prOpenSqlite(string $path): PDO
{
    return new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

// ---------------------------------------------------------------------------------------------
// 1. Segurança de configuração
// ---------------------------------------------------------------------------------------------

function prCheckSecurityConfiguration(string $root, array &$warnings): string
{
    prAssert(PHP_VERSION_ID >= 80300, 'PHP 8.3 ou superior é necessário (versão atual: ' . PHP_VERSION . ').');
    foreach (['pdo_sqlite', 'sodium', 'fileinfo'] as $extension) {
        prAssert(extension_loaded($extension), 'a extensão PHP "' . $extension . '" não está habilitada.');
    }

    // 1.1 Nada sensível dentro do document root (public/).
    $public = $root . DIRECTORY_SEPARATOR . 'public';
    prAssert(is_dir($public), 'a pasta public/ (document root) não foi encontrada.');
    $forbiddenFile = '/\A(?:\.env.*|.*\.(?:sqlite3?|sqlite-wal|sqlite-shm|db|enc|partial|sql|bak|key|pem|log))\z/i';
    $forbiddenDirectories = ['backups', 'backup', 'documents', 'database', 'storage', '.git'];
    $violations = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($public) + 1);
        if ($item->isLink()) {
            $violations[] = $relative . ' (link simbólico)';
        } elseif ($item->isDir()) {
            if (in_array(strtolower($item->getFilename()), $forbiddenDirectories, true)) {
                $violations[] = $relative . ' (pasta sensível)';
            }
        } elseif (preg_match($forbiddenFile, $item->getFilename()) === 1) {
            $violations[] = $relative;
        }
    }
    prAssert($violations === [], 'itens sensíveis dentro de public/: ' . implode(', ', $violations));

    // 1.2 Arquivo .env presente e caminhos configurados fora de public/.
    $envFile = $root . DIRECTORY_SEPARATOR . '.env';
    prAssert(is_file($envFile), 'o arquivo .env não existe em ' . $root . ' (copie .env.example e configure).');
    $env = prParseEnv($envFile);

    $databasePath = prResolveConfiguredPath($env['DB_PATH'] ?? 'storage/database/newdoc.sqlite', $root);
    $backupPath = prResolveConfiguredPath($env['BACKUP_PATH'] ?? 'storage/backups', $root);
    $documentsPath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'documents';
    prAssert(!prIsInside($databasePath, $public), 'DB_PATH aponta para dentro de public/.');
    prAssert(!prIsInside($backupPath, $public), 'BACKUP_PATH aponta para dentro de public/.');
    prAssert(!prIsInside($documentsPath, $public), 'a pasta de documentos criptografados está dentro de public/.');
    prAssert(
        !prIsInside(dirname($databasePath), $backupPath),
        'BACKUP_PATH é igual a uma pasta que contém o banco de dados; separe backup e banco.'
    );

    // 1.3 CREDENTIALS_KEY: presente, Base64 de 32 bytes e com entropia mínima (valor nunca exibido).
    $configuredKey = (string) ($env['CREDENTIALS_KEY'] ?? '');
    prAssert($configuredKey !== '', 'CREDENTIALS_KEY está vazia no .env (use php bin/generate-credentials-key.php).');
    $rawKey = base64_decode($configuredKey, true);
    prAssert(
        $rawKey !== false && strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'CREDENTIALS_KEY deve ser Base64 de exatamente ' . SODIUM_CRYPTO_SECRETBOX_KEYBYTES . ' bytes.'
    );
    prAssert(strlen(count_chars($rawKey, 3)) >= 16, 'CREDENTIALS_KEY tem entropia insuficiente (parece uma chave de exemplo).');

    // 1.4 Modo de execução.
    prAssert(
        !filter_var($env['APP_DEBUG'] ?? 'false', FILTER_VALIDATE_BOOL),
        'APP_DEBUG está ativo no .env; desative antes de ir para produção.'
    );
    if (in_array(strtolower($env['APP_ENV'] ?? 'local'), ['local', 'dev', 'development', 'testing'], true)) {
        $warnings[] = 'APP_ENV=' . ($env['APP_ENV'] ?? 'local') . ' no .env; confirme se este é o ambiente de produção.';
    }
    if (!filter_var($env['SESSION_SECURE_COOKIE'] ?? 'false', FILTER_VALIDATE_BOOL)) {
        $warnings[] = 'SESSION_SECURE_COOKIE=false: habilite quando o sistema for servido por HTTPS.';
    }

    // 1.5 .gitignore protege segredos e dados.
    $gitignore = $root . DIRECTORY_SEPARATOR . '.gitignore';
    prAssert(is_file($gitignore), '.gitignore não encontrado.');
    $ignored = array_map('trim', file($gitignore, FILE_IGNORE_NEW_LINES) ?: []);
    foreach (['.env', '/storage/database/*', '/storage/documents/*', '/storage/backups/*'] as $required) {
        prAssert(in_array($required, $ignored, true), '.gitignore não contém "' . $required . '".');
    }

    return 'OK: segurança de configuração — public/ sem .env/SQLite/backups/.enc, caminhos fora do document root, CREDENTIALS_KEY de 32 bytes com entropia, APP_DEBUG desligado e .gitignore protegendo dados.';
}

function prCheckSessionAndCsrf(): string
{
    prAssert(session_status() === PHP_SESSION_NONE, 'já existe sessão ativa antes do teste.');

    Session::start();
    try {
        $parameters = session_get_cookie_params();
        prAssert($parameters['httponly'] === true, 'o cookie de sessão deve ser HttpOnly.');
        prAssert(strtolower((string) ($parameters['samesite'] ?? '')) === 'lax', 'o cookie de sessão deve usar SameSite=Lax.');
        prAssert((int) $parameters['lifetime'] === 0, 'o cookie de sessão deve expirar ao fechar o navegador.');
        prAssert(
            $parameters['secure'] === Config::bool('SESSION_SECURE_COOKIE', false),
            'o atributo Secure do cookie deve seguir SESSION_SECURE_COOKIE.'
        );
        prAssert(ini_get('session.use_strict_mode') === '1', 'session.use_strict_mode deve estar ativo.');
        prAssert(ini_get('session.use_only_cookies') === '1', 'session.use_only_cookies deve estar ativo.');
        prAssert(session_name() === 'NEWDOCSESSID', 'o nome da sessão deve ser NEWDOCSESSID.');

        $token = Csrf::token();
        prAssert(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 'o token CSRF deve ter 256 bits em hexadecimal.');
        prAssert(Csrf::token() === $token, 'o token CSRF deve permanecer estável dentro da sessão.');
        prAssert(Csrf::verify($token), 'o token CSRF válido deve ser aceito.');
        foreach ([null, '', substr($token, 0, 63), $token . '0', strrev($token)] as $invalid) {
            prAssert(!Csrf::verify($invalid), 'token CSRF inválido não pode ser aceito.');
        }
    } finally {
        Session::destroy();
    }

    // Expiração por inatividade: sessão antiga perde dados e recebe novo identificador.
    Session::start();
    $oldId = session_id();
    $_SESSION['user'] = ['id' => 1, 'name' => 'Usuário fictício', 'role' => 'viewer'];
    $_SESSION['_csrf'] = str_repeat('a', 64);
    $_SESSION['_last_activity'] = time() - 1900;
    session_write_close();
    session_id($oldId);
    Session::start();
    try {
        prAssert(session_id() !== $oldId, 'a sessão expirada deve receber novo identificador.');
        prAssert(!isset($_SESSION['user']), 'a sessão expirada não pode manter o usuário autenticado.');
        prAssert(!Csrf::verify(str_repeat('a', 64)), 'a sessão expirada não pode manter o token CSRF antigo.');
    } finally {
        Session::destroy();
    }

    return 'OK: sessão e CSRF — cookie HttpOnly/SameSite=Lax/sem persistência, modo estrito, token de 256 bits rejeitando valores inválidos e expiração de 30 min renovando a sessão.';
}

function prCheckHttpProtections(): string
{
    $previousSession = $_SESSION ?? [];
    $previousServer = $_SERVER;
    $previousPost = $_POST;
    try {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        MigrationRunner::migrate($pdo);
        $application = new Application($pdo);
        $token = bin2hex(random_bytes(32));
        $viewer = ['id' => 1, 'name' => 'Visualizador fictício', 'role' => 'viewer'];
        $dispatch = static function (string $method, string $uri, array $session, array $post) use ($application) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $_SERVER['REQUEST_URI'] = $uri;
            $_SESSION = $session;
            $_POST = $post;

            return $application->handle();
        };

        $response = $dispatch('POST', '/empresas', ['_csrf' => $token, 'user' => $viewer], []);
        prAssert($response->status === 419, 'POST sem token CSRF deve retornar 419.');
        $response = $dispatch('POST', '/empresas', ['_csrf' => $token, 'user' => $viewer], ['_csrf' => 'x' . $token]);
        prAssert($response->status === 419, 'POST com token CSRF incorreto deve retornar 419.');
        $response = $dispatch('POST', '/empresas', ['_csrf' => $token], ['_csrf' => $token]);
        prAssert(
            $response->status === 303 && ($response->headers['Location'] ?? '') === '/login',
            'POST com CSRF válido, porém anônimo, deve redirecionar para /login.'
        );
        $response = $dispatch('POST', '/empresas', ['_csrf' => $token, 'user' => $viewer], ['_csrf' => $token]);
        prAssert($response->status === 403, 'visualizador não pode criar empresa (esperado 403).');
        $response = $dispatch('GET', '/empresas', ['_csrf' => $token], []);
        prAssert($response->status === 303, 'rota protegida deve redirecionar anônimos.');
        $response = $dispatch('GET', '/.env', ['_csrf' => $token, 'user' => $viewer], []);
        prAssert(
            $response->status === 404 && !str_contains($response->body, 'CREDENTIALS_KEY'),
            'caminhos de arquivos sensíveis devem retornar 404 sem expor conteúdo.'
        );
    } finally {
        $_SESSION = $previousSession;
        $_SERVER = $previousServer;
        $_POST = $previousPost;
    }

    return 'OK: proteção HTTP — POST sem/ com token inválido retorna 419, anônimo vai para /login, visualizador recebe 403 e /.env retorna 404.';
}

// ---------------------------------------------------------------------------------------------
// 2. Volume e concorrência
// ---------------------------------------------------------------------------------------------

function prPopulateVolume(PDO $pdo): array
{
    $now = date('Y-m-d H:i:s');
    $company = $pdo->prepare(
        'INSERT INTO companies (name, cnpj, contract_status, created_at, updated_at)
         VALUES (:name, :cnpj, :status, :created, :updated)'
    );
    $instance = $pdo->prepare(
        'INSERT INTO newsic_instances (company_id, server_name, status, created_at, updated_at)
         VALUES (:company_id, :server_name, :status, :created, :updated)'
    );
    $extension = $pdo->prepare(
        'INSERT INTO newsic_extensions (newsic_instance_id, extension_number, status, created_at, updated_at)
         VALUES (:instance_id, :extension_number, :status, :created, :updated)'
    );
    $newbot = $pdo->prepare(
        'INSERT INTO newbot_instances (company_id, instance_name, status, created_at, updated_at)
         VALUES (:company_id, :instance_name, :status, :created, :updated)'
    );
    $document = $pdo->prepare(
        'INSERT INTO documents
            (company_id, original_filename, stored_filename, file_path, file_hash_sha256,
             file_size_bytes, document_type, created_at, updated_at)
         VALUES
            (:company_id, :original, :stored, :path, :hash, :size, :type, :created, :updated)'
    );
    $contractStatuses = ['ativo', 'inativo', 'inexistente'];
    $counts = ['companies' => 0, 'extensions' => 0, 'documents' => 0, 'audit' => 0];

    $pdo->beginTransaction();
    try {
        for ($i = 1; $i <= PR_COMPANIES; $i++) {
            $company->execute([
                'name' => sprintf('Empresa Teste %04d', $i),
                'cnpj' => sprintf('%014d', $i),
                'status' => $contractStatuses[$i % 3],
                'created' => $now,
                'updated' => $now,
            ]);
            $companyId = (int) $pdo->lastInsertId();
            $counts['companies']++;

            $instance->execute([
                'company_id' => $companyId,
                'server_name' => sprintf('IPBX %04d', $i),
                'status' => 'ativo',
                'created' => $now,
                'updated' => $now,
            ]);
            $instanceId = (int) $pdo->lastInsertId();
            for ($j = 1; $j <= PR_EXTENSIONS_PER_COMPANY; $j++) {
                $extension->execute([
                    'instance_id' => $instanceId,
                    'extension_number' => (string) (1000 + $j),
                    'status' => 'ativo',
                    'created' => $now,
                    'updated' => $now,
                ]);
                $counts['extensions']++;
            }

            $newbot->execute([
                'company_id' => $companyId,
                'instance_name' => sprintf('Newbot %04d', $i),
                'status' => 'ativo',
                'created' => $now,
                'updated' => $now,
            ]);

            if ($i % 2 === 0) {
                $stored = str_pad(dechex($i), 48, '0', STR_PAD_LEFT) . '.enc';
                $document->execute([
                    'company_id' => $companyId,
                    'original' => sprintf('planilha-%04d.xlsx', $i),
                    'stored' => $stored,
                    'path' => 'documents/' . $stored,
                    'hash' => hash('sha256', 'volume-documento-' . $i),
                    'size' => 1024 + $i,
                    'type' => 'newsic',
                    'created' => $now,
                    'updated' => $now,
                ]);
                $counts['documents']++;
            }

            Audit::record($pdo, 'criacao', 'companies', $companyId, 'record', $companyId);
            $counts['audit']++;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return $counts;
}

/** Leituras e gravações rápidas e seguidas no mesmo processo; devolve a latência de cada operação (ms). */
function prRunWorkload(PDO $pdo): array
{
    $latencies = [];
    $search = $pdo->prepare('SELECT id, name, contract_status FROM companies WHERE name LIKE :prefix ORDER BY name COLLATE NOCASE LIMIT 15');
    $detail = $pdo->prepare(
        'SELECT c.id, c.name, i.server_name, COUNT(e.id) AS extensions
         FROM companies c
         JOIN newsic_instances i ON i.company_id = c.id
         LEFT JOIN newsic_extensions e ON e.newsic_instance_id = i.id
         WHERE c.id = :id GROUP BY i.id'
    );
    $touch = $pdo->prepare('UPDATE companies SET updated_at = :updated WHERE id = :id');
    $verify = $pdo->prepare('SELECT updated_at FROM companies WHERE id = :id');
    $addExtension = $pdo->prepare(
        'INSERT INTO newsic_extensions (newsic_instance_id, extension_number, status, created_at, updated_at)
         VALUES (:instance_id, :extension_number, :status, :created, :updated)'
    );

    for ($i = 0; $i < PR_WORKLOAD_OPERATIONS; $i++) {
        $companyId = ($i % PR_COMPANIES) + 1;
        $started = hrtime(true);
        switch ($i % 4) {
            case 0:
                $search->execute(['prefix' => sprintf('Empresa Teste 0%d%%', $i % 3)]);
                $rows = $search->fetchAll();
                prAssert($rows !== [], 'a busca por nome não retornou empresas.');
                break;
            case 1:
                $detail->execute(['id' => $companyId]);
                $row = $detail->fetch();
                prAssert(is_array($row) && (int) $row['extensions'] >= PR_EXTENSIONS_PER_COMPANY, 'a leitura com junção devolveu dados incompletos.');
                break;
            case 2:
                $stamp = sprintf('2030-01-01 00:%02d:%02d', intdiv($i, 60) % 60, $i % 60);
                $touch->execute(['updated' => $stamp, 'id' => $companyId]);
                $verify->execute(['id' => $companyId]);
                prAssert($verify->fetchColumn() === $stamp, 'a gravação não ficou visível na leitura seguinte.');
                break;
            default:
                $pdo->beginTransaction();
                $addExtension->execute([
                    'instance_id' => $companyId,
                    'extension_number' => (string) (5000 + $i),
                    'status' => 'ativo',
                    'created' => date('Y-m-d H:i:s'),
                    'updated' => date('Y-m-d H:i:s'),
                ]);
                Audit::record($pdo, 'alteracao', 'newsic_extensions', null, 'record', $companyId);
                $pdo->commit();
        }
        $latencies[] = (hrtime(true) - $started) / 1e6;
    }

    return $latencies;
}

function prWorkerScript(): string
{
    return <<<'PHP'
<?php
declare(strict_types=1);

if ($argc !== 5) {
    fwrite(STDERR, "Uso inválido do worker.\n");
    exit(2);
}
[, $root, $role, $workerId, $iterations] = $argv;
require $root . '/bootstrap.php';

try {
    $pdo = NewDoc\Database::connection();
    $maxMs = 0.0;
    $started = hrtime(true);
    for ($i = 1; $i <= (int) $iterations; $i++) {
        $operationStarted = hrtime(true);
        if ($role === 'writer') {
            $now = date('Y-m-d H:i:s');
            $pdo->beginTransaction();
            $insert = $pdo->prepare(
                'INSERT INTO companies (name, contract_status, created_at, updated_at)
                 VALUES (:name, :status, :created, :updated)'
            );
            $insert->execute([
                'name' => sprintf('Concorrencia W%s #%04d', $workerId, $i),
                'status' => 'ativo',
                'created' => $now,
                'updated' => $now,
            ]);
            $companyId = (int) $pdo->lastInsertId();
            NewDoc\Audit::record($pdo, 'criacao', 'companies', $companyId, 'record', $companyId);
            $pdo->commit();
        } else {
            $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn();
            $statement = $pdo->prepare('SELECT id, name FROM companies WHERE name LIKE :prefix ORDER BY name COLLATE NOCASE LIMIT 15');
            $statement->execute(['prefix' => 'Empresa Teste 01%']);
            $statement->fetchAll();
        }
        $maxMs = max($maxMs, (hrtime(true) - $operationStarted) / 1e6);
    }
    echo json_encode([
        'role' => $role,
        'worker' => $workerId,
        'operations' => (int) $iterations,
        'max_ms' => round($maxMs, 2),
        'total_ms' => round((hrtime(true) - $started) / 1e6, 2),
    ]);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n");
    exit(1);
}
PHP;
}

/** @return array{0:string,1:string} linhas de resultado de volume e de concorrência */
function prCheckVolumeAndConcurrency(string $root, string $workspace): array
{
    $directory = $workspace . DIRECTORY_SEPARATOR . 'volume';
    prAssert(mkdir($directory, 0700, true), 'não foi possível criar a pasta temporária do teste de volume.');
    $databasePath = $directory . DIRECTORY_SEPARATOR . 'volume.sqlite';
    putenv('DB_PATH=' . $databasePath);
    Database::resetConnection();

    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);

    $populateStarted = hrtime(true);
    $counts = prPopulateVolume($pdo);
    $populateSeconds = (hrtime(true) - $populateStarted) / 1e9;
    prAssert($populateSeconds < PR_POPULATE_MAX_SECONDS, sprintf(
        'popular %d empresas levou %.1f s (limite %.0f s).',
        PR_COMPANIES,
        $populateSeconds,
        PR_POPULATE_MAX_SECONDS
    ));
    prAssert(
        (int) $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === PR_COMPANIES
        && (int) $pdo->query('SELECT COUNT(*) FROM newsic_extensions')->fetchColumn() === $counts['extensions']
        && (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn() === $counts['documents'],
        'as contagens após a carga não conferem com o esperado.'
    );

    $latencies = prRunWorkload($pdo);
    $p95 = prPercentile($latencies, 0.95);
    $maxLatency = max($latencies);
    prAssert($p95 < PR_WORKLOAD_P95_MAX_MS, sprintf('p95 das operações = %.1f ms (limite %.0f ms).', $p95, PR_WORKLOAD_P95_MAX_MS));
    prAssert($maxLatency < PR_OPERATION_MAX_MS, sprintf('operação mais lenta = %.1f ms (limite %.0f ms).', $maxLatency, PR_OPERATION_MAX_MS));
    $baselineCompanies = (int) $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn();
    $baselineAudit = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    $pdo = null;
    Database::resetConnection();

    $volumeLine = sprintf(
        'OK: volume — %d empresas, %d ramais, %d documentos e %d auditorias em %.1f s; %d operações seguidas com média %.1f ms, p95 %.1f ms e máxima %.1f ms.',
        $counts['companies'],
        $counts['extensions'],
        $counts['documents'],
        $counts['audit'],
        $populateSeconds,
        count($latencies),
        array_sum($latencies) / count($latencies),
        $p95,
        $maxLatency
    );

    // Concorrência real: vários processos PHP escrevendo e lendo ao mesmo tempo no mesmo arquivo.
    $workerPath = $directory . DIRECTORY_SEPARATOR . 'worker.php';
    prAssert(file_put_contents($workerPath, prWorkerScript()) !== false, 'não foi possível gravar o worker de concorrência.');
    $jobs = [];
    for ($w = 1; $w <= PR_WRITER_PROCESSES; $w++) {
        $jobs[] = ['label' => 'gravador ' . $w, 'cwd' => null, 'command' => [PHP_BINARY, $workerPath, $root, 'writer', (string) $w, (string) PR_WRITES_PER_PROCESS]];
    }
    for ($r = 1; $r <= PR_READER_PROCESSES; $r++) {
        $jobs[] = ['label' => 'leitor ' . $r, 'cwd' => null, 'command' => [PHP_BINARY, $workerPath, $root, 'reader', (string) $r, (string) PR_READS_PER_PROCESS]];
    }
    $concurrencyStarted = hrtime(true);
    $results = prRunProcesses($jobs, $directory, PR_PROCESS_TIMEOUT_SECONDS);
    $concurrencySeconds = (hrtime(true) - $concurrencyStarted) / 1e9;

    $worstMs = 0.0;
    foreach ($results as $result) {
        $combined = $result['stdout'] . "\n" . $result['stderr'];
        prAssert(
            $result['exit'] === 0,
            'o processo ' . $result['label'] . ' falhou (código ' . $result['exit'] . '): ' . trim($result['stderr'] . ' ' . $result['stdout'])
        );
        prAssert(
            !str_contains(strtolower($combined), 'locked') && !str_contains(strtolower($combined), 'sqlstate'),
            'o processo ' . $result['label'] . ' relatou bloqueio ou erro SQL: ' . trim($combined)
        );
        $report = json_decode(trim($result['stdout']), true);
        prAssert(is_array($report) && isset($report['max_ms'], $report['operations']), 'o processo ' . $result['label'] . ' não devolveu relatório válido.');
        $worstMs = max($worstMs, (float) $report['max_ms']);
    }
    prAssert($worstMs < PR_OPERATION_MAX_MS, sprintf('operação mais lenta sob concorrência = %.1f ms (limite %.0f ms).', $worstMs, PR_OPERATION_MAX_MS));

    $expectedWrites = PR_WRITER_PROCESSES * PR_WRITES_PER_PROCESS;
    $verification = prOpenSqlite($databasePath);
    prAssert(
        (int) $verification->query('SELECT COUNT(*) FROM companies')->fetchColumn() === $baselineCompanies + $expectedWrites,
        'houve gravações perdidas em companies sob concorrência.'
    );
    prAssert(
        (int) $verification->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn() === $baselineAudit + $expectedWrites,
        'houve gravações perdidas em audit_logs sob concorrência.'
    );
    prAssert($verification->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'integrity_check falhou após a concorrência.');
    prAssert($verification->query('PRAGMA foreign_key_check')->fetch() === false, 'foreign_key_check encontrou violações após a concorrência.');
    $verification = null;

    $concurrencyLine = sprintf(
        'OK: concorrência — %d gravadores x %d transações e %d leitores x %d consultas em paralelo, sem "database is locked", sem gravações perdidas, integridade preservada; %.1f s no total e operação mais lenta de %.1f ms.',
        PR_WRITER_PROCESSES,
        PR_WRITES_PER_PROCESS,
        PR_READER_PROCESSES,
        PR_READS_PER_PROCESS,
        $concurrencySeconds,
        $worstMs
    );

    return [$volumeLine, $concurrencyLine];
}

// ---------------------------------------------------------------------------------------------
// 3. Backup + restauração
// ---------------------------------------------------------------------------------------------

/** @return array{documents:array<string,string>,secrets:array<string,string>,companies:int} */
function prSeedBackupDataset(PDO $pdo, string $documentsDirectory): array
{
    $now = date('Y-m-d H:i:s');
    $documents = [
        'texto acentuado' => 'Documento técnico CONFIDENCIAL-NEWDOC-ALFA — ação, configuração, ramal 101 e senha do administrador.',
        'um byte' => 'x',
        'texto 4 KB' => str_repeat("Linha de configuração do PABX 2026 — ramais, URA e troncos.\n", 70),
        'binario 300 KB' => random_bytes(300 * 1024),
        'binario 1,5 MB' => random_bytes((int) (1.5 * 1024 * 1024)),
    ];
    $companyInsert = $pdo->prepare(
        'INSERT INTO companies (name, cnpj, contract_status, created_at, updated_at)
         VALUES (:name, :cnpj, :status, :created, :updated)'
    );
    $instanceInsert = $pdo->prepare(
        'INSERT INTO newsic_instances (company_id, server_name, status, web_password_encrypted, created_at, updated_at)
         VALUES (:company_id, :server_name, :status, :credential, :created, :updated)'
    );
    $documentInsert = $pdo->prepare(
        'INSERT INTO documents
            (company_id, original_filename, stored_filename, file_path, file_hash_sha256,
             file_size_bytes, document_type, created_at, updated_at)
         VALUES
            (:company_id, :original, :stored, :path, :hash, :size, :type, :created, :updated)'
    );

    $expected = ['documents' => [], 'secrets' => [], 'companies' => 0];
    $firstCompanyId = 0;
    $pdo->beginTransaction();
    try {
        for ($i = 1; $i <= 40; $i++) {
            $companyInsert->execute([
                'name' => sprintf('Ação Telecomunicações Ltda %02d', $i),
                'cnpj' => sprintf('%014d', 9000 + $i),
                'status' => 'ativo',
                'created' => $now,
                'updated' => $now,
            ]);
            $companyId = (int) $pdo->lastInsertId();
            $firstCompanyId = $firstCompanyId === 0 ? $companyId : $firstCompanyId;
            // Espaços nas pontas e acentos: a credencial deve voltar exatamente igual.
            $secret = sprintf('  Senha-Web-Teste-%02d: ação@2026  ', $i);
            $instanceInsert->execute([
                'company_id' => $companyId,
                'server_name' => sprintf('IPBX restauração %02d', $i),
                'status' => 'ativo',
                'credential' => CredentialCipher::encrypt($secret),
                'created' => $now,
                'updated' => $now,
            ]);
            $expected['secrets'][sprintf('IPBX restauração %02d', $i)] = $secret;
            Audit::record($pdo, 'alteracao', 'newsic_instances', (int) $pdo->lastInsertId(), 'web_password', $companyId, true);
            $expected['companies']++;
        }

        $index = 0;
        foreach ($documents as $label => $plain) {
            $index++;
            $stored = bin2hex(random_bytes(24)) . '.enc';
            $encrypted = CredentialCipher::encrypt($plain);
            prAssert(
                file_put_contents($documentsDirectory . DIRECTORY_SEPARATOR . $stored, $encrypted, LOCK_EX) === strlen($encrypted),
                'não foi possível gravar o documento criptografado de teste (' . $label . ').'
            );
            $documentInsert->execute([
                'company_id' => $firstCompanyId + ($index % 5),
                'original' => 'documento-' . $index . '.bin',
                'stored' => $stored,
                'path' => 'documents/' . $stored,
                'hash' => hash('sha256', $plain),
                'size' => strlen($plain),
                'type' => $index % 2 === 0 ? 'outro' : 'newsic',
                'created' => $now,
                'updated' => $now,
            ]);
            Audit::record($pdo, 'criacao', 'documents', (int) $pdo->lastInsertId(), 'record', $firstCompanyId);
            $expected['documents'][$stored] = $plain;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return $expected;
}

function prCheckBackupAndRestore(string $root, string $workspace, string $key): string
{
    $startedAt = hrtime(true);
    $base = $workspace . DIRECTORY_SEPARATOR . 'backup-cycle';
    $mirror = $base . DIRECTORY_SEPARATOR . 'projeto-isolado';
    $sourceDirectory = $base . DIRECTORY_SEPARATOR . 'origem';
    $backupDirectory = $base . DIRECTORY_SEPARATOR . 'backups';
    $restoreRoot = $base . DIRECTORY_SEPARATOR . 'restaurado';
    $jobsDirectory = $base . DIRECTORY_SEPARATOR . 'saidas';
    foreach ([$sourceDirectory, $backupDirectory, $jobsDirectory, $mirror . DIRECTORY_SEPARATOR . 'bin', $mirror . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'documents'] as $directory) {
        prAssert(mkdir($directory, 0700, true), 'não foi possível criar a pasta temporária ' . basename($directory) . '.');
    }

    // Cópia isolada do projeto: o BackupService lê NEWDOC_ROOT/storage/documents (caminho fixo).
    prCopyTree($root . DIRECTORY_SEPARATOR . 'app', $mirror . DIRECTORY_SEPARATOR . 'app');
    prCopyTree($root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations', $mirror . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    prAssert(copy($root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'backup.php', $mirror . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'backup.php'), 'não foi possível copiar bin/backup.php.');
    prAssert(copy($root . DIRECTORY_SEPARATOR . 'bootstrap.php', $mirror . DIRECTORY_SEPARATOR . 'bootstrap.php'), 'não foi possível copiar bootstrap.php.');

    $sourcePath = $sourceDirectory . DIRECTORY_SEPARATOR . 'newdoc.sqlite';
    putenv('DB_PATH=' . $sourcePath);
    putenv('BACKUP_PATH=' . $backupDirectory);
    putenv('CREDENTIALS_KEY=' . $key);
    Database::resetConnection();

    $documentsDirectory = $mirror . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'documents';
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $expected = prSeedBackupDataset($pdo, $documentsDirectory);
    $pdo = null;
    Database::resetConnection();

    $beforeBackup = prOpenSqlite($sourcePath);
    $sourceFingerprints = prFingerprints($beforeBackup, ['system_backup_runs']);
    $sourceSchema = $beforeBackup->query("SELECT type, name, tbl_name, COALESCE(sql, '') FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name")->fetchAll(PDO::FETCH_NUM);
    $sourceAuditHashes = prRowHashes($beforeBackup, 'audit_logs');
    $beforeBackup = null;
    prAssert(($sourceFingerprints['documents'] ?? '') !== '' && str_starts_with($sourceFingerprints['documents'], count($expected['documents']) . ':'), 'a base de origem não contém os documentos de teste.');

    // Backup pelo comando real (bin/backup.php -> BackupService), incluindo documentos criptografados.
    $results = prRunProcesses(
        [['label' => 'backup', 'cwd' => $mirror, 'command' => [PHP_BINARY, $mirror . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'backup.php']]],
        $jobsDirectory,
        PR_PROCESS_TIMEOUT_SECONDS
    );
    $backupRun = $results[0];
    prAssert($backupRun['exit'] === 0, 'o comando de backup falhou: ' . trim($backupRun['stderr'] . ' ' . $backupRun['stdout']));
    prAssert(str_contains($backupRun['stdout'], 'Integridade SQLite: OK'), 'o backup não informou integridade validada.');
    prAssert(str_contains($backupRun['stdout'], 'Cópia dos documentos criptografados'), 'o backup não copiou os documentos criptografados.');
    prAssert(!str_contains($backupRun['stdout'] . $backupRun['stderr'], $key), 'a saída do backup expõe a CREDENTIALS_KEY.');

    $backups = glob($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [];
    prAssert(count($backups) === 1, 'deveria existir exatamente um backup SQLite.');
    $backupFile = $backups[0];
    $backupDocuments = $backupFile . '.documents';
    prAssert(is_dir($backupDocuments), 'a pasta de documentos do backup não existe.');
    prAssert(glob($backupDirectory . DIRECTORY_SEPARATOR . '*.partial') === [] && glob($backupDocuments . '.partial') === [], 'restaram arquivos parciais do backup.');

    $historyConnection = prOpenSqlite($sourcePath);
    $run = $historyConnection->query('SELECT status, source_mode, filename FROM system_backup_runs ORDER BY id DESC LIMIT 1')->fetch();
    $historyConnection = null;
    prAssert(
        is_array($run) && $run['status'] === 'success' && $run['source_mode'] === 'cli' && $run['filename'] === basename($backupFile),
        'o histórico de backups não registrou a execução bem-sucedida.'
    );

    // O backup não pode conter a chave nem texto puro de documentos ou credenciais.
    $backupBytes = (string) file_get_contents($backupFile);
    prAssert(!str_contains($backupBytes, $key), 'o arquivo SQLite do backup contém a CREDENTIALS_KEY.');
    prAssert(!str_contains($backupBytes, 'Senha-Web-Teste'), 'o backup contém credencial em texto puro.');
    $backupBytes = '';
    foreach ($expected['documents'] as $stored => $plain) {
        $copied = $backupDocuments . DIRECTORY_SEPARATOR . $stored;
        prAssert(is_file($copied), 'documento ausente na pasta de backup: ' . $stored);
        $encryptedBytes = (string) file_get_contents($copied);
        prAssert(!str_contains($encryptedBytes, 'CONFIDENCIAL-NEWDOC-ALFA') && !str_contains($encryptedBytes, $key), 'documento do backup não está criptografado.');
        prAssert(hash_file('sha256', $copied) === hash_file('sha256', $documentsDirectory . DIRECTORY_SEPARATOR . $stored), 'o documento copiado difere do original criptografado.');
    }
    prAssert(count(glob($backupDocuments . DIRECTORY_SEPARATOR . '*.enc') ?: []) === count($expected['documents']), 'o backup tem quantidade diferente de documentos.');

    // Instância limpa e separada: cópia isolada do projeto, banco recém-migrado e uma pasta de documentos
    // com dados antigos, que a restauração real precisa substituir e preservar no backup pré-restauração.
    $cleanDatabaseDirectory = $restoreRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'database';
    $cleanDocumentsDirectory = $restoreRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'documents';
    $cleanBackupDirectory = $restoreRoot . DIRECTORY_SEPARATOR . 'backups';
    foreach ([$restoreRoot . DIRECTORY_SEPARATOR . 'bin', $cleanDatabaseDirectory, $cleanDocumentsDirectory, $cleanBackupDirectory] as $directory) {
        prAssert(mkdir($directory, 0700, true), 'não foi possível criar a instância limpa (' . basename($directory) . ').');
    }
    prCopyTree($root . DIRECTORY_SEPARATOR . 'app', $restoreRoot . DIRECTORY_SEPARATOR . 'app');
    prCopyTree($root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations', $restoreRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    prAssert(copy($root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'restore.php', $restoreRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'restore.php'), 'não foi possível copiar bin/restore.php.');
    prAssert(copy($root . DIRECTORY_SEPARATOR . 'bootstrap.php', $restoreRoot . DIRECTORY_SEPARATOR . 'bootstrap.php'), 'não foi possível copiar bootstrap.php para a instância limpa.');

    $cleanDatabase = $cleanDatabaseDirectory . DIRECTORY_SEPARATOR . 'newdoc.sqlite';
    $staleName = bin2hex(random_bytes(24)) . '.enc';
    $staleContent = CredentialCipher::encrypt('Documento anterior que a restauração deve substituir.');
    prAssert(
        file_put_contents($cleanDocumentsDirectory . DIRECTORY_SEPARATOR . $staleName, $staleContent) === strlen($staleContent),
        'não foi possível gravar o documento anterior da instância limpa.'
    );
    $staleCompany = 'Empresa anterior (deve ser substituída)';
    putenv('DB_PATH=' . $cleanDatabase);
    putenv('BACKUP_PATH=' . $cleanBackupDirectory);
    Database::resetConnection();
    $clean = Database::connection();
    MigrationRunner::migrate($clean);
    $cleanNow = date('Y-m-d H:i:s');
    $clean->prepare('INSERT INTO companies (name, contract_status, created_at, updated_at) VALUES (:name, :status, :created, :updated)')
        ->execute(['name' => $staleCompany, 'status' => 'ativo', 'created' => $cleanNow, 'updated' => $cleanNow]);
    $clean = null;
    Database::resetConnection();

    $runRestore = static function (string $label, string $sourceDirectory, string $filename, string $restoreKey) use ($restoreRoot, $cleanDatabase, $cleanBackupDirectory, $jobsDirectory, $key): array {
        putenv('DB_PATH=' . $cleanDatabase);
        putenv('BACKUP_PATH=' . $cleanBackupDirectory);
        putenv('CREDENTIALS_KEY=' . $restoreKey);
        try {
            return prRunProcesses(
                [['label' => $label, 'cwd' => $restoreRoot, 'command' => [PHP_BINARY, $restoreRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'restore.php', $sourceDirectory, $filename]]],
                $jobsDirectory,
                PR_PROCESS_TIMEOUT_SECONDS
            )[0];
        } finally {
            putenv('CREDENTIALS_KEY=' . $key);
        }
    };
    $assertCleanInstanceIntact = static function (string $context) use ($cleanDatabase, $cleanDocumentsDirectory, $cleanBackupDirectory, $staleName, $staleCompany): void {
        $connection = prOpenSqlite($cleanDatabase);
        $integrity = $connection->query('PRAGMA integrity_check')->fetchColumn();
        $companies = $connection->query('SELECT name FROM companies')->fetchAll(PDO::FETCH_COLUMN);
        $connection = null;
        prAssert($integrity === 'ok', $context . ': a instância limpa ficou corrompida.');
        prAssert($companies === [$staleCompany], $context . ': a instância limpa foi alterada por uma restauração recusada.');
        prAssert(
            array_map('basename', glob($cleanDocumentsDirectory . DIRECTORY_SEPARATOR . '*') ?: []) === [$staleName],
            $context . ': os documentos da instância limpa foram alterados por uma restauração recusada.'
        );
        prAssert(glob($cleanBackupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*') === [], $context . ': uma restauração recusada não deveria gerar backup pré-restauração.');
    };

    // (a) Chave errada: a restauração real precisa recusar e deixar a instância limpa intacta.
    $wrongKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $attempt = $runRestore('restauração com chave errada', $backupDirectory, basename($backupFile), $wrongKey);
    prAssert($attempt['exit'] !== 0, 'a restauração com CREDENTIALS_KEY incorreta deveria ser recusada.');
    prAssert(
        !str_contains($attempt['stdout'] . $attempt['stderr'], $wrongKey) && !str_contains($attempt['stdout'] . $attempt['stderr'], $key),
        'a saída da restauração recusada expõe uma chave.'
    );
    $assertCleanInstanceIntact('chave errada');

    // (b) Backup adulterado: um byte alterado num documento criptografado deve ser detectado antes de qualquer troca.
    $tamperDirectory = $base . DIRECTORY_SEPARATOR . 'backup-adulterado';
    prAssert(mkdir($tamperDirectory, 0700, true), 'não foi possível criar a pasta do backup adulterado.');
    $tamperedFile = $tamperDirectory . DIRECTORY_SEPARATOR . basename($backupFile);
    prAssert(copy($backupFile, $tamperedFile), 'não foi possível copiar o backup para adulteração.');
    prCopyTree($backupDocuments, $tamperedFile . '.documents');
    $victim = $tamperedFile . '.documents' . DIRECTORY_SEPARATOR . (string) array_key_first($expected['documents']);
    $victimBytes = (string) file_get_contents($victim);
    $position = intdiv(strlen($victimBytes), 2);
    $victimBytes[$position] = $victimBytes[$position] === 'A' ? 'B' : 'A';
    prAssert(file_put_contents($victim, $victimBytes) === strlen($victimBytes), 'não foi possível adulterar o documento de teste.');
    $tampered = $runRestore('restauração de backup adulterado', $tamperDirectory, basename($tamperedFile), $key);
    prAssert($tampered['exit'] !== 0, 'um backup com documento adulterado deveria ser recusado.');
    $assertCleanInstanceIntact('backup adulterado');

    // (c) Restauração real, com a chave correta, pelo comando bin/restore.php (RestoreService).
    $restore = $runRestore('restauração', $backupDirectory, basename($backupFile), $key);
    prAssert($restore['exit'] === 0, 'a restauração real falhou: ' . trim($restore['stderr'] . ' ' . $restore['stdout']));
    prAssert(str_contains($restore['stdout'], 'Restauração concluída: ' . basename($backupFile)), 'a restauração não confirmou o arquivo restaurado.');
    prAssert(
        str_contains($restore['stdout'], 'Documentos criptografados restaurados e verificados: ' . count($expected['documents'])),
        'a restauração não confirmou a quantidade de documentos verificados.'
    );
    prAssert(!str_contains($restore['stdout'] . $restore['stderr'], $key), 'a saída da restauração expõe a CREDENTIALS_KEY.');
    prAssert(preg_match('/pré-restauração: (newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite)/u', $restore['stdout'], $preRestoreMatch) === 1, 'a restauração não informou o backup pré-restauração.');

    // O estado anterior da instância precisa estar preservado no backup de segurança (rollback manual possível).
    $preRestoreFile = $cleanBackupDirectory . DIRECTORY_SEPARATOR . $preRestoreMatch[1];
    prAssert(is_file($preRestoreFile), 'o backup pré-restauração não foi criado.');
    $preRestoreConnection = prOpenSqlite($preRestoreFile);
    $preRestoreCompanies = $preRestoreConnection->query('SELECT name FROM companies')->fetchAll(PDO::FETCH_COLUMN);
    $preRestoreConnection = null;
    prAssert($preRestoreCompanies === [$staleCompany], 'o backup pré-restauração não preservou os dados anteriores da instância.');
    prAssert(is_file($preRestoreFile . '.documents' . DIRECTORY_SEPARATOR . $staleName), 'o backup pré-restauração não preservou os documentos anteriores.');

    $restoredPath = $cleanDatabase;
    $restoredDocumentsDirectory = $cleanDocumentsDirectory;
    $restored = prOpenSqlite($restoredPath);
    prAssert($restored->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'integrity_check falhou na instância restaurada.');
    prAssert($restored->query('PRAGMA foreign_key_check')->fetch() === false, 'foreign_key_check falhou na instância restaurada.');
    $restoredSchema = $restored->query("SELECT type, name, tbl_name, COALESCE(sql, '') FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name")->fetchAll(PDO::FETCH_NUM);
    prAssert($restoredSchema === $sourceSchema, 'o esquema restaurado difere do original.');
    // A restauração real acrescenta auditoria e histórico próprios; o restante precisa ser idêntico à origem.
    $restoredFingerprints = prFingerprints($restored, ['system_backup_runs', 'audit_logs']);
    $comparableSource = $sourceFingerprints;
    unset($comparableSource['audit_logs']);
    foreach ($comparableSource as $table => $fingerprint) {
        prAssert(($restoredFingerprints[$table] ?? null) === $fingerprint, 'a tabela "' . $table . '" restaurada não confere 100% com a origem.');
    }
    prAssert(array_keys($restoredFingerprints) === array_keys($comparableSource), 'o conjunto de tabelas restauradas difere do original.');
    $restoredAuditHashes = prRowHashes($restored, 'audit_logs');
    prAssert(array_diff($sourceAuditHashes, $restoredAuditHashes) === [], 'a auditoria da origem não foi preservada integralmente.');
    prAssert(count($restoredAuditHashes) === count($sourceAuditHashes) + 1, 'a restauração deveria acrescentar exatamente um registro de auditoria.');
    prAssert((int) $restored->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'restore_success'")->fetchColumn() === 1, 'a restauração não auditou o sucesso.');
    $lastRun = $restored->query('SELECT status, source_mode, filename FROM system_backup_runs ORDER BY id DESC LIMIT 1')->fetch();
    prAssert(
        is_array($lastRun) && $lastRun['status'] === 'success' && $lastRun['source_mode'] === 'restore' && $lastRun['filename'] === basename($backupFile),
        'o histórico não registrou a restauração bem-sucedida.'
    );
    $staleLeft = $restored->prepare('SELECT COUNT(*) FROM companies WHERE name = :name');
    $staleLeft->execute(['name' => $staleCompany]);
    prAssert((int) $staleLeft->fetchColumn() === 0, 'dados anteriores da instância sobreviveram à restauração.');
    $staleLeft = null;

    // Documentos restaurados: exatamente os do backup, sem sobras, e com conteúdo descriptografado idêntico.
    $restoredFiles = array_map('basename', glob($restoredDocumentsDirectory . DIRECTORY_SEPARATOR . '*') ?: []);
    $expectedFiles = array_keys($expected['documents']);
    sort($restoredFiles);
    sort($expectedFiles);
    prAssert($restoredFiles === $expectedFiles, 'os documentos restaurados não são exatamente os do backup (sobrou arquivo antigo ou faltou algum).');
    foreach ([$cleanDatabaseDirectory, dirname($cleanDocumentsDirectory)] as $directory) {
        foreach (scandir($directory) ?: [] as $entry) {
            prAssert(!str_contains($entry, '.restore-'), 'sobrou arquivo temporário da restauração: ' . $entry);
        }
    }
    $documentRows = $restored->query('SELECT stored_filename, file_hash_sha256, file_size_bytes FROM documents')->fetchAll();
    prAssert(count($documentRows) === count($expected['documents']), 'quantidade de documentos restaurados diferente da esperada.');
    foreach ($documentRows as $row) {
        $stored = (string) $row['stored_filename'];
        prAssert(isset($expected['documents'][$stored]), 'documento inesperado na instância restaurada.');
        $plain = CredentialCipher::decrypt((string) file_get_contents($restoredDocumentsDirectory . DIRECTORY_SEPARATOR . $stored));
        prAssert($plain === $expected['documents'][$stored], 'conteúdo descriptografado difere do original.');
        prAssert(hash('sha256', $plain) === $row['file_hash_sha256'], 'o hash SHA-256 do documento restaurado não confere.');
        prAssert(strlen($plain) === (int) $row['file_size_bytes'], 'o tamanho do documento restaurado não confere.');
    }
    $instanceRows = $restored->query('SELECT server_name, web_password_encrypted FROM newsic_instances')->fetchAll();
    prAssert(count($instanceRows) === count($expected['secrets']), 'quantidade de instâncias restauradas diferente da esperada.');
    foreach ($instanceRows as $row) {
        prAssert(
            CredentialCipher::decrypt((string) $row['web_password_encrypted']) === ($expected['secrets'][$row['server_name']] ?? null),
            'a credencial restaurada não volta exatamente igual (incluindo espaços e acentos).'
        );
    }
    $restored = null;

    // Sem a chave correta, nada é recuperável: a chave não pode estar no backup.
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $rejected = false;
    try {
        CredentialCipher::decrypt((string) file_get_contents($restoredDocumentsDirectory . DIRECTORY_SEPARATOR . array_key_first($expected['documents'])));
    } catch (RuntimeException) {
        $rejected = true;
    }
    putenv('CREDENTIALS_KEY=' . $key);
    prAssert($rejected, 'um documento restaurado foi descriptografado com chave incorreta.');

    // A instância restaurada precisa subir pela aplicação: sem migrations pendentes e com escrita.
    putenv('DB_PATH=' . $restoredPath);
    Database::resetConnection();
    $live = Database::connection();
    prAssert(MigrationRunner::migrate($live) === [], 'a instância restaurada tem migrations pendentes.');
    $before = (int) $live->query('SELECT COUNT(*) FROM companies')->fetchColumn();
    $now = date('Y-m-d H:i:s');
    $live->prepare('INSERT INTO companies (name, contract_status, created_at, updated_at) VALUES (:name, :status, :created, :updated)')
        ->execute(['name' => 'Empresa pós-restauração', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    Audit::record($live, 'criacao', 'companies', (int) $live->lastInsertId(), 'record', (int) $live->lastInsertId());
    prAssert((int) $live->query('SELECT COUNT(*) FROM companies')->fetchColumn() === $before + 1, 'a instância restaurada não aceitou novas gravações.');
    $live = null;
    Database::resetConnection();

    $seconds = (hrtime(true) - $startedAt) / 1e9;
    prAssert($seconds < PR_BACKUP_RESTORE_MAX_SECONDS, sprintf('backup + restauração levou %.1f s (limite %.0f s).', $seconds, PR_BACKUP_RESTORE_MAX_SECONDS));

    return sprintf(
        'OK: backup e restauração reais (bin/backup.php e bin/restore.php) — %d documentos criptografados (1 B a 1,5 MB) e %d credenciais restaurados com conteúdo 100%% idêntico, hash SHA-256 conferido, esquema e %d tabelas iguais à origem, dados anteriores substituídos e preservados no backup pré-restauração, chave ausente do backup, restauração recusada com chave errada ou documento adulterado sem alterar a instância e instância restaurada aceitando gravações (%.1f s).',
        count($expected['documents']),
        count($expected['secrets']),
        count($sourceFingerprints),
        $seconds
    );
}

// ---------------------------------------------------------------------------------------------
// Execução
// ---------------------------------------------------------------------------------------------

$root = NEWDOC_ROOT;
$warnings = [];
$lines = [];
$previousEnvironment = [];
foreach (['DB_PATH', 'BACKUP_PATH', 'CREDENTIALS_KEY', 'RESTORE_LOCK_PATH'] as $name) {
    $previousEnvironment[$name] = getenv($name);
}
$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-readiness-' . bin2hex(random_bytes(6));
$storageBefore = prStorageSnapshot($root);

try {
    if (!mkdir($workspace, 0700, true) && !is_dir($workspace)) {
        throw new RuntimeException('Não foi possível criar a pasta temporária da suíte.');
    }
    $testKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    // Qualquer acesso acidental a banco, backup ou chave cai na pasta temporária, nunca nos dados reais.
    putenv('CREDENTIALS_KEY=' . $testKey);
    putenv('DB_PATH=' . $workspace . DIRECTORY_SEPARATOR . 'guarda.sqlite');
    putenv('BACKUP_PATH=' . $workspace . DIRECTORY_SEPARATOR . 'guarda-backups');
    putenv('RESTORE_LOCK_PATH=' . $workspace . DIRECTORY_SEPARATOR . 'restore.lock');
    Database::resetConnection();

    $lines[] = prCheckSecurityConfiguration($root, $warnings);
    $lines[] = prCheckSessionAndCsrf();
    $lines[] = prCheckHttpProtections();
    [$volumeLine, $concurrencyLine] = prCheckVolumeAndConcurrency($root, $workspace);
    $lines[] = $volumeLine;
    $lines[] = $concurrencyLine;
    $lines[] = prCheckBackupAndRestore($root, $workspace, $testKey);

    prAssert(prStorageSnapshot($root) === $storageBefore, 'o storage/ real foi alterado durante o teste (deveria permanecer intacto).');
    $lines[] = 'OK: isolamento — banco, backups e documentos reais (storage/) não foram tocados; toda a escrita ficou em pasta temporária.';
} finally {
    Database::resetConnection();
    foreach ($previousEnvironment as $name => $value) {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        Session::destroy();
    }
    gc_collect_cycles();
    if (is_dir($workspace) && !prRemoveTree($workspace)) {
        fwrite(STDERR, '[AVISO] Não foi possível remover a pasta temporária: ' . $workspace . PHP_EOL);
    }
}

foreach ($warnings as $warning) {
    fwrite(STDERR, '[AVISO] ' . $warning . PHP_EOL);
}
echo implode(PHP_EOL, $lines) . PHP_EOL;
