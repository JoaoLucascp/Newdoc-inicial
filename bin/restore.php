<?php

declare(strict_types=1);

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

try {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Este comando só pode ser executado pelo terminal.');
    }
    $arguments = array_slice($argv, 1);
    if (count($arguments) !== 2 || str_starts_with($arguments[0], '--') || str_starts_with($arguments[1], '--')) {
        throw new RuntimeException('Uso: php bin/restore.php <pasta-local-de-backups> <arquivo.sqlite>');
    }
    $result = NewDoc\RestoreService::restore($arguments[0], $arguments[1]);
    fwrite(STDOUT, 'Restauração concluída: ' . $result['filename'] . PHP_EOL);
    fwrite(STDOUT, 'Backup de segurança pré-restauração: ' . $result['pre_restore_backup'] . PHP_EOL);
    fwrite(STDOUT, 'Documentos criptografados restaurados e verificados: ' . $result['documents'] . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Falha na restauração: ' . get_class($exception) . PHP_EOL);
    exit(1);
}
