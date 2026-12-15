<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use Throwable;

final class BackupRetention
{
    private const KEEP = 30;
    private const PATTERN = '/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite$/';

    /**
     * Executa somente depois que o backup novo foi finalizado e validado.
     * Itens desconhecidos ou links simbólicos tornam o par inelegível à exclusão.
     */
    public static function prune(string $directory, string $newFilename): void
    {
        $realDirectory = realpath($directory);
        if ($realDirectory === false || is_link($directory)) {
            return;
        }

        $valid = [];
        foreach (glob($realDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [] as $path) {
            $filename = basename($path);
            if (preg_match(self::PATTERN, $filename) !== 1 || is_link($path) || !is_file($path)
                || realpath(dirname($path)) !== $realDirectory) {
                continue;
            }
            if (!self::isValidSqlite($path)) {
                continue;
            }
            $valid[] = ['filename' => $filename, 'path' => $path];
        }

        usort($valid, static fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));
        $keepNames = array_fill_keys(
            array_column(array_slice($valid, 0, self::KEEP), 'filename'),
            true
        );
        // O arquivo recém-criado nunca pode ser removido nesta execução.
        $keepNames[$newFilename] = true;

        foreach ($valid as $backup) {
            $filename = $backup['filename'];
            if (isset($keepNames[$filename])) {
                continue;
            }

            $documents = $backup['path'] . '.documents';
            if (is_link($documents)) {
                continue;
            }
            if (is_dir($documents)) {
                $safe = true;
                foreach (new \FilesystemIterator($documents, \FilesystemIterator::SKIP_DOTS) as $item) {
                    if ($item->isLink() || !$item->isFile() || !str_ends_with($item->getFilename(), '.enc')) {
                        $safe = false;
                        break;
                    }
                }
                if (!$safe || realpath($documents) === false || dirname(realpath($documents)) !== $realDirectory) {
                    continue;
                }
            } elseif (file_exists($documents)) {
                continue;
            }

            // Apagar primeiro os documentos associados, somente após validar todos os itens.
            if (is_dir($documents)) {
                $failed = false;
                foreach (new \FilesystemIterator($documents, \FilesystemIterator::SKIP_DOTS) as $item) {
                    if (!@unlink($item->getPathname())) {
                        $failed = true;
                        break;
                    }
                }
                if ($failed || !@rmdir($documents)) {
                    continue;
                }
            }
            if (@unlink($backup['path'])) {
                try {
                    Audit::record(Database::connection(), 'exclusao', 'system_backups', null, 'automatic_retention', null, false, null, $filename);
                } catch (Throwable $exception) {
                    error_log('[NewDOC][backup-retention] Falha ao registrar exclusão automática: ' . get_class($exception));
                }
            }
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
