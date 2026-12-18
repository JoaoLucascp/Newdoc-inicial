<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use RuntimeException;
use Throwable;

final class RestoreService
{
    private const SNAPSHOT_PATTERN = '/\\Anewdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.sqlite\\z/D';
    private const REQUIRED_TABLES = [
        'users', 'companies', 'documents', 'audit_logs', 'newsic_instances',
        'newbot_instances', 'newvoz_lines', 'system_backup_settings', 'system_backup_runs', 'schema_migrations',
    ];
    private const REQUIRED_COLUMNS = [
        'users' => ['id', 'email', 'role', 'password_hash'],
        'companies' => ['id', 'name'],
        'documents' => ['id', 'stored_filename', 'file_hash_sha256', 'file_size_bytes'],
        'audit_logs' => ['id', 'action', 'table_name'],
        'newsic_instances' => ['id', 'company_id'],
        'newbot_instances' => ['id', 'company_id'],
        'newvoz_lines' => ['id', 'company_id'],
        'system_backup_settings' => ['id'],
        'system_backup_runs' => ['id', 'status', 'filename'],
        'schema_migrations' => ['version', 'applied_at'],
    ];

    public static function validateSourceDirectory(string $candidate): string
    {
        $candidate = trim($candidate);
        if ($candidate === '' || str_contains($candidate, "\0")
            || str_contains($candidate, '..')
            || str_starts_with($candidate, '\\\\')
            || str_starts_with($candidate, '//')
            || str_starts_with($candidate, '\\\\?\\')
            || str_starts_with($candidate, '\\\\.\\')) {
            throw new RuntimeException('Informe uma pasta local válida. Caminhos relativos, traversal e caminhos de rede não são permitidos.');
        }

        if (DIRECTORY_SEPARATOR === chr(92)) {
            if (strlen($candidate) < 3 || !ctype_alpha($candidate[0]) || $candidate[1] !== ':' || !in_array($candidate[2], ['\\', '/'], true)) {
                throw new RuntimeException('Use um caminho absoluto em uma unidade local do servidor.');
            }
            $drive = strtoupper(substr($candidate, 0, 2));
            $output = [];
            $exitCode = 1;
            $command = 'powershell.exe -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_LogicalDisk | Where-Object DeviceID -eq ' . "'" . $drive . "'" . ').DriveType"';
            @exec($command, $output, $exitCode);
            if ($exitCode !== 0 || trim(implode('', $output)) !== '3') {
                throw new RuntimeException('A pasta de origem deve estar em disco local fixo. Unidades de rede ou removíveis não são permitidas.');
            }
        } elseif (!str_starts_with($candidate, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Informe um caminho absoluto para a pasta de backups.');
        }

        if (self::hasSymlinkComponent($candidate)) {
            throw new RuntimeException('A pasta de origem não pode conter links simbólicos.');
        }
        $real = realpath($candidate);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            throw new RuntimeException('A pasta de origem precisa existir e ser legível pelo servidor.');
        }

        $root = realpath(NEWDOC_ROOT);
        $public = realpath(NEWDOC_ROOT . DIRECTORY_SEPARATOR . 'public');
        $app = realpath(NEWDOC_ROOT . DIRECTORY_SEPARATOR . 'app');
        $vendor = realpath(NEWDOC_ROOT . DIRECTORY_SEPARATOR . 'vendor');
        $migrations = realpath(NEWDOC_ROOT . DIRECTORY_SEPARATOR . 'database');
        $documents = realpath(self::documentsPath());
        $database = realpath(Database::path());
        $databaseDirectory = $database !== false ? dirname($database) : realpath(dirname(Database::path()));
        $normalized = self::normalize($real);
        foreach ([$public, $app, $vendor, $migrations, $documents] as $blocked) {
            if ($blocked !== false) {
                $blockedPath = self::normalize($blocked);
                if ($normalized === $blockedPath
                    || str_starts_with($normalized, $blockedPath . DIRECTORY_SEPARATOR)
                    || str_starts_with($blockedPath, $normalized . DIRECTORY_SEPARATOR)) {
                    throw new RuntimeException('A pasta selecionada é uma pasta interna protegida do NewDOC ou contém diretórios internos.');
                }
            }
        }
        if ($databaseDirectory !== false) {
            $databaseDirectoryPath = self::normalize($databaseDirectory);
            if ($normalized === $databaseDirectoryPath
                || str_starts_with($databaseDirectoryPath, $normalized . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('A pasta de origem deve ser separada do diretório do banco de dados.');
            }
        }
        if ($root !== false && $normalized === self::normalize($root)) {
            throw new RuntimeException('A raiz do NewDOC não pode ser usada como pasta de origem.');
        }
        if ($root !== false && $normalized === self::normalize($root . DIRECTORY_SEPARATOR . 'storage')) {
            throw new RuntimeException('Selecione a pasta específica de backups, não a pasta storage.');
        }

        return $real;
    }

    /** @return list<array{filename:string,path:string,created_at:string,size:int,documents:int}> */
    public static function listValidBackups(string $sourceDirectory): array
    {
        $directory = self::validateSourceDirectory($sourceDirectory);
        $items = [];
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [] as $path) {
            $filename = basename($path);
            if (preg_match(self::SNAPSHOT_PATTERN, $filename) !== 1 || is_link($path) || !is_file($path)) {
                continue;
            }
            try {
                $details = self::validateSnapshot($directory, $filename);
                $createdAt = \DateTimeImmutable::createFromFormat('!Ymd-His', substr($filename, 7, 15));
                $items[] = [
                    'filename' => $filename,
                    'path' => $path,
                    'created_at' => $createdAt instanceof \DateTimeImmutable ? $createdAt->format('d/m/Y H:i:s') : 'Data indisponível',
                    'size' => (int) filesize($path),
                    'documents' => $details['documents'],
                ];
            } catch (Throwable) {
                // A listagem omite arquivos inválidos sem revelar detalhes internos.
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));
        return array_slice($items, 0, 100);
    }

