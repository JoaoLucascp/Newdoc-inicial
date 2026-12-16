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
    public static function create(bool $includeDocuments = true, string $sourceMode = 'manual', ?string $preserveFilename = null): array
    {
        $startedAt = date('Y-m-d H:i:s');
        $startedClock = microtime(true);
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
                $configuredDocuments = Config::get('NEWDOC_TEST_DOCUMENTS_PATH', 'storage/documents') ?? 'storage/documents';
                $documentDriveAbsolute = strlen($configuredDocuments) >= 3
                    && ctype_alpha($configuredDocuments[0])
                    && $configuredDocuments[1] === ':'
                    && in_array($configuredDocuments[2], ['\\', '/'], true);
                $documentSource = str_starts_with($configuredDocuments, DIRECTORY_SEPARATOR) || $documentDriveAbsolute
                    ? $configuredDocuments
                    : NEWDOC_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configuredDocuments);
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

            $sizeBytes = (int) filesize($destination);
            BackupRunHistory::record('success', $sourceMode, $startedAt, (int) round((microtime(true) - $startedClock) * 1000), $filename, $sizeBytes);
            // Retenção ocorre somente após o banco e os documentos terem sido finalizados.
            try {
                BackupRetention::prune($backupDirectory, $filename, $preserveFilename);
            } catch (Throwable $retentionException) {
                error_log('[NewDOC][backup-retention] Falha na limpeza automática: ' . get_class($retentionException));
            }

            return ['filename' => $filename, 'path' => $destination, 'documents_path' => $documentDestination];
        } catch (Throwable $exception) {
            try {
                BackupRunHistory::record('failure', $sourceMode, $startedAt, (int) round((microtime(true) - $startedClock) * 1000), null, null, get_class($exception) . ': ' . $exception->getMessage());
            } catch (Throwable $historyException) {
                error_log('[NewDOC][backup-history] Falha ao persistir histórico: ' . get_class($historyException));
            }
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
        $configured = null;
        try {
            $configured = Database::connection()->query(
                'SELECT backup_path FROM system_backup_settings WHERE id = 1'
            )->fetchColumn();
        } catch (Throwable) {
            // Compatibilidade com testes/instalações anteriores à migration 014.
        }

        $persisted = is_string($configured) && trim($configured) !== '';
        if (!$persisted) {
            $configured = Config::get('BACKUP_PATH', 'storage/backups');
        }
        if ($configured === null || trim($configured) === '') {
            throw new RuntimeException('Diretório de backup não configurado.');
        }

        $isAbsolute = str_starts_with($configured, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configured) === 1;
        $path = $isAbsolute
            ? $configured
            : NEWDOC_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configured);

        if (!$persisted && !$isAbsolute && !is_dir($path) && !is_link($path)) {
            if (!mkdir($path, 0700, true) && !is_dir($path)) {
                throw new RuntimeException('Não foi possível criar a pasta padrão de backup.');
            }
        }

        return self::validateDirectory($path);
    }

    public static function validateDirectory(string $candidate): string
    {
        $candidate = trim($candidate);
        if ($candidate === '' || str_contains($candidate, "\0")
            || str_starts_with($candidate, '\\\\')
            || str_starts_with($candidate, '//')
            || str_starts_with($candidate, '\\\\?\\')
            || str_starts_with($candidate, '\\\\.\\')) {
            throw new RuntimeException('Informe uma pasta local válida. Caminhos de rede não são permitidos.');
        }

        if (DIRECTORY_SEPARATOR === chr(92)) {
            if (preg_match('/^[A-Za-z]:[\\\\\\/]/', $candidate) !== 1) {
                throw new RuntimeException('Use um caminho absoluto em uma unidade local do servidor.');
            }
            $drive = strtoupper(substr($candidate, 0, 2));
            $command = 'powershell.exe -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_LogicalDisk | Where-Object DeviceID -eq '
                . "'" . $drive . "'" . ').DriveType"';
            $output = [];
            $exitCode = 1;
            @exec($command, $output, $exitCode);
            if ($exitCode !== 0 || trim(implode('', $output)) !== '3') {
                throw new RuntimeException('A pasta deve estar em disco local fixo. Unidades de rede ou removíveis não são permitidas.');
            }
        } elseif (!str_starts_with($candidate, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Informe um caminho absoluto para a pasta de backup.');
        }

        if (self::hasSymlinkComponent($candidate)) {
            throw new RuntimeException('A pasta informada não pode conter links simbólicos.');
        }
        $real = realpath($candidate);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('A pasta informada precisa existir, ser gravável e não pode ser um link simbólico.');
        }

        $database = realpath(Database::path());
        $databaseDirectory = $database !== false ? dirname($database) : realpath(dirname(Database::path()));
        if ($databaseDirectory !== false) {
            $normalizedReal = rtrim(strtolower($real), DIRECTORY_SEPARATOR);
            $normalizedDb = rtrim(strtolower($databaseDirectory), DIRECTORY_SEPARATOR);
            $separator = DIRECTORY_SEPARATOR;
            if ($normalizedReal === $normalizedDb
                || str_starts_with($normalizedDb . $separator, $normalizedReal . $separator)) {
                throw new RuntimeException('A pasta de backup deve ser separada do diretório do banco de dados.');
            }
        }

        return $real;
    }
    private static function hasSymlinkComponent(string $path): bool
    {
        $normalized = str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $path);
        if (DIRECTORY_SEPARATOR === chr(92)) {
            $current = substr($normalized, 0, 3);
            $remaining = substr($normalized, 3);
        } else {
            $current = DIRECTORY_SEPARATOR;
            $remaining = ltrim($normalized, DIRECTORY_SEPARATOR);
        }

        foreach (explode(DIRECTORY_SEPARATOR, $remaining) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return true;
            }
            $current = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) {
                return true;
            }
        }
        return false;
    }

}
