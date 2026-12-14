<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use RuntimeException;
use Throwable;

final class BackupService
{
    /**
     * Cria um snapshot SQLite validado e, por padrão, copia documentos .enc.
     *
     * @return array{filename:string,path:string,documents_path:?string}
     */
    public static function create(bool $includeDocuments = true): array
    {
        $temporaryDatabase = null;
        $destination = null;
        $temporaryDocuments = null;
        $documentDestination = null;

        try {
            $databasePath = Database::path();
            if (!is_file($databasePath) || filesize($databasePath) === 0) {
                throw new RuntimeException('Banco SQLite não encontrado ou vazio.');
            }

            $backupDirectory = self::directory();
            if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0700, true) && !is_dir($backupDirectory)) {
                throw new RuntimeException('Não foi possível preparar o diretório de backup.');
            }
            @chmod($backupDirectory, 0700);

            $filename = 'newdoc-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sqlite';
            $destination = $backupDirectory . DIRECTORY_SEPARATOR . $filename;
            $temporaryDatabase = $destination . '.partial';

            $pdo = Database::connection();
            $pdo->exec('VACUUM INTO ' . $pdo->quote($temporaryDatabase));

            if (!is_file($temporaryDatabase) || filesize($temporaryDatabase) === 0) {
                throw new RuntimeException('O arquivo de backup não foi criado corretamente.');
            }

            $verification = new PDO('sqlite:' . $temporaryDatabase, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            ]);
            $integrity = $verification->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
            if (count($integrity) !== 1 || strtolower((string) $integrity[0]) !== 'ok') {
                throw new RuntimeException('A verificação de integridade do backup falhou.');
            }
            if ($verification->query('PRAGMA foreign_key_check')->fetch() !== false) {
                throw new RuntimeException('A verificação de chaves estrangeiras do backup falhou.');
            }
            $tableCount = (int) $verification->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            )->fetchColumn();
            if ($tableCount < 1) {
                throw new RuntimeException('O backup não contém tabelas da aplicação.');
            }
            $verification = null;

            @chmod($temporaryDatabase, 0600);
            if (!rename($temporaryDatabase, $destination)) {
                throw new RuntimeException('Não foi possível finalizar o arquivo de backup.');
            }
            $temporaryDatabase = null;

            if ($includeDocuments) {
                $documentSource = NEWDOC_ROOT . '/storage/documents';
                if (is_dir($documentSource)) {
                    $documentDestination = $destination . '.documents';
                    $temporaryDocuments = $documentDestination . '.partial';
                    if (!mkdir($temporaryDocuments, 0700, true)) {
                        throw new RuntimeException('Não foi possível preparar a cópia dos documentos criptografados.');
                    }
                    foreach (glob($documentSource . '/*.enc') ?: [] as $sourceFile) {
                        if (is_link($sourceFile) || !is_file($sourceFile)) {
                            continue;
                        }
                        $targetFile = $temporaryDocuments . DIRECTORY_SEPARATOR . basename($sourceFile);
                        if (!copy($sourceFile, $targetFile)) {
                            throw new RuntimeException('Não foi possível copiar um documento criptografado.');
                        }
                        @chmod($targetFile, 0600);
                    }
                    if (!rename($temporaryDocuments, $documentDestination)) {
                        throw new RuntimeException('Não foi possível finalizar a cópia dos documentos criptografados.');
                    }
                    $temporaryDocuments = null;
                }
            }

            return [
                'filename' => $filename,
                'path' => $destination,
                'documents_path' => $documentDestination,
            ];
        } catch (Throwable $exception) {
            foreach ([$temporaryDatabase, $destination] as $file) {
                if (is_string($file) && is_file($file)) {
                    @unlink($file);
                }
            }
            foreach ([$temporaryDocuments, $documentDestination] as $directory) {
                if (is_string($directory) && is_dir($directory)) {
                    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                        if (is_file($file) || is_link($file)) {
                            @unlink($file);
                        }
                    }
                    @rmdir($directory);
                }
            }
            throw $exception;
        }
    }

    public static function directory(): string
    {
        $configured = Config::get('BACKUP_PATH', 'storage/backups');
        if ($configured === null || trim($configured) === '') {
            throw new RuntimeException('BACKUP_PATH não foi configurado.');
        }

        $isAbsolute = str_starts_with($configured, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $configured) === 1;

        return $isAbsolute
            ? $configured
            : NEWDOC_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configured);
    }
}
