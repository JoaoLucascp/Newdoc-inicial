<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/bootstrap.php';
$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-backup-test-' . bin2hex(random_bytes(6));
$databaseDirectory = $workspace . DIRECTORY_SEPARATOR . 'database';
$backupDirectory = $workspace . DIRECTORY_SEPARATOR . 'backups';
if (!mkdir($databaseDirectory, 0700, true) || !mkdir($backupDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível preparar o teste de backup.');
}
$databasePath = $databaseDirectory . DIRECTORY_SEPARATOR . 'source.sqlite';
$key = base64_encode(random_bytes(32));
$previous = [
    'DB_PATH' => getenv('DB_PATH'),
    'BACKUP_PATH' => getenv('BACKUP_PATH'),
    'CREDENTIALS_KEY' => getenv('CREDENTIALS_KEY'),
];

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Falha no backup SQLite: ' . $message);
    }
};

try {
    putenv('DB_PATH=' . $databasePath);
    putenv('BACKUP_PATH=' . $backupDirectory);
    putenv('CREDENTIALS_KEY=' . $key);

    $historyDb = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $historyDb->exec("CREATE TABLE system_backup_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, started_at TEXT NOT NULL, completed_at TEXT NOT NULL,
        status TEXT NOT NULL, filename TEXT, size_bytes INTEGER, duration_ms INTEGER NOT NULL,
        error_message TEXT, source_mode TEXT NOT NULL
    )");
    $historyDb->exec("CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT NOT NULL,
        table_name TEXT NOT NULL, record_id INTEGER, field_name TEXT, old_value TEXT,
        new_value TEXT, sensitive_field INTEGER NOT NULL DEFAULT 0, company_id INTEGER,
        ip_address TEXT, user_agent TEXT, created_at TEXT NOT NULL
    )");
    $historyDb = null;

    $source = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $source->exec('PRAGMA journal_mode = WAL');
    $source->exec('CREATE TABLE backup_probe (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');
    $source->prepare('INSERT INTO backup_probe (value) VALUES (?)')->execute(['registro confirmado']);
    $source = null;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([PHP_BINARY, $root . '/bin/backup.php', '--database-only'], $descriptors, $pipes, $root);
    $assert(is_resource($process), 'o comando de backup inicia');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $assert($exitCode === 0, 'o comando termina sem erro: ' . trim((string) $stderr));
    $assert(str_contains((string) $stdout, 'Integridade SQLite: OK'), 'o comando informa integridade validada');
    $assert(!str_contains((string) $stdout, $key) && !str_contains((string) $stdout, 'CREDENTIALS_KEY'), 'a saída não revela a chave nem a variável');
    $backups = glob($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [];
    $assert(count($backups) === 1, 'é criado um único arquivo de backup');
    $assert(preg_match('/^newdoc-\\d{8}-\\d{6}-[a-f0-9]{8}\\.sqlite$/', basename($backups[0])) === 1, 'o nome contém timestamp e sufixo único');
    $assert(!is_file($backups[0] . '.partial'), 'nenhum arquivo parcial permanece');
    $backupBytes = file_get_contents($backups[0]);
    $assert(is_string($backupBytes) && !str_contains($backupBytes, $key), 'o arquivo de backup não contém a chave de criptografia');
    if (DIRECTORY_SEPARATOR !== chr(92)) {
        $fileMode = fileperms($backups[0]);
        $directoryMode = fileperms($backupDirectory);
        $assert(($fileMode & 0077) === 0, 'arquivo de backup sem permissões para grupo/outros');
        $assert(($directoryMode & 0077) === 0, 'diretório de backup sem permissões para grupo/outros');
    }

    $copy = new PDO('sqlite:' . $backups[0], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $integrity = $copy->query('PRAGMA integrity_check')->fetchColumn();
    $value = $copy->query('SELECT value FROM backup_probe WHERE id = 1')->fetchColumn();
    $assert($integrity === 'ok', 'o arquivo gerado passa no PRAGMA integrity_check');
    $assert($value === 'registro confirmado', 'o snapshot contém os dados confirmados no WAL');
    $assert($copy->query('PRAGMA foreign_key_check')->fetch() === false, 'não há violações de chave estrangeira');
    $copy = null;

    $history = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $run = $history->query('SELECT status, source_mode, filename, size_bytes, duration_ms FROM system_backup_runs ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $assert($run['status'] === 'success' && $run['source_mode'] === 'cli', 'execução bem-sucedida fica persistida como CLI');
    $assert($run['filename'] === basename($backups[0]) && (int) $run['size_bytes'] > 0, 'histórico registra arquivo e tamanho');
    $history->exec("INSERT INTO system_backup_runs (started_at, completed_at, status, duration_ms, error_message, source_mode)
        VALUES (CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, 'failure', 5, 'Falha técnica simulada', 'scheduled')");
    $failure = $history->query("SELECT status, source_mode, error_message FROM system_backup_runs WHERE status = 'failure'")->fetch(PDO::FETCH_ASSOC);
    $assert($failure['status'] === 'failure' && $failure['source_mode'] === 'scheduled', 'histórico aceita execução agendada com falha');
    $history = null;

    // Gera 32 snapshots válidos antigos; a retenção mantém 30 e nunca remove o recém-criado.
    for ($i = 1; $i <= 32; $i++) {
        $name = sprintf('newdoc-20250101-%06d-%08x.sqlite', $i, $i);
        $assert(copy($backups[0], $backupDirectory . DIRECTORY_SEPARATOR . $name), 'snapshot histórico de teste criado');
    }
    file_put_contents($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-desconhecido.sqlite', 'preservar');
    $protectedDocuments = $backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-20250101-000001-00000001.sqlite.documents';
    if (!is_dir($protectedDocuments)) {
        mkdir($protectedDocuments, 0700, true);
    }
    file_put_contents($protectedDocuments . DIRECTORY_SEPARATOR . 'nao-apagar.txt', 'preservar');
    NewDoc\BackupRetention::prune($backupDirectory, basename($backups[0]));
    $remainingCandidates = glob($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [];
    $validRemaining = array_values(array_filter(
        $remainingCandidates,
        static fn (string $path): bool => preg_match('/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.sqlite$/', basename($path)) === 1
    ));
    $assert(count($validRemaining) === 31, 'retenção mantém 30 backups válidos e preserva o backup associado à pasta desconhecida');
    $assert(count($remainingCandidates) === 32, 'retenção preserva também o arquivo com nome fora do padrão');
    $assert(is_file($backups[0]), 'retenção nunca remove o backup recém-criado');
    $assert(is_file($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-desconhecido.sqlite'), 'retenção preserva arquivos fora do padrão');
    $assert(is_file($protectedDocuments . DIRECTORY_SEPARATOR . 'nao-apagar.txt'), 'retenção preserva pasta .documents com arquivo desconhecido');
    $audit = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $deletedAuditCount = (int) $audit->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'exclusao' AND table_name = 'system_backups' AND field_name = 'automatic_retention'")->fetchColumn();
    $assert($deletedAuditCount === 2, 'cada backup removido pela retenção gera registro de auditoria');
    $audit = null;
    unlink($protectedDocuments . DIRECTORY_SEPARATOR . 'nao-apagar.txt');
    rmdir($protectedDocuments);

    // Falha na auditoria deve cancelar a exclusão e restaurar o par original.
    $rollbackName = 'newdoc-20250102-000001-00000001.sqlite';
    $rollbackPath = $backupDirectory . DIRECTORY_SEPARATOR . $rollbackName;
    $assert(copy($backups[0], $rollbackPath), 'backup para teste de rollback criado');
    $rollbackDocuments = $rollbackPath . '.documents';
    mkdir($rollbackDocuments, 0700, true);
    file_put_contents($rollbackDocuments . DIRECTORY_SEPARATOR . 'documento.enc', 'conteudo');
    $auditFailure = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $auditFailure->exec("CREATE TRIGGER reject_backup_audit BEFORE INSERT ON audit_logs
        WHEN NEW.field_name = 'test_audit_failure'
        BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
    try {
        NewDoc\BackupRetention::deletePair($backupDirectory, $rollbackName, 'test_audit_failure');
        throw new RuntimeException('A exclusão deveria falhar quando a auditoria não pode ser gravada.');
    } catch (RuntimeException $exception) {
        $assert(is_file($rollbackPath), 'falha de auditoria restaura o arquivo SQLite original');
        $assert(is_file($rollbackDocuments . DIRECTORY_SEPARATOR . 'documento.enc'), 'falha de auditoria restaura os documentos associados');
    } finally {
        $auditFailure->exec('DROP TRIGGER reject_backup_audit');
        $auditFailure = null;
    }

    // Exclusão válida remove o conjunto e deixa a trilha persistida.
    NewDoc\BackupRetention::deletePair($backupDirectory, $rollbackName, 'manual_delete_test');
    $assert(!file_exists($rollbackPath) && !file_exists($rollbackDocuments), 'exclusão manual remove o conjunto completo');
    $audit = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $manualAuditCount = (int) $audit->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'manual_delete_test'")->fetchColumn();
    $assert($manualAuditCount === 1, 'exclusão manual registra auditoria antes da remoção');
    $audit = null;

    echo "OK: backup SQLite com timestamp, snapshot consistente, integrity_check, foreign_key_check, permissões locais e sem expor chave.\n";
} finally {
    // A exceção capturada no teste de rollback guarda, no stack trace, o PDO da
    // conexão singleton (zend.exception_ignore_args=0); sem descartá-la o Windows
    // mantém o SQLite aberto e impede a remoção do arquivo temporário.
    unset($exception);
    // Libera a conexão singleton do teste antes de remover o SQLite no Windows.
    NewDoc\Database::resetConnection();
    foreach ($previous as $name => $value) {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
    gc_collect_cycles();
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (!file_exists($file)) {
            continue;
        }

        // O Windows pode liberar os handles SQLite/WAL alguns milissegundos
        // depois do fechamento da conexão; tenta novamente sem emitir warnings.
        $removed = false;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            if (!file_exists($file) || @unlink($file)) {
                $removed = true;
                break;
            }
            usleep(100000);
            clearstatcache(true, $file);
        }

        if (!$removed && file_exists($file)) {
            throw new RuntimeException('Não foi possível limpar o arquivo temporário SQLite: ' . basename($file));
        }
    }
    $removeTree = static function (string $directory) use (&$removeTree): void {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS) as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                @unlink($path);
            } elseif ($item->isDir()) {
                $removeTree($path);
            }
        }
        @rmdir($directory);
    };
    $removeTree($workspace);
}
