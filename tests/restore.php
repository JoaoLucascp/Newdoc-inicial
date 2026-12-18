<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\BackupService;
use NewDoc\BackupRetention;
use NewDoc\BackupScheduler;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\RestoreService;

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-restore-test-' . bin2hex(random_bytes(6));
$databaseDirectory = $workspace . DIRECTORY_SEPARATOR . 'database';
$backupDirectory = $workspace . DIRECTORY_SEPARATOR . 'backups';
$documentsDirectory = $workspace . DIRECTORY_SEPARATOR . 'documents';
foreach ([$databaseDirectory, $backupDirectory, $documentsDirectory] as $directory) {
    if (!mkdir($directory, 0700, true)) {
        throw new RuntimeException('Não foi possível preparar o ambiente temporário de restauração.');
    }
}
$databasePath = $databaseDirectory . DIRECTORY_SEPARATOR . 'newdoc.sqlite';
$key = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
$previousEnv = [];
foreach (['DB_PATH', 'BACKUP_PATH', 'NEWDOC_TEST_DOCUMENTS_PATH', 'CREDENTIALS_KEY', 'RESTORE_LOCK_PATH'] as $name) {
    $previousEnv[$name] = getenv($name);
}
$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
$previousPost = $_POST;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Falha na restauração segura: ' . $message);
    }
};
$expectFailure = static function (callable $callback, string $message) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    $assert(false, $message);
};

