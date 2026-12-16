<?php

declare(strict_types=1);

/**
 * Verificação de prontidão para produção.
 *
 * Executa apenas em workspace temporário; nunca aponta DB_PATH ou BACKUP_PATH
 * para os dados da instalação. Não faz requisições HTTP nem altera dados reais.
 *
 * Uso: php tests/production_readiness.php
 */

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Config;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;

function prExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function prRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        prRemoveTree($item->getPathname());
    }
    @rmdir($path);
}

function prElapsed(callable $callback): array
{
    $start = hrtime(true);
    $value = $callback();
    return [$value, (hrtime(true) - $start) / 1_000_000];
}

$root = dirname(__DIR__);
$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-readiness-' . bin2hex(random_bytes(8));
$dbPath = $workspace . DIRECTORY_SEPARATOR . 'load.sqlite';
$backupPath = $workspace . DIRECTORY_SEPARATOR . 'snapshot.sqlite';
$restorePath = $workspace . DIRECTORY_SEPARATOR . 'restored.sqlite';
$documentsPath = $workspace . DIRECTORY_SEPARATOR . 'documents';
$backupDocumentsPath = $workspace . DIRECTORY_SEPARATOR . 'snapshot.documents';
$restoreDocumentsPath = $workspace . DIRECTORY_SEPARATOR . 'restored.documents';
$envBefore = [];
foreach (['DB_PATH', 'BACKUP_PATH', 'CREDENTIALS_KEY', 'APP_ENV'] as $key) {
    $envBefore[$key] = getenv($key);
}
$oldErrorMode = ini_get('display_errors');
$checks = [];
$pdo = null;

