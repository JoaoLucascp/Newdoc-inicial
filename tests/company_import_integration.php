<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\MigrationRunner;

function importIntegrationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Falha integração import-companies: ' . $message);
    }
}

function importIntegrationWorkspace(): array
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-company-import-' . bin2hex(random_bytes(8));
    $dbDir = $root . DIRECTORY_SEPARATOR . 'database';
    $backupDir = $root . DIRECTORY_SEPARATOR . 'backups';
    $reportsDir = $root . DIRECTORY_SEPARATOR . 'reports';

    foreach ([$dbDir, $backupDir, $reportsDir] as $directory) {
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível criar workspace temporário.');
        }
    }

    return [
        'root' => $root,
        'db' => $dbDir . DIRECTORY_SEPARATOR . 'integration.sqlite',
        'backup' => $backupDir,
        'reports' => $reportsDir,
        'manifest' => $root . DIRECTORY_SEPARATOR . 'manifest.json',
    ];
}

function removeImportIntegrationTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            removeImportIntegrationTree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($directory);
}

function importIntegrationSeed(array $workspace, array $companies): void
{
    putenv('DB_PATH=' . $workspace['db']);
    putenv('BACKUP_PATH=' . $workspace['backup']);
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    putenv('APP_TIMEZONE=UTC');
    \NewDoc\Database::resetConnection();

    $pdo = \NewDoc\Database::connection();
    MigrationRunner::migrate($pdo);
    $insert = $pdo->prepare(
        "INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, 'inexistente', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
    );
    foreach ($companies as $name) {
        $insert->execute(['name' => $name]);
    }
    $pdo = null;
    \NewDoc\Database::resetConnection();
}

function importIntegrationWriteManifest(array $workspace, array $companies): void
{
    $manifest = [
        'version' => 1,
        'generated_at' => '2026-12-28T00:00:00+00:00',
        'companies' => $companies,
    ];
    file_put_contents(
        $workspace['manifest'],
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );
}

function importIntegrationRun(array $workspace, array $arguments): array
{
    $script = dirname(__DIR__) . '/bin/import-companies.php';
    $command = array_merge([PHP_BINARY, $script], $arguments);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $environment = [
        'PATH' => (string) (getenv('PATH') ?: ''),
        'DB_PATH' => $workspace['db'],
        'BACKUP_PATH' => $workspace['backup'],
        'CREDENTIALS_KEY' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        'APP_TIMEZONE' => 'UTC',
    ];

    // Windows PowerShell requires SystemRoot to initialize its managed host.
    // proc_open replaces the child environment when an explicit array is supplied,
    // so preserve the Windows runtime variables used by BackupService validation.
    $systemRoot = getenv('SystemRoot');
    if (!is_string($systemRoot) || $systemRoot === '') {
        $systemRoot = getenv('WINDIR');
    }
    if (is_string($systemRoot) && $systemRoot !== '') {
        $environment['SystemRoot'] = $systemRoot;
        $environment['WINDIR'] = $systemRoot;
    }
    foreach (['TEMP', 'TMP', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH', 'COMSPEC', 'PATHEXT'] as $variable) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $environment[$variable] = $value;
        }
    }

    $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
    importIntegrationAssert(is_resource($process), 'não foi possível iniciar o processo CLI.');

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    return [
        'exit' => $exitCode,
        'stdout' => (string) $stdout,
        'stderr' => (string) $stderr,
    ];
}

function importIntegrationQuery(array $workspace, string $sql): array
{
    $pdo = new PDO('sqlite:' . $workspace['db'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function importIntegrationSource(string $name = 'Empresa Alfa'): array
{
    return [
        'name' => $name,
        'sources' => [['file' => 'fonte.xlsx', 'service' => 'newsic']],
        'warnings' => [],
    ];
}

function importIntegrationCase(callable $test): void
{
    $workspace = importIntegrationWorkspace();
    try {
        $test($workspace);
    } finally {
        removeImportIntegrationTree($workspace['root']);
        \NewDoc\Database::resetConnection();
    }
}

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, []);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--report=' . $workspace['reports'] . DIRECTORY_SEPARATOR . 'apply.json',
        '--apply',
    ]);

    importIntegrationAssert($result['exit'] === 0, 'apply válido deveria concluir: ' . $result['stderr']);
    $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
    importIntegrationAssert(($report['applied'] ?? null) === 1, 'apply deveria criar exatamente uma empresa.');
    importIntegrationAssert(is_string($report['backup'] ?? null), 'apply deveria informar o backup criado.');

    $backupPath = $workspace['backup'] . DIRECTORY_SEPARATOR . $report['backup'];
    importIntegrationAssert(is_file($backupPath), 'backup SQLite deve existir.');
    $backupPdo = new PDO('sqlite:' . $backupPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    importIntegrationAssert(
        (string) $backupPdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok',
        'backup deve passar na verificação de integridade.'
    );
    importIntegrationAssert(
        (int) $backupPdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 0,
        'backup deve representar o banco anterior à inserção.'
    );
    $companies = importIntegrationQuery($workspace, 'SELECT name FROM companies');
    importIntegrationAssert(
        count($companies) === 1 && $companies[0]['name'] === 'Empresa Alfa',
        'empresa deve ser inserida depois da criação do backup.'
    );
    importIntegrationAssert(
        is_file($workspace['reports'] . DIRECTORY_SEPARATOR . 'apply.json'),
        'relatório final deve ser criado.'
    );
});

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, ['Empresa Alfa', 'empresa alfa']);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--apply',
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'apply com ambiguidades deve falhar.');
    importIntegrationAssert(str_contains($result['stderr'], 'ambíguas'), 'falha deve identificar ambiguidade.');
    importIntegrationAssert(
        (int) importIntegrationQuery($workspace, 'SELECT COUNT(*) AS total FROM companies')[0]['total'] === 2,
        'ambiguidade não pode alterar cadastro.'
    );
    importIntegrationAssert(
        count(glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: []) === 0,
        'ambiguidade deve ser detectada antes de criar backup.'
    );
});

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, ['Empresa Alfa']);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--report=' . $workspace['reports'] . DIRECTORY_SEPARATOR . 'exists.json',
        '--apply',
    ]);
    importIntegrationAssert($result['exit'] === 0, 'apply sem novos registros deve concluir.');
    $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
    importIntegrationAssert(($report['applied'] ?? null) === 0, 'sem criação, applied deve ser zero.');
    importIntegrationAssert(array_key_exists('backup', $report) && $report['backup'] === null, 'sem criação, backup deve ser nulo.');
    importIntegrationAssert(
        count(glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: []) === 0,
        'sem criação, nenhum backup deve ser produzido.'
    );
});

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, []);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $path = $workspace['reports'] . DIRECTORY_SEPARATOR . 'occupied.json';
    file_put_contents($path, 'keep-me');
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--report=' . $path,
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'relatório existente deve ser rejeitado.');
    importIntegrationAssert(file_get_contents($path) === 'keep-me', 'relatório anterior deve permanecer intacto.');
});

