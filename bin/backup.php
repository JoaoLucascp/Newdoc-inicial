<?php

declare(strict_types=1);

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

$restoreLock = null;
$exitCode = 0;
try {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Este comando só pode ser executado pelo terminal.');
    }

    $restoreLock = NewDoc\\RestoreLock::acquireShared();
    $arguments = array_slice($argv, 1);
    $unknownArguments = array_values(array_diff($arguments, ['--database-only', '--scheduled']));
    if ($unknownArguments !== []) {
        throw new RuntimeException('Parâmetro não reconhecido.');
    }

    $result = NewDoc\BackupService::create(!in_array('--database-only', $arguments, true), in_array('--scheduled', $arguments, true) ? 'scheduled' : 'cli');
    fwrite(STDOUT, 'Backup SQLite criado e verificado: ' . $result['filename'] . PHP_EOL);
    if ($result['documents_path'] !== null) {
        fwrite(STDOUT, 'Cópia dos documentos criptografados: ' . basename($result['documents_path']) . PHP_EOL);
    }
    fwrite(STDOUT, "Integridade SQLite: OK" . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Falha ao criar backup SQLite: ' . get_class($exception) . PHP_EOL);
    $exitCode = 1;
} finally {
    NewDoc\\RestoreLock::release($restoreLock);
    NewDoc\\Database::resetConnection();
}
if ($exitCode !== 0) {
    exit($exitCode);
}
