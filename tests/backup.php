<?php

declare(strict_types=1);

$root = dirname(__DIR__);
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

    echo "OK: backup SQLite com timestamp, snapshot consistente, integrity_check, foreign_key_check, permissões locais e sem expor chave.\n";
} finally {
    foreach ($previous as $name => $value) {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($backupDirectory)) {
        rmdir($backupDirectory);
    }
    if (is_dir($databaseDirectory)) {
        rmdir($databaseDirectory);
    }
    if (is_dir($workspace)) {
        rmdir($workspace);
    }
}