importIntegrationCase(static function (array $workspace): void {
    if (!function_exists('symlink')) {
        return;
    }

    $real = $workspace['root'] . DIRECTORY_SEPARATOR . 'real-reports';
    $link = $workspace['root'] . DIRECTORY_SEPARATOR . 'linked-reports';
    mkdir($real, 0700);
    if (!@symlink($real, $link)) {
        return;
    }

    importIntegrationSeed($workspace, []);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--report=' . $link . DIRECTORY_SEPARATOR . 'blocked.json',
        '--apply',
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'componente pai em symlink deve ser rejeitado.');
    importIntegrationAssert(
        !file_exists($real . DIRECTORY_SEPARATOR . 'blocked.json'),
        'arquivo não pode ser criado através do link.'
    );
    importIntegrationAssert(
        count(glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: []) === 0,
        'caminho inválido deve ser rejeitado antes de criar backup.'
    );
    importIntegrationAssert(
        (int) importIntegrationQuery($workspace, 'SELECT COUNT(*) AS total FROM companies')[0]['total'] === 0,
        'caminho inválido não pode provocar inserções.'
    );
});

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, []);
    $pdo = new PDO('sqlite:' . $workspace['db'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(
        "CREATE TRIGGER fail_second_company BEFORE INSERT ON companies
         WHEN NEW.name = 'Empresa Beta'
         BEGIN SELECT RAISE(ABORT, 'falha de teste após primeiro insert'); END"
    );
    importIntegrationWriteManifest($workspace, [
        importIntegrationSource('Empresa Alfa'),
        importIntegrationSource('Empresa Beta'),
    ]);
    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--apply',
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'falha de insert deve abortar apply.');
    importIntegrationAssert(
        importIntegrationQuery($workspace, 'SELECT name FROM companies') === [],
        'rollback deve reverter inclusive o primeiro insert.'
    );
});

importIntegrationCase(static function (array $workspace): void {
    importIntegrationSeed($workspace, ['Empresa Alfa Legado', 'Empresa Beta']);
    importIntegrationWriteManifest($workspace, [
        importIntegrationSource('Empresa Alfa'),
        importIntegrationSource('Empresa Beta'),
    ]);

    $triggerPdo = new PDO('sqlite:' . $workspace['db'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $triggerPdo->exec(
        "CREATE TRIGGER alter_company_plan_after_backup
         AFTER INSERT ON system_backup_runs
         WHEN NEW.status = 'success' AND NEW.source_mode = 'cli'
         BEGIN
             UPDATE companies SET name = 'Empresa Alfa' WHERE name = 'Empresa Alfa Legado';
             UPDATE companies SET name = 'Empresa Beta Legado' WHERE name = 'Empresa Beta';
         END"
    );

    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--apply',
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'mudança concorrente deve bloquear aplicação.');
    importIntegrationAssert(
        str_contains($result['stderr'], 'mudou após o dry-run'),
        'mudança concorrente deve gerar erro claro.'
    );
    $names = array_column(importIntegrationQuery($workspace, 'SELECT name FROM companies ORDER BY name'), 'name');
    importIntegrationAssert(
        $names === ['Empresa Alfa', 'Empresa Beta Legado'],
        'o processo deve bloquear candidatos diferentes mesmo com a mesma quantidade de criações; mudanças concorrentes devem permanecer intactas.'
    );
});

fwrite(STDOUT, "OK: import-companies apply, backup, rollback, revalidação concorrente, ambiguidades, relatório e symlinks.\n");
