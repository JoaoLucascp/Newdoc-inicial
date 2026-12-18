<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use RuntimeException;
use Throwable;

final class BackupRetention
{
    private const KEEP = 30;
    private const PATTERN = '/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.sqlite$/';

    public static function prune(string $directory, string $newFilename, ?string $preserveFilename = null): void
    {
        $realDirectory = realpath($directory);
        if ($realDirectory === false || is_link($directory)) {
            return;
        }

        $valid = [];
        foreach (glob($realDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [] as $path) {
            $filename = basename($path);
            if (preg_match(self::PATTERN, $filename) !== 1 || is_link($path) || !is_file($path)
                || realpath(dirname($path)) !== $realDirectory || !self::isValidSqlite($path)) {
                continue;
            }
            $valid[] = ['filename' => $filename, 'path' => $path];
        }

        usort($valid, static fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));
        $keepNames = array_fill_keys(array_column(array_slice($valid, 0, self::KEEP), 'filename'), true);
        $keepNames[$newFilename] = true;
        if ($preserveFilename !== null && preg_match(self::PATTERN, $preserveFilename) === 1) {
            $keepNames[$preserveFilename] = true;
        }

        foreach ($valid as $backup) {
            if (isset($keepNames[$backup['filename']])) {
                continue;
            }
            try {
                self::deletePair($realDirectory, $backup['filename'], 'automatic_retention');
            } catch (Throwable $exception) {
                error_log('[NewDOC][backup-retention] Exclusão preservada após falha: ' . get_class($exception));
            }
        }
    }

    /**
     * Move o conjunto para quarentena no mesmo diretório antes de auditar e apagar.
     * Se a auditoria ou o segundo rename falhar, restaura os nomes originais.
     */
    public static function deletePair(string $directory, string $filename, string $auditField): void
    {
        if (preg_match(self::PATTERN, $filename) !== 1) {
            throw new RuntimeException('Nome de backup inválido.');
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false || is_link($directory)) {
            throw new RuntimeException('Diretório de backup inválido.');
        }
        $source = $realDirectory . DIRECTORY_SEPARATOR . $filename;
        $documents = $source . '.documents';
        if (is_link($source) || !is_file($source) || realpath(dirname($source)) !== $realDirectory) {
            throw new RuntimeException('Arquivo de backup inválido.');
        }

        $hasDocuments = file_exists($documents) || is_link($documents);
        if (is_link($documents)) {
            throw new RuntimeException('Pasta associada é um link simbólico.');
        }
        if ($hasDocuments) {
            if (!is_dir($documents) || realpath($documents) === false || dirname(realpath($documents)) !== $realDirectory) {
                throw new RuntimeException('Pasta associada inválida.');
            }
            foreach (new \FilesystemIterator($documents, \FilesystemIterator::SKIP_DOTS) as $item) {
                if ($item->isLink() || !$item->isFile() || !str_ends_with($item->getFilename(), '.enc')) {
                    throw new RuntimeException('Pasta associada contém itens inesperados.');
                }
            }
        }

        $token = bin2hex(random_bytes(8));
        $quarantineFile = $realDirectory . DIRECTORY_SEPARATOR . '.newdoc-delete-' . $token . '.sqlite';
        $quarantineDocuments = $quarantineFile . '.documents';
        if (!@rename($source, $quarantineFile)) {
            throw new RuntimeException('Não foi possível isolar o arquivo de backup.');
        }
        if ($hasDocuments && !@rename($documents, $quarantineDocuments)) {
            @rename($quarantineFile, $source);
            throw new RuntimeException('Não foi possível isolar os documentos associados.');
        }

        try {
            Audit::record(Database::connection(), 'exclusao', 'system_backups', null, $auditField, null, false, null, $filename);
        } catch (Throwable $exception) {
            if ($hasDocuments) {
                @rename($quarantineDocuments, $documents);
            }
            @rename($quarantineFile, $source);
            throw new RuntimeException('A exclusão foi cancelada porque não foi possível registrar a auditoria.', 0, $exception);
        }

        if ($hasDocuments) {
            foreach (new \FilesystemIterator($quarantineDocuments, \FilesystemIterator::SKIP_DOTS) as $item) {
                if ($item->isLink() || !$item->isFile() || !@unlink($item->getPathname())) {
                    throw new RuntimeException('Conjunto isolado em quarentena; limpeza dos documentos pendente.');
                }
            }
            if (!@rmdir($quarantineDocuments)) {
                throw new RuntimeException('Conjunto isolado em quarentena; remoção da pasta pendente.');
            }
        }
        if (!@unlink($quarantineFile)) {
            throw new RuntimeException('Conjunto isolado em quarentena; remoção do banco pendente.');
        }
    }

    private static function isValidSqlite(string $path): bool
    {
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            ]);
            $result = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
            return count($result) === 1 && strtolower((string) $result[0]) === 'ok';
        } catch (Throwable) {
            return false;
        }
    }
}
