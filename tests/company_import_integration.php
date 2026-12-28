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

function importIntegrationRun(array $workspace, array $arguments, ?string $raceMode = null): array
{
    $script = dirname(__DIR__) . '/bin/import-companies.php';
    $bootstrap = dirname(__DIR__) . '/bootstrap.php';
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    $key = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

    $code = '';
    if ($raceMode !== null) {
        $code .= 'require ' . var_export($bootstrap, true) . ';';
        $code .= 'putenv("CREDENTIALS_KEY=' . $key . '");';
        $code .= '$pdo = NewDoc\\Database::connection();';
        $code .= '$pdo->exec(' . var_export(
            "CREATE TRIGGER force_import_recheck BEFORE INSERT ON companies
             WHEN NEW.name = 'Empresa Alfa'
             BEGIN
                 INSERT INTO companies (name, contract_status, created_at, updated_at)
                 VALUES ('Empresa Concorrente', 'inexistente', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
             END;",
            true
        ) . ');';
    } else {
        $code .= 'require ' . var_export($script, true) . ';';
    }

    $command = [PHP_BINARY, '-r', $code];
    if ($raceMode !== null) {
        // O trigger altera o cadastro após o plano inicial e antes da inserção.
        // O comando executado é incluído por shutdown-independent child process.
        $command = [PHP_BINARY, $script];
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $environment = array_merge($_ENV, [
        'DB_PATH' => $workspace['db'],
        'BACKUP_PATH' => $workspace['backup'],
        'CREDENTIALS_KEY' => $key,
        'APP_TIMEZONE' => 'UTC',
    ]);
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

function importIntegrationSeed(array $workspace, array $companies): void
{
    putenv('DB_PATH=' . $workspace['db']);
    putenv('BACKUP_PATH=' . $workspace['backup']);
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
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

function testImportApplyCreatesValidatedBackupBeforeInserts(array $workspace): void
{
    importIntegrationSeed($workspace, []);
    importIntegrationWriteManifest($workspace, [importIntegrationSource()]);
    $backupBefore = glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: [];

    $result = importIntegrationRun($workspace, [
        '--manifest=' . $workspace['manifest'],
        '--report=' . $workspace['reports'] . DIRECTORY_SEPARATOR . 'apply.json',
        '--apply',
    ]);

    importIntegrationAssert($result['exit'] === 0, 'apply válido deveria concluir: ' . $result['stderr']);
    $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
    importIntegrationAssert(($report['applied'] ?? null) === 1, 'apply deveria criar exatamente uma empresa.');
    importIntegrationAssert(is_string($report['backup'] ?? null), 'apply deveria informar o backup criado.');

    $backups = glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: [];
    importIntegrationAssert(count($backups) === count($backupBefore) + 1, 'backup SQLite deve existir antes da gravação.');
    $backupPdo = new PDO('sqlite:' . $backups[0], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    importIntegrationAssert(
        (int) $backupPdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 0,
        'o backup deve representar o banco anterior à inclusão da empresa.'
    );
    importIntegrationAssert(
        (int) $backupPdo->query('PRAGMA integrity_check')->fetchColumn() === 1
            || (string) $backupPdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok',
        'backup deve passar na verificação de integridade.'
    );

    $companies = importIntegrationQuery($workspace, 'SELECT name FROM companies');
    importIntegrationAssert(count($companies) === 1 && $companies[0]['name'] === 'Empresa Alfa', 'empresa criada após backup.');
}

function testImportApplyBlocksAmbiguitiesWithoutBackup(array $workspace): void
{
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
}

function testImportApplyWithNoCreateSkipsBackup(array $workspace): void
{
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
    importIntegrationAssert(($report['backup'] ?? 'not-null') === null, 'sem criação, backup deve ser nulo.');
    importIntegrationAssert(
        count(glob($workspace['backup'] . DIRECTORY_SEPARATOR . '*.sqlite') ?: []) === 0,
        'sem criação, nenhum backup adicional deve ser produzido.'
    );
}

function testImportReportCannotOverwriteExistingFile(array $workspace): void
{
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
}

function testImportReportRejectsSymlinkedParent(array $workspace): void
{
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
    ]);
    importIntegrationAssert($result['exit'] !== 0, 'componente pai em symlink deve ser rejeitado.');
    importIntegrationAssert(!file_exists($real . DIRECTORY_SEPARATOR . 'blocked.json'), 'arquivo não pode ser criado através do link.');
}

function testImportApplyRollsBackOnInsertFailure(array $workspace): void
{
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
    $companies = importIntegrationQuery($workspace, 'SELECT name FROM companies');
    importIntegrationAssert($companies === [], 'rollback deve reverter inclusive o primeiro insert.');
}

function testImportApplyRevalidatesSameCountDifferentCandidates(array $workspace): void
{
    importIntegrationSeed($workspace, []);
    importIntegrationWriteManifest($workspace, [
        importIntegrationSource('Empresa Alfa'),
        importIntegrationSource('Empresa Beta'),
    ]);

    $triggerPdo = new PDO('sqlite:' . $workspace['db'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $triggerPdo->exec(
        "CREATE TRIGGER add_competing_candidate BEFORE INSERT ON companies
         WHEN NEW.name = 'Empresa Alfa'
         BEGIN
             INSERT INTO companies (name, contract_status, created_at, updated_at)
             VALUES ('Empresa Gama', 'inexistente', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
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
    importIntegrationAssert(
        importIntegrationQuery($workspace, 'SELECT name FROM companies') === [],
        'a transação deve reverter a alteração concorrente e os candidatos.'
    );
}

$workspace = importIntegrationWorkspace();
try {
    testImportApplyCreatesValidatedBackupBeforeInserts($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportApplyBlocksAmbiguitiesWithoutBackup($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportApplyWithNoCreateSkipsBackup($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportReportCannotOverwriteExistingFile($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportReportRejectsSymlinkedParent($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportApplyRollsBackOnInsertFailure($workspace);
    removeImportIntegrationTree($workspace['root']);
    $workspace = importIntegrationWorkspace();
    testImportApplyRevalidatesSameCountDifferentCandidates($workspace);
    fwrite(STDOUT, "OK: import-companies apply, backup, rollback, revalidação concorrente, ambiguidades, relatório e symlinks.\n");
} finally {
    removeImportIntegrationTree($workspace['root']);
    \NewDoc\Database::resetConnection();
}