try {
    putenv('DB_PATH=' . $databasePath);
    putenv('BACKUP_PATH=' . $backupDirectory);
    putenv('NEWDOC_TEST_DOCUMENTS_PATH=' . $documentsDirectory);
    putenv('RESTORE_LOCK_PATH=' . $workspace . DIRECTORY_SEPARATOR . 'restore.lock');
    putenv('CREDENTIALS_KEY=' . $key);
    Database::resetConnection();

    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $now = date('Y-m-d H:i:s');
    $userInsert = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role, active, created_at, updated_at)
         VALUES (:name, :email, :password, :role, 1, :created, :updated)'
    );
    foreach (['admin', 'technician', 'viewer'] as $role) {
        $userInsert->execute([
            'name' => 'Usuário ' . $role,
            'email' => $role . '@restore.test',
            'password' => password_hash('Senha de teste 2026!', PASSWORD_DEFAULT),
            'role' => $role,
            'created' => $now,
            'updated' => $now,
        ]);
    }
    $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchColumn();
    $technicianId = (int) $pdo->query("SELECT id FROM users WHERE role = 'technician'")->fetchColumn();
    $viewerId = (int) $pdo->query("SELECT id FROM users WHERE role = 'viewer'")->fetchColumn();

    $pdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, :status, :created, :updated)'
    )->execute(['name' => 'Empresa do snapshot', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    $companyId = (int) $pdo->lastInsertId();

    $plainDocument = 'Documento corporativo original para teste de restauração.';
    $storedFilename = bin2hex(random_bytes(24)) . '.enc';
    $encryptedDocument = CredentialCipher::encrypt($plainDocument);
    file_put_contents($documentsDirectory . DIRECTORY_SEPARATOR . $storedFilename, $encryptedDocument);
    $pdo->prepare(
        'INSERT INTO documents
            (company_id, original_filename, stored_filename, file_path, file_hash_sha256,
             file_size_bytes, document_type, source_status, is_current, uploaded_by, created_at, updated_at)
         VALUES
            (:company, :original, :stored, :path, :hash, :size, :type, :status, 0, :user, :created, :updated)'
    )->execute([
        'company' => $companyId,
        'original' => 'documento.txt',
        'stored' => $storedFilename,
        'path' => 'documents/' . $storedFilename,
        'hash' => hash('sha256', $plainDocument),
        'size' => strlen($plainDocument),
        'type' => 'outro',
        'status' => 'validado',
        'user' => $adminId,
        'created' => $now,
        'updated' => $now,
    ]);

    // Autorização e CSRF são verificadas no roteador/controller antes de chamar o serviço.
    $csrf = bin2hex(random_bytes(32));
    $_SESSION = ['_csrf' => $csrf, 'user' => ['id' => $adminId, 'role' => 'admin']];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar/listar';
    $_POST = ['_csrf' => 'csrf-invalido', 'restore_path' => $backupDirectory];
    $badCsrf = (new Application($pdo))->handle();
    $assert($badCsrf->status === 419, 'CSRF inválido bloqueia a listagem de backups');

    $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar';
    $_POST = [
        '_csrf' => 'csrf-invalido',
        'restore_path' => $backupDirectory,
        'restore_filename' => 'newdoc-20261216-010101-deadbeef.sqlite',
        'restore_confirmation' => 'RESTAURAR',
    ];
    $badRestoreCsrf = (new Application($pdo))->handle();
    $assert($badRestoreCsrf->status === 419, 'CSRF inválido bloqueia a execução da restauração');
    $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar/listar';

    foreach (['technician' => $technicianId, 'viewer' => $viewerId] as $role => $roleId) {
        $_SESSION = ['_csrf' => $csrf, 'user' => ['id' => $roleId, 'role' => $role]];
        $_POST = ['_csrf' => $csrf, 'restore_path' => $backupDirectory];
        $deniedList = (new Application($pdo))->handle();
        $assert($deniedList->status === 403, 'perfil ' . $role . ' não pode listar backups para restauração');

        $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar';
        $_POST = [
            '_csrf' => $csrf,
            'restore_path' => $backupDirectory,
            'restore_filename' => 'newdoc-20261216-010101-deadbeef.sqlite',
            'restore_confirmation' => 'RESTAURAR',
        ];
        $deniedRestore = (new Application($pdo))->handle();
        $assert($deniedRestore->status === 403, 'perfil ' . $role . ' não pode executar restauração');
        $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar/listar';
    }

    $_SESSION = ['_csrf' => $csrf, 'user' => ['id' => $adminId, 'role' => 'admin']];
    $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar';
    $_POST = [
        '_csrf' => $csrf,
        'restore_path' => $backupDirectory,
        'restore_filename' => 'newdoc-20261216-010101-deadbeef.sqlite',
        'restore_confirmation' => 'RESTAURAR-ERRADO',
    ];
    $badConfirmation = (new Application($pdo))->handle();
    $assert($badConfirmation->status === 303, 'admin precisa digitar exatamente RESTAURAR');
    $_SERVER['REQUEST_URI'] = '/configuracoes/backup/restaurar/listar';

    BackupScheduler::setExecutorForTests(static fn (string $command, array $arguments): array => ['output' => [], 'code' => 1]);
    $_SESSION = ['_csrf' => $csrf, 'user' => ['id' => $adminId, 'role' => 'admin']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/configuracoes/backup';
    $_POST = [];
    $page = (new Application($pdo))->handle();
    $assert($page->status === 200
        && !str_contains($page->body, '<h2>Restauração de backup</h2>')
        && !str_contains($page->body, 'backup-restore-panel')
        && str_contains($page->body, 'data-restore-dialog')
        && str_contains($page->body, 'name="restore_confirmation"')
        && str_contains($page->body, 'CREDENTIALS_KEY'), 'tela admin não exibe card separado e mantém modal, tooltip e confirmação explícita');
    BackupScheduler::setExecutorForTests(null);

    $snapshot = BackupService::create(true, 'cli');
    $filename = $snapshot['filename'];
    $assert(is_file($snapshot['path']) && is_dir($snapshot['documents_path']), 'backup inicial contém SQLite e pasta .documents');
    $listedSnapshots = RestoreService::listValidBackups($backupDirectory);
    $assert(in_array($filename, array_column($listedSnapshots, 'filename'), true), 'listagem retorna snapshot íntegro e compatível');

    $pdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, :status, :created, :updated)'
    )->execute(['name' => 'Empresa que deve desaparecer', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 2, 'banco ativo foi alterado após o snapshot');
    // PDOStatement mantém uma referência à conexão SQLite mesmo após $pdo = null.
    $userInsert = null;
    $pdo = null;
    Database::resetConnection();
    gc_collect_cycles();

    $expectFailure(
        static fn () => RestoreService::validateSourceDirectory($backupDirectory . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'),
        'path traversal é rejeitado'
    );
    $expectFailure(
        static fn () => RestoreService::validateSourceDirectory($workspace . DIRECTORY_SEPARATOR . 'pasta-inexistente'),
        'pasta inexistente é rejeitada'
    );
    $expectFailure(
        static fn () => RestoreService::validateSourceDirectory('\\\\servidor\\compartilhamento'),
        'caminho UNC é rejeitado'
    );

    $corruptFilename = 'newdoc-20260101-010101-deadbeef.sqlite';
    file_put_contents($backupDirectory . DIRECTORY_SEPARATOR . $corruptFilename, 'SQLite corrompido');
    $validBackups = RestoreService::listValidBackups($backupDirectory);
    $assert(!in_array($corruptFilename, array_column($validBackups, 'filename'), true), 'snapshot corrompido não aparece na lista de backups válidos');
    $expectFailure(
        static fn () => RestoreService::restore($backupDirectory, $corruptFilename),
        'snapshot corrompido é rejeitado antes de tocar no banco ativo'
    );

    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $expectFailure(
        static fn () => RestoreService::restore($backupDirectory, $filename),
        'documentos criptografados com outra CREDENTIALS_KEY são rejeitados'
    );
    putenv('CREDENTIALS_KEY=' . $key);

    $failureDb = Database::connection();
    $failureAuditBeforeRestore = (int) $failureDb->query(
        "SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backups' AND field_name = 'restore_failure'"
    )->fetchColumn();
    $failureHistoryBeforeRestore = (int) $failureDb->query(
        "SELECT COUNT(*) FROM system_backup_runs WHERE status = 'failure' AND source_mode = 'restore'"
    )->fetchColumn();
    $assert($failureAuditBeforeRestore >= 1, 'falhas de validação são registradas na auditoria antes da troca');
    $assert($failureHistoryBeforeRestore >= 1, 'falhas de validação são registradas no histórico antes da troca');
    $assert((int) $failureDb->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 2,
        'tentativas inválidas não alteraram os dados ativos');
    $failureDb = null;
    Database::resetConnection();

    $beforeRestorePdo = Database::connection();
    $assert(
        strtolower((string) $beforeRestorePdo->query('PRAGMA journal_mode')->fetchColumn()) === 'wal',
        'banco ativo usa WAL antes da restauração'
    );
    $beforeRestorePdo = null;
    Database::resetConnection();
    gc_collect_cycles();

    // Exercita também o contrato usado pelo fluxo HTTP: o callback libera a referência
    // externa antes de o serviço abrir uma conexão isolada para sair do modo WAL.
    $restorePdo = Database::connection();
    $result = RestoreService::restore(
        $backupDirectory,
        $filename,
        $restorePdo,
        static function () use (&$restorePdo): void {
            $restorePdo = null;
            Database::resetConnection();
        }
    );
    $assert($result['filename'] === $filename && $result['documents'] === 1, 'serviço conclui restauração e informa os documentos verificados');
    $assert(is_file($backupDirectory . DIRECTORY_SEPARATOR . $result['pre_restore_backup']), 'backup de segurança pré-restauração foi criado');
    $assert(is_dir($backupDirectory . DIRECTORY_SEPARATOR . $result['pre_restore_backup'] . '.documents'), 'backup pré-restauração também preserva documentos criptografados');
    $preRestorePdo = new PDO('sqlite:' . $backupDirectory . DIRECTORY_SEPARATOR . $result['pre_restore_backup'], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $assert((int) $preRestorePdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 2,
        'backup de segurança preserva o estado imediatamente anterior à restauração');
    $preRestorePdo = null;

    $restored = Database::connection();
    $assert(
        strtolower((string) $restored->query('PRAGMA journal_mode')->fetchColumn()) === 'wal',
        'banco restaurado reabre em WAL após a troca'
    );
    $companyNames = $restored->query('SELECT name FROM companies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $assert($companyNames === ['Empresa do snapshot'], 'banco ativo foi substituído pelo snapshot selecionado');
    $restoredDocument = $restored->query('SELECT stored_filename, file_hash_sha256 FROM documents')->fetch();
    $restoredEncrypted = file_get_contents($documentsDirectory . DIRECTORY_SEPARATOR . $restoredDocument['stored_filename']);
    $assert(is_string($restoredEncrypted)
        && CredentialCipher::decrypt($restoredEncrypted) === $plainDocument
        && hash_equals($restoredDocument['file_hash_sha256'], hash('sha256', CredentialCipher::decrypt($restoredEncrypted))),
        'documento criptografado foi restaurado e descriptografado sem alteração');

    $successAudit = (int) $restored->query(
        "SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backups' AND field_name = 'restore_success'"
    )->fetchColumn();
    $historySuccess = (int) $restored->query(
        "SELECT COUNT(*) FROM system_backup_runs WHERE status = 'success' AND source_mode = 'restore'"
    )->fetchColumn();
    $assert($successAudit >= 1, 'sucesso da restauração é registrado na auditoria');
    $assert($historySuccess >= 1, 'histórico identifica explicitamente a operação de restauração');
    $restored = null;
    Database::resetConnection();

    // Retenção com mais de 30 backups: o snapshot escolhido para restauração é o mais antigo e não pode ser apagado.
    $retentionPdo = Database::connection();
    $retentionPdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, :status, :created, :updated)'
    )->execute(['name' => 'Empresa do backup antigo', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    $retentionPdo = null;
    $oldSnapshot = BackupService::create(true, 'cli');
    $oldestName = 'newdoc-20190101-000000-0badc0de.sqlite';
    $oldestPath = $backupDirectory . DIRECTORY_SEPARATOR . $oldestName;
    $assert(
        $oldSnapshot['documents_path'] !== null
        && rename($oldSnapshot['path'], $oldestPath)
        && rename($oldSnapshot['documents_path'], $oldestPath . '.documents'),
        'snapshot antigo preparado para o teste de retenção'
    );

    // Modelo mínimo de SQLite íntegro: a retenção só considera backups que passam no integrity_check.
    $tinyPath = $backupDirectory . DIRECTORY_SEPARATOR . 'modelo-minimo.tmp';
    $tiny = new PDO('sqlite:' . $tinyPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiny->exec('CREATE TABLE modelo (x INTEGER)');
    $tiny = null;
    $newestControlName = 'newdoc-20290101-000000-0000ffff.sqlite';
    $extraNames = [];
    for ($i = 1; $i <= 31; $i++) {
        $extraName = sprintf('newdoc-202001%02d-000000-%08x', $i, $i) . '.sqlite';
        $assert(copy($tinyPath, $backupDirectory . DIRECTORY_SEPARATOR . $extraName), 'backups intermediários criados para o teste de retenção');
        $extraNames[] = $extraName;
    }

    // Controle: o mesmo cenário, em pastas separadas, com e sem o parâmetro de preservação.
    $retentionControl = static function (string $name, ?string $preserve) use ($backupDirectory, $tinyPath, $oldestName, $extraNames, $newestControlName, $assert): bool {
        $directory = $backupDirectory . DIRECTORY_SEPARATOR . $name;
        $assert(mkdir($directory, 0700, true), 'pasta de controle de retenção criada');
        foreach (array_merge([$oldestName], $extraNames, [$newestControlName]) as $backupName) {
            $assert(copy($tinyPath, $directory . DIRECTORY_SEPARATOR . $backupName), 'backups de controle criados');
        }
        BackupRetention::prune($directory, $newestControlName, $preserve);
        $kept = is_file($directory . DIRECTORY_SEPARATOR . $oldestName);
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
            @unlink($item);
        }
        @rmdir($directory);
        return $kept;
    };
    $assert($retentionControl('controle-sem-preservar', null) === false, 'controle: sem preservação, a retenção apaga o backup mais antigo (o teste é sensível ao defeito)');
    $assert($retentionControl('controle-com-preservar', $oldestName) === true, 'a retenção preserva o snapshot informado mesmo fora dos 30 mais recentes');

    // Fluxo real: restaurar o snapshot mais antigo com 35 backups válidos na pasta.
    $retentionPdo = Database::connection();
    $retentionPdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, :status, :created, :updated)'
    )->execute(['name' => 'Empresa posterior ao backup antigo', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    $retentionResult = RestoreService::restore(
        $backupDirectory,
        $oldestName,
        $retentionPdo,
        static function () use (&$retentionPdo): void {
            $retentionPdo = null;
            Database::resetConnection();
        }
    );
    $assert($retentionResult['filename'] === $oldestName, 'restauração do snapshot mais antigo concluída');
    $assert(is_file($oldestPath) && is_dir($oldestPath . '.documents'), 'a retenção preservou o snapshot restaurado e seus documentos');
    $remainingBackups = array_values(array_diff(
        array_map('basename', glob($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: []),
        [$corruptFilename]
    ));
    $assert(count($remainingBackups) === 31, 'restam os 30 backups mais recentes e o snapshot preservado (encontrados: ' . count($remainingBackups) . ')');
    $assert(!is_file($backupDirectory . DIRECTORY_SEPARATOR . $extraNames[3]) && is_file($backupDirectory . DIRECTORY_SEPARATOR . $extraNames[4]), 'a retenção continua apagando apenas os backups excedentes mais antigos');
    $afterRetentionRestore = Database::connection();
    $retentionCompanies = $afterRetentionRestore->query('SELECT name FROM companies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $afterRetentionRestore = null;
    Database::resetConnection();
    gc_collect_cycles();
    $assert($retentionCompanies === ['Empresa do snapshot', 'Empresa do backup antigo'], 'o banco ativo voltou ao estado do snapshot antigo restaurado');

    echo "OK: restauração admin-only, CSRF, path traversal/UNC, rejeição de snapshot corrompido e chave incompatível, backup pré-restauração, SQLite, documentos criptografados, auditoria e preservação pela retenção do snapshot antigo restaurado entre mais de 30 backups.\n";
} finally {
    BackupScheduler::setExecutorForTests(null);
    Database::resetConnection();
    gc_collect_cycles();
    foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
        if (is_file($item) || is_link($item)) {
            @unlink($item);
        } elseif (is_dir($item)) {
            foreach (glob($item . DIRECTORY_SEPARATOR . '*') ?: [] as $child) {
                if (is_file($child) || is_link($child)) @unlink($child);
            }
            @rmdir($item);
        }
    }
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $workspace . DIRECTORY_SEPARATOR . 'restore.lock'] as $file) {
        if (is_file($file)) @unlink($file);
    }
    foreach (glob($documentsDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file) || is_link($file)) @unlink($file);
    }
    @rmdir($documentsDirectory);
    @rmdir($backupDirectory);
    @rmdir($databaseDirectory);
    @rmdir($workspace);
    foreach ($previousEnv as $name => $value) {
        if ($value === false) putenv($name);
        else putenv($name . '=' . $value);
    }
    $_SESSION = $previousSession;
    $_SERVER = $previousServer;
    $_POST = $previousPost;
}
