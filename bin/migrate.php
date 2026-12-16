<?php

declare(strict_types=1);

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

$restoreLock = null;
$exitCode = 0;
try {
    $restoreLock = NewDoc\\RestoreLock::acquireExclusive();
    $applied = NewDoc\MigrationRunner::migrate(NewDoc\Database::connection());
    if ($applied === []) {
        fwrite(STDOUT, "Banco atualizado; nenhuma migration pendente.\n");
    }

    foreach ($applied as $migration) {
        fwrite(STDOUT, 'Aplicada: ' . $migration . PHP_EOL);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Falha ao migrar o banco: ' . get_class($exception) . PHP_EOL);
    $exitCode = 1;
} finally {
    NewDoc\\RestoreLock::release($restoreLock);
    NewDoc\\Database::resetConnection();
}
if ($exitCode !== 0) {
    exit($exitCode);
}