try {
    prExpect(mkdir($workspace, 0700, true), 'Não foi possível criar workspace temporário.');
    mkdir($documentsPath, 0700, true);
    mkdir($backupDocumentsPath, 0700, true);
    mkdir($restoreDocumentsPath, 0700, true);

    // 1. Segurança: a aplicação deve publicar somente /public.
    $publicRoot = realpath($root . '/public');
    prExpect($publicRoot !== false && is_file($publicRoot . '/index.php'), 'Document root esperado em public/ não encontrado.');
    foreach ([
        '.env' => $root . '/.env',
        'SQLite' => $root . '/storage/database',
        'storage' => $root . '/storage',
        'backups' => $root . '/storage/backups',
    ] as $label => $path) {
        $real = realpath($path);
        prExpect($real === false || !str_starts_with($real . DIRECTORY_SEPARATOR, $publicRoot . DIRECTORY_SEPARATOR), $label . ' está dentro do document root.');
    }
    prExpect(!is_file($root . '/public/.env') && !is_dir($root . '/public/storage'), 'Há arquivo/diretório sensível publicado em public/.');
    $checks[] = 'Exposição: public/ é o document root; .env, SQLite, storage e backups ficam fora dele.';

    // A configuração real é inspecionada sem imprimir segredos.
    $envFile = $root . '/.env';
    $envText = is_file($envFile) ? (string) file_get_contents($envFile) : '';
    $keyValue = getenv('CREDENTIALS_KEY');
    if ($keyValue === false && preg_match('/^CREDENTIALS_KEY\s*=\s*(.*)$/m', $envText, $m) === 1) {
        $keyValue = trim(trim($m[1]), "'\" ");
    }
    $keyDecoded = is_string($keyValue) ? base64_decode($keyValue, true) : false;
    prExpect(is_string($keyDecoded) && strlen($keyDecoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'CREDENTIALS_KEY ausente ou inválida (esperado Base64 de 32 bytes).');
    prExpect(!in_array($keyValue, ['', 'changeme', 'secret', 'development'], true), 'CREDENTIALS_KEY usa valor fraco/padrão.');
    prExpect(preg_match('/^APP_ENV\s*=\s*production\s*$/mi', $envText) === 1 || getenv('APP_ENV') === 'production', 'APP_ENV precisa ser production para homologação final.');
    $checks[] = 'Configuração: chave Sodium Base64 válida e APP_ENV=production.';

    $csrfSource = (string) file_get_contents($root . '/app/Csrf.php');
    $sessionSource = (string) file_get_contents($root . '/app/Session.php');
    $passwordSource = (string) file_get_contents($root . '/app/PasswordPolicy.php');
    prExpect(str_contains($csrfSource, 'hash_equals') && str_contains($csrfSource, 'random_bytes'), 'Proteção CSRF não usa token aleatório e comparação constante.');
    prExpect(str_contains($sessionSource, "'httponly' => true") && str_contains($sessionSource, "'samesite' => 'Lax'") && str_contains($sessionSource, 'session.use_strict_mode'), 'Política de sessão incompleta.');
    prExpect(str_contains($passwordSource, '$length >= 6') && str_contains($passwordSource, '$length <= 12'), 'Política de senha não corresponde aos limites atualmente implementados (6–12).');
    prExpect((getenv('SESSION_SECURE_COOKIE') ?: 'false') === 'true' || preg_match('/^SESSION_SECURE_COOKIE\s*=\s*true\s*$/mi', $envText) === 1, 'SESSION_SECURE_COOKIE deve estar true em produção HTTPS.');
    $checks[] = 'Controles: CSRF, cookies HttpOnly/SameSite, strict session mode, política de senha e cookie Secure inspecionados.';

    // 2. Carga isolada com migrations reais.
    putenv('DB_PATH=' . $dbPath);
    putenv('BACKUP_PATH=' . $workspace);
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    putenv('APP_ENV=testing');
    Database::resetConnection();
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $now = date('Y-m-d H:i:s');

    $company = $pdo->prepare('INSERT INTO companies (name, contract_status, created_at, updated_at) VALUES (?, ?, ?, ?)');
    $companyIds = [];
    for ($i = 1; $i <= 300; $i++) {
        $company->execute([sprintf('Empresa Readiness %03d', $i), 'ativo', $now, $now]);
        $companyIds[] = (int) $pdo->lastInsertId();
    }

    $newsic = $pdo->prepare('INSERT INTO newsic_instances (company_id, server_name, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
    $newbot = $pdo->prepare('INSERT INTO newbot_instances (company_id, instance_name, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
    $newvoz = $pdo->prepare('INSERT INTO newvoz_lines (company_id, phone_number, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
    $document = $pdo->prepare('INSERT INTO documents (company_id, original_filename, stored_filename, file_path, file_hash_sha256, file_size_bytes, document_type, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $payload = random_bytes(4096);
    $encrypted = CredentialCipher::encrypt('credencial de teste isolado');
    for ($i = 0; $i < count($companyIds); $i++) {
        $id = $companyIds[$i];
        $newsic->execute([$id, 'IPBX ' . $i, 'ativo', $now, $now]);
        $newbot->execute([$id, 'Bot ' . $i, 'ativo', $now, $now]);
        $newvoz->execute([$id, '+551199' . str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'ativo', $now, $now]);
        $stored = sprintf('doc-%03d.enc', $i);
        $file = $documentsPath . DIRECTORY_SEPARATOR . $stored;
        file_put_contents($file, $encrypted);
        $document->execute([$id, 'arquivo-' . $i . '.txt', $stored, $file, hash('sha256', $payload . $i), strlen($payload), 'outro', $now, $now]);
    }

    [$counts, $queryMs] = prElapsed(static function () use ($pdo): array {
        return [
            'companies' => (int) $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn(),
            'newsic' => (int) $pdo->query('SELECT COUNT(*) FROM newsic_instances')->fetchColumn(),
            'newbot' => (int) $pdo->query('SELECT COUNT(*) FROM newbot_instances')->fetchColumn(),
            'newvoz' => (int) $pdo->query('SELECT COUNT(*) FROM newvoz_lines')->fetchColumn(),
            'documents' => (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
        ];
    });
    prExpect($counts === ['companies' => 300, 'newsic' => 300, 'newbot' => 300, 'newvoz' => 300, 'documents' => 300], 'Contagem de carga inconsistente.');
    prExpect($queryMs < 5000, sprintf('Consultas principais excederam 5s (%.1f ms).', $queryMs));

    // Escritas rápidas sequenciais com duas conexões independentes e busy_timeout.
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $second = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $second->exec('PRAGMA busy_timeout = 5000');
    $second->exec('PRAGMA journal_mode = WAL');
    for ($i = 0; $i < 250; $i++) {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE companies SET updated_at = ? WHERE id = ?')->execute([$now, $companyIds[$i]]);
        $pdo->commit();
        $second->prepare('UPDATE companies SET notes = ? WHERE id = ?')->execute(['sequencial-' . $i, $companyIds[$i]]);
    }
    $second = null;
    $checks[] = sprintf('SQLite: 300 empresas + 1.200 registros relacionados; consultas %.1f ms; 500 updates sequenciais sem database is locked.', $queryMs);

    // 3. Backup/restore integral em arquivos de banco e documentos isolados.
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $pdo->exec('VACUUM INTO ' . $pdo->quote($backupPath));
    foreach (glob($documentsPath . DIRECTORY_SEPARATOR . '*.enc') ?: [] as $sourceFile) {
        prExpect(copy($sourceFile, $backupDocumentsPath . DIRECTORY_SEPARATOR . basename($sourceFile)), 'Falha ao copiar documento criptografado para backup temporário.');
    }
    prExpect(copy($backupPath, $restorePath), 'Falha ao restaurar snapshot para banco limpo.');
    foreach (glob($backupDocumentsPath . DIRECTORY_SEPARATOR . '*.enc') ?: [] as $sourceFile) {
        prExpect(copy($sourceFile, $restoreDocumentsPath . DIRECTORY_SEPARATOR . basename($sourceFile)), 'Falha ao restaurar documento criptografado.');
    }

    $restored = new PDO('sqlite:' . $restorePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    prExpect(strtolower((string) $restored->query('PRAGMA integrity_check')->fetchColumn()) === 'ok', 'integrity_check falhou no restore.');
    prExpect($restored->query('PRAGMA foreign_key_check')->fetch() === false, 'foreign_key_check falhou no restore.');
    foreach (['companies', 'newsic_instances', 'newbot_instances', 'newvoz_lines', 'documents'] as $table) {
        $sourceCount = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        $restoredCount = (int) $restored->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        prExpect($sourceCount === $restoredCount, 'Contagem divergente após restore: ' . $table);
    }
    $sourceRows = $pdo->query('SELECT id, original_filename, stored_filename, file_hash_sha256, file_size_bytes FROM documents ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $restoredRows = $restored->query('SELECT id, original_filename, stored_filename, file_hash_sha256, file_size_bytes FROM documents ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    prExpect($sourceRows === $restoredRows, 'Metadados de documentos divergiram após restore.');
    foreach ($restoredRows as $row) {
        $restoredFile = $restoreDocumentsPath . DIRECTORY_SEPARATOR . $row['stored_filename'];
        prExpect(is_file($restoredFile), 'Documento ausente no restore: ' . $row['stored_filename']);
        $ciphertext = (string) file_get_contents($restoredFile);
        prExpect(CredentialCipher::decrypt($ciphertext) === 'credencial de teste isolado', 'Conteúdo descriptografado divergente: ' . $row['stored_filename']);
    }
    $checks[] = 'Backup/restore: snapshot SQLite + 300 documentos .enc; integrity/FK e metadados conferidos; descriptografia 100% idêntica.';

    foreach ($checks as $check) {
        fwrite(STDOUT, 'OK: ' . $check . PHP_EOL);
    }
    fwrite(STDOUT, 'RESULTADO: APROVADO (ambiente temporário isolado).' . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, 'FALHA: ' . $e->getMessage() . PHP_EOL);
    exitCode:
    exit(1);
} finally {
    $pdo = null;
    Database::resetConnection();
    gc_collect_cycles();
    foreach ($envBefore as $key => $value) {
        if ($value === false) putenv($key);
        else putenv($key . '=' . $value);
    }
    if ($oldErrorMode !== false) ini_set('display_errors', (string) $oldErrorMode);
    prRemoveTree($workspace);
}