    /**
     * @param callable|null $disconnect encerra referências PDO mantidas pela camada HTTP.
     * @return array{filename:string,pre_restore_backup:string,documents:int}
     */
    public static function restore(string $sourceDirectory, string $filename, ?PDO &$activePdo = null, ?callable $disconnect = null): array
    {
        $lock = RestoreLock::acquireExclusive();
        try {
            return self::restoreLocked($sourceDirectory, $filename, $activePdo, $disconnect);
        } finally {
            RestoreLock::release($lock);
        }
    }

    private static function restoreLocked(string $sourceDirectory, string $filename, ?PDO &$activePdo = null, ?callable $disconnect = null): array
    {
        $startedAt = date('Y-m-d H:i:s');
        $startedClock = microtime(true);
        try {
            if ($activePdo !== null && $disconnect === null) {
                throw new RuntimeException('A restauração web exige um callback para liberar todas as referências PDO ativas.');
            }
            $directory = self::validateSourceDirectory($sourceDirectory);
            if (preg_match(self::SNAPSHOT_PATTERN, $filename) !== 1) {
                throw new RuntimeException('Selecione um arquivo de backup válido.');
            }
            $snapshot = $directory . DIRECTORY_SEPARATOR . $filename;
            if (is_link($snapshot) || !is_file($snapshot) || realpath(dirname($snapshot)) !== realpath($directory)) {
                throw new RuntimeException('O arquivo de backup selecionado não existe na pasta informada.');
            }

            // A validação integral e a compatibilidade criptográfica ocorrem antes de qualquer alteração ativa.
            $validated = self::validateSnapshot($directory, $filename);
            $preRestore = BackupService::create(true, 'cli', $filename);
        } catch (Throwable $exception) {
            self::recordFailure($activePdo, $startedAt, $startedClock, $exception);
            throw $exception;
        }

        $databasePath = Database::path();
        $databaseDirectory = dirname($databasePath);
        $documentsPath = self::documentsPath();
        if (!is_dir($databaseDirectory) || !is_writable($databaseDirectory)) {
            $exception = new RuntimeException('O diretório do banco ativo não está disponível para restauração.');
            self::recordFailure($activePdo, $startedAt, $startedClock, $exception);
            throw $exception;
        }
        $storageParent = dirname($documentsPath);
        if (!is_dir($storageParent) && !mkdir($storageParent, 0700, true) && !is_dir($storageParent)) {
            $exception = new RuntimeException('Não foi possível preparar o armazenamento de documentos.');
            self::recordFailure($activePdo, $startedAt, $startedClock, $exception);
            throw $exception;
        }

        $suffix = '.restore-' . bin2hex(random_bytes(8));
        $stagedDatabase = $databasePath . $suffix . '.sqlite';
        $rollbackDatabase = $databasePath . $suffix . '.previous';
        $stagedDocuments = $documentsPath . $suffix;
        $rollbackDocuments = $documentsPath . $suffix . '.previous';
        $databaseMoved = false;
        $documentsMoved = false;
        $newDatabaseInstalled = false;
        $newDocumentsInstalled = false;
        $connectionClosed = false;
        try {
            if (!copy($snapshot, $stagedDatabase)) {
                throw new RuntimeException('Não foi possível preparar o banco restaurado.');
            }
            @chmod($stagedDatabase, 0600);
            if (!mkdir($stagedDocuments, 0700, true)) {
                throw new RuntimeException('Não foi possível preparar os documentos restaurados.');
            }
            $sourceDocuments = $snapshot . '.documents';
            if (is_link($sourceDocuments)
                || ($validated['documents'] > 0 && !is_dir($sourceDocuments))
                || (file_exists($sourceDocuments) && !is_dir($sourceDocuments))) {
                throw new RuntimeException('A pasta .documents associada ao backup é inválida ou está ausente.');
            }
            foreach ($validated['document_files'] as $storedFilename) {
                $sourceFile = $sourceDocuments . DIRECTORY_SEPARATOR . $storedFilename;
                $targetFile = $stagedDocuments . DIRECTORY_SEPARATOR . $storedFilename;
                if (is_link($sourceFile) || !is_file($sourceFile) || !copy($sourceFile, $targetFile)) {
                    throw new RuntimeException('Não foi possível preparar um documento criptografado.');
                }
                @chmod($targetFile, 0600);
            }

            $activePdo ??= Database::connection();

            // Primeiro consolida o WAL e exige a troca efetiva para DELETE. Nesse modo,
            // o SQLite encerra o ciclo de vida dos sidecars ao fechar a última conexão.
            // Isso evita renomear arquivos -wal/-shm ainda mapeados pelo Windows.
            $checkpointStatement = $activePdo->query('PRAGMA wal_checkpoint(TRUNCATE)');
            $checkpoint = $checkpointStatement->fetch(PDO::FETCH_NUM);
            $checkpointStatement = null;
            if (is_array($checkpoint) && isset($checkpoint[0]) && (int) $checkpoint[0] !== 0) {
                throw new RuntimeException('O SQLite ainda possui conexões ou transações ativas; a restauração foi interrompida sem substituir o banco.');
            }

            // Libera primeiro todas as referências externas e internas à conexão WAL.
            // Alterar journal_mode enquanto qualquer PDO/statement antigo permanece vivo
            // pode retornar "database is locked", especialmente no Windows.
            if ($disconnect !== null) {
                $disconnect();
            }
            $activePdo = null;
            Database::resetConnection();
            gc_collect_cycles();

            // A troca para DELETE é feita em uma conexão isolada, somente depois de
            // encerrar a conexão que estava usando WAL. O resultado é obrigatório.
            $journalPdo = new PDO('sqlite:' . $databasePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
            ]);
            $journalPdo->exec('PRAGMA busy_timeout = 5000');
            $journalModeStatement = $journalPdo->query('PRAGMA journal_mode=DELETE');
            $journalMode = strtolower((string) $journalModeStatement->fetchColumn());
            $journalModeStatement = null;
            if ($journalMode !== 'delete') {
                $journalPdo = null;
                throw new RuntimeException('Não foi possível encerrar o modo WAL do SQLite; a restauração foi interrompida sem substituir o banco.');
            }
            $journalPdo = null;
            $connectionClosed = true;
            gc_collect_cycles();

            // O modo DELETE deve remover os sidecars ao fechar a última conexão.
            // Se algum arquivo persistir, só o removemos depois de confirmar o fechamento;
            // se o Windows ainda o mantiver bloqueado, abortamos antes de mover o banco.
            foreach (['-wal', '-shm'] as $sidecarSuffix) {
                $sidecar = $databasePath . $sidecarSuffix;
                if (!file_exists($sidecar) && !is_link($sidecar)) {
                    continue;
                }
                if (is_link($sidecar) || !is_file($sidecar)) {
                    throw new RuntimeException('Um arquivo auxiliar do SQLite possui tipo inválido.');
                }
                if (!@unlink($sidecar)) {
                    throw new RuntimeException('Não foi possível liberar um arquivo auxiliar do SQLite após encerrar a conexão.');
                }
            }
            if (is_file($databasePath)) {
                if (!rename($databasePath, $rollbackDatabase)) {
                    throw new RuntimeException('Não foi possível preservar o banco atual para rollback.');
                }
                $databaseMoved = true;
            }
            if (is_dir($documentsPath)) {
                if (is_link($documentsPath) || !rename($documentsPath, $rollbackDocuments)) {
                    throw new RuntimeException('Não foi possível preservar os documentos atuais para rollback.');
                }
                $documentsMoved = true;
            }
            if (!rename($stagedDatabase, $databasePath)) {
                throw new RuntimeException('Não foi possível instalar o banco restaurado.');
            }
            $newDatabaseInstalled = true;
            if (!rename($stagedDocuments, $documentsPath)) {
                throw new RuntimeException('Não foi possível instalar os documentos restaurados.');
            }
            $newDocumentsInstalled = true;

            Database::resetConnection();
            $restoredPdo = Database::connection();
            MigrationRunner::migrate($restoredPdo);
            self::assertDatabaseHealthy($restoredPdo);
            Audit::record($restoredPdo, 'alteracao', 'system_backups', null, 'restore_success', null, false, null, $filename);
            BackupRunHistory::record(
                'success',
                'restore',
                $startedAt,
                (int) round((microtime(true) - $startedClock) * 1000),
                $filename,
                (int) filesize($databasePath)
            );

            self::removeTree($rollbackDocuments);
            if (is_file($rollbackDatabase)) {
                @unlink($rollbackDatabase);
            }
            return [
                'filename' => $filename,
                'pre_restore_backup' => $preRestore['filename'],
                'documents' => $validated['documents'],
            ];
        } catch (Throwable $exception) {
            if ($connectionClosed) {
                Database::resetConnection();
                $activePdo = null;
                $restoredPdo = null;
                gc_collect_cycles();
            }
            if ($newDocumentsInstalled && is_dir($documentsPath)) {
                self::removeTree($documentsPath);
            }
            if ($documentsMoved && is_dir($rollbackDocuments) && !file_exists($documentsPath)) {
                @rename($rollbackDocuments, $documentsPath);
            }
            if ($newDatabaseInstalled && is_file($databasePath)) {
                @unlink($databasePath);
            }
            // Só remova sidecars se o banco novo chegou a ser instalado.
            // Antes disso, os arquivos pertencem ao banco original e não podem ser tocados.
            if ($newDatabaseInstalled) {
                foreach ([$databasePath . '-wal', $databasePath . '-shm'] as $sidecar) {
                    if (is_file($sidecar) || is_link($sidecar)) {
                        @unlink($sidecar);
                    }
                }
            }
            if ($databaseMoved && is_file($rollbackDatabase) && !file_exists($databasePath)) {
                @rename($rollbackDatabase, $databasePath);
            }
            Database::resetConnection();
            try {
                if (!is_file($databasePath)) {
                    throw new RuntimeException('O banco ativo não foi recuperado após a falha.');
                }
                $failurePdo = Database::connection();
                Audit::record($failurePdo, 'alteracao', 'system_backups', null, 'restore_failure');
                BackupRunHistory::record(
                    'failure',
                    'restore',
                    $startedAt,
                    (int) round((microtime(true) - $startedClock) * 1000),
                    null,
                    null,
                    'restore_failed: ' . get_class($exception)
                );
            } catch (Throwable) {
                error_log('[NewDOC][restore] Falha ao registrar a operação de restauração.');
            }
            foreach ([$stagedDatabase] as $file) {
                if (is_file($file)) @unlink($file);
            }
            self::removeTree($stagedDocuments);
            throw $exception;
        }
    }

    /** @return array{documents:int,document_files:list<string>} */
    private static function validateSnapshot(string $directory, string $filename): array
    {
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Snapshot SQLite não encontrado ou ilegível.');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
        if (count($integrity) !== 1 || strtolower((string) $integrity[0]) !== 'ok') {
            throw new RuntimeException('O snapshot SQLite está corrompido.');
        }
        if ($pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('O snapshot contém referências inválidas.');
        }
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::REQUIRED_TABLES as $required) {
            if (!in_array($required, $tables, true)) {
                throw new RuntimeException('O snapshot não possui a estrutura mínima exigida pelo NewDOC.');
            }
        }
        foreach (self::REQUIRED_COLUMNS as $table => $requiredColumns) {
            $columns = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
            foreach ($requiredColumns as $column) {
                if (!in_array($column, $columns, true)) {
                    throw new RuntimeException('A estrutura de tabelas do snapshot é incompatível com o NewDOC.');
                }
            }
        }
        $documents = $pdo->query('SELECT stored_filename, file_hash_sha256, file_size_bytes FROM documents')->fetchAll();
        $pdo = null;

        $documentsDirectory = $path . '.documents';
        if (is_link($documentsDirectory)
            || ($documents !== [] && (!is_dir($documentsDirectory) || !is_readable($documentsDirectory)))
            || (file_exists($documentsDirectory) && !is_dir($documentsDirectory))) {
            throw new RuntimeException('A pasta .documents associada ao snapshot não foi encontrada ou não pode ser lida.');
        }
        $documentFiles = [];
        foreach ($documents as $document) {
            $stored = (string) $document['stored_filename'];
            if (preg_match('/\\A[a-f0-9]{48}\\.enc\\z/D', $stored) !== 1) {
                throw new RuntimeException('O snapshot contém um nome de documento inválido.');
            }
            $encryptedPath = $documentsDirectory . DIRECTORY_SEPARATOR . $stored;
            if (is_link($encryptedPath) || !is_file($encryptedPath) || !is_readable($encryptedPath)) {
                throw new RuntimeException('Um documento associado ao snapshot está ausente ou ilegível.');
            }
            $encrypted = file_get_contents($encryptedPath);
            if ($encrypted === false) {
                throw new RuntimeException('Não foi possível ler um documento do snapshot.');
            }
            $plain = CredentialCipher::decrypt($encrypted);
            if (strlen($plain) !== (int) $document['file_size_bytes']
                || !hash_equals((string) $document['file_hash_sha256'], hash('sha256', $plain))) {
                throw new RuntimeException('Um documento não passou na verificação criptográfica e de integridade.');
            }
            $documentFiles[] = $stored;
            unset($plain, $encrypted);
        }
        return ['documents' => count($documents), 'document_files' => $documentFiles];
    }

    private static function recordFailure(?PDO $activePdo, string $startedAt, float $startedClock, Throwable $exception): void
    {
        try {
            $pdo = $activePdo ?? Database::connection();
            Audit::record($pdo, 'alteracao', 'system_backups', null, 'restore_failure');
            BackupRunHistory::record(
                'failure',
                'restore',
                $startedAt,
                (int) round((microtime(true) - $startedClock) * 1000),
                null,
                null,
                'restore_failed: ' . get_class($exception)
            );
        } catch (Throwable) {
            error_log('[NewDOC][restore] Falha ao registrar a operação de restauração.');
        }
    }

    private static function assertDatabaseHealthy(PDO $pdo): void
    {
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
        if (count($integrity) !== 1 || strtolower((string) $integrity[0]) !== 'ok'
            || $pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('A validação do banco após a restauração falhou.');
        }
    }

    private static function documentsPath(): string
    {
        $configured = Config::get('NEWDOC_TEST_DOCUMENTS_PATH', 'storage/documents') ?? 'storage/documents';
        $driveAbsolute = strlen($configured) >= 3
            && ctype_alpha($configured[0])
            && $configured[1] === ':'
            && in_array($configured[2], ['\\', '/'], true);
        $absolute = str_starts_with($configured, DIRECTORY_SEPARATOR) || $driveAbsolute;
        return $absolute
            ? $configured
            : NEWDOC_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configured);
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
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') return true;
            $current = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) return true;
        }
        return false;
    }

    private static function normalize(string $path): string
    {
        $normalized = str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $path);
        if (DIRECTORY_SEPARATOR === chr(92)) {
            $normalized = strtolower($normalized);
        }
        return rtrim($normalized, DIRECTORY_SEPARATOR);
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) return;
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
            if (is_link($item) || is_file($item)) {
                @unlink($item);
            } elseif (is_dir($item)) {
                self::removeTree($item);
            }
        }
        @rmdir($directory);
    }
}
