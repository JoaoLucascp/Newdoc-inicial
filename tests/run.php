<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectPdoException(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (PDOException) {
        return;
    }

    throw new RuntimeException($message);
}

function createTempWorkspace(): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-test-' . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
    }

    return [
        'dir' => $dir,
        'db' => $dir . DIRECTORY_SEPARATOR . 'test.sqlite',
    ];
}

function cleanupWorkspace(string $dir, string $dbPath): void
{
    NewDoc\Database::resetConnection();
    gc_collect_cycles();

    foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    if (is_dir($dir)) {
        $items = glob($dir . DIRECTORY_SEPARATOR . '*');
        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_file($item)) {
                    unlink($item);
                }
            }
        }
        rmdir($dir);
    }
}

function runSubSuite(string $suite): string
{
    $scriptPath = __DIR__ . DIRECTORY_SEPARATOR . $suite;
    $stdoutPath = tempnam(sys_get_temp_dir(), 'newdoc-test-out-');
    $stderrPath = tempnam(sys_get_temp_dir(), 'newdoc-test-err-');

    expect(
        $stdoutPath !== false && $stderrPath !== false,
        'Não foi possível criar arquivos temporários para a suíte ' . $suite . '.'
    );

    try {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutPath, 'w'],
            2 => ['file', $stderrPath, 'w'],
        ];

        $process = proc_open([PHP_BINARY, $scriptPath], $descriptors, $pipes);
        expect(is_resource($process), 'Não foi possível iniciar a suíte ' . $suite . '.');

        fclose($pipes[0]);
        $exitCode = proc_close($process);

        $stdout = file_get_contents($stdoutPath);
        $stderr = file_get_contents($stderrPath);
        $outText = trim($stdout === false ? '' : $stdout);
        $errText = trim($stderr === false ? '' : $stderr);

        expect(
            $exitCode === 0 && str_starts_with($outText, 'OK:'),
            'A suíte ' . $suite . ' falhou (código ' . $exitCode . '): ' . trim($errText . "\n" . $outText)
        );

        return $outText;
    } finally {
        if (is_file($stdoutPath)) {
            unlink($stdoutPath);
        }
        if (is_file($stderrPath)) {
            unlink($stderrPath);
        }
    }
}

function testMigrationsAndCompanies(PDO $pdo, string $now): array
{
    $migrations = NewDoc\MigrationRunner::migrate($pdo);
    $expectedMigrations = [
        '001_initial_schema.sql',
        '002_newsic_schema.sql',
        '003_newbot_schema.sql',
        '004_newbot_management.sql',
        '005_newsic_routing_fields.sql',
        '006_newsic_network_details.sql',
        '007_user_permissions.sql',
        '008_audit_access_denied.sql',
        '009_newvoz_lines.sql',
        '011_device_tokens.sql',
        '012_helper_grants.sql',
        '013_system_backup_settings.sql',
        '014_system_backup_path.sql',
        '015_system_backup_runs.sql',
        '016_audit_logs_immutable.sql',
        '017_system_backup_restore_source.sql',
        '018_multiple_active_instances.sql',
        '019_newbot_attendant_password.sql',
    ];

    expect(
        $migrations === $expectedMigrations,
        'As migrations iniciais, Newsic, Newbot e Newvoz deveriam ser aplicadas.'
    );
    expect(NewDoc\MigrationRunner::migrate($pdo) === [], 'Migrations aplicadas não devem ser repetidas.');

    $insert = $pdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at)
         VALUES (:name, :status, :created_at, :updated_at)'
    );

    foreach (['Empresa Homônima', 'Empresa Homônima'] as $name) {
        $insert->execute([
            'name' => $name,
            'status' => 'inexistente',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    expect((int) $pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 2, 'Nomes iguais devem ser permitidos.');

    $firstId = (int) $pdo->query('SELECT id FROM companies ORDER BY id ASC LIMIT 1')->fetchColumn();
    $lastId = (int) $pdo->query('SELECT id FROM companies ORDER BY id DESC LIMIT 1')->fetchColumn();

    return [$firstId, $lastId];
}

function testNewsicAndAudit(PDO $pdo, int $companyId, string $now, string $secret): void
{
    $newsicInsert = $pdo->prepare(
        'INSERT INTO newsic_instances (company_id, server_name, status, created_at, updated_at)
         VALUES (:company_id, :server_name, :status, :created_at, :updated_at)'
    );
    $newsicInsert->execute([
        'company_id' => $companyId,
        'server_name' => 'IPBX primário',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $newsicId = (int) $pdo->lastInsertId();

    $newsicInsert->execute([
        'company_id' => $companyId,
        'server_name' => 'IPBX secundário',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    expect(
        (int) $pdo->query("SELECT COUNT(*) FROM newsic_instances WHERE company_id = " . $companyId . " AND status = 'ativo'")->fetchColumn() === 2,
        'Uma empresa pode ter mais de uma instância Newsic ativa.'
    );

    $newsicInsert->execute([
        'company_id' => $companyId,
        'server_name' => 'IPBX histórico',
        'status' => 'inativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $extensionInsert = $pdo->prepare(
        'INSERT INTO newsic_extensions (newsic_instance_id, extension_number, status, created_at, updated_at)
         VALUES (:instance_id, :extension_number, :status, :created_at, :updated_at)'
    );
    $extensionInsert->execute([
        'instance_id' => $newsicId,
        'extension_number' => '101',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expectPdoException(function () use ($extensionInsert, $newsicId, $now): void {
        $extensionInsert->execute([
            'instance_id' => $newsicId,
            'extension_number' => '101',
            'status' => 'inativo',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }, 'O número do ramal deve ser único por instância Newsic.');

    $encrypted = NewDoc\CredentialCipher::encrypt($secret);
    $storeCredential = $pdo->prepare(
        'UPDATE newsic_instances SET web_password_encrypted = :credential WHERE id = :id'
    );
    $storeCredential->execute(['credential' => $encrypted, 'id' => $newsicId]);

    $storedCredential = $pdo->prepare(
        'SELECT web_password_encrypted FROM newsic_instances WHERE id = :id'
    );
    $storedCredential->execute(['id' => $newsicId]);
    $storedValue = $storedCredential->fetchColumn();

    expect(is_string($storedValue) && $storedValue !== $secret, 'Credenciais Newsic não podem ser armazenadas em texto puro.');
    expect(NewDoc\CredentialCipher::decrypt($storedValue) === $secret, 'A credencial Newsic deve manter exatamente os caracteres originais.');

    NewDoc\Audit::record($pdo, 'alteracao', 'newsic_instances', 4, 'web_password', null, true);
    $audit = $pdo->query('SELECT old_value, new_value, sensitive_field FROM audit_logs LIMIT 1')->fetch();
    expect($audit['old_value'] === null && $audit['new_value'] === null, 'Auditoria sensível deve omitir valores.');
    expect((int) $audit['sensitive_field'] === 1, 'Auditoria deve marcar o campo como sensível.');

    $auditId = (int) $pdo->query('SELECT id FROM audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
    expectPdoException(
        static fn () => $pdo->exec('UPDATE audit_logs SET action = \'consulta\' WHERE id = ' . $auditId),
        'Registros de auditoria não podem ser alterados diretamente no SQLite.'
    );
    expectPdoException(
        static fn () => $pdo->exec('DELETE FROM audit_logs WHERE id = ' . $auditId),
        'Registros de auditoria não podem ser excluídos diretamente no SQLite.'
    );
}

function testSecurityHelpers(): void
{
    $password = 'Senha de teste segura 2026!';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    expect(is_string($hash) && password_verify($password, $hash), 'O hash de senha deve verificar a senha original.');
    expect($hash !== $password, 'Senha de usuário não pode ser armazenada em texto puro.');

    foreach ([
        'abc123',
        'Joao@2026',
        'New doc',
        'Ébc123',
        'A1b2C3d4E5f6',
        '_-+={}[]',
        ':;,.?/~',
    ] as $validPassword) {
        expect(NewDoc\PasswordPolicy::isValid($validPassword), 'A política deve aceitar senhas válidas de 6 a 12 caracteres.');
    }

    foreach (['', 'abc12', 'abc1234567890', ' abc123', 'abc123 ', 'abc`123', "abc\t12"] as $invalidPassword) {
        expect(!NewDoc\PasswordPolicy::isValid($invalidPassword), 'A política deve rejeitar senhas fora dos limites ou caracteres permitidos.');
    }

    $secret = '  credencial de teste: á@  ';
    $encrypted = NewDoc\CredentialCipher::encrypt($secret);
    expect(!str_contains($encrypted, $secret), 'O valor sensível não pode aparecer no texto criptografado.');
    expect(NewDoc\CredentialCipher::decrypt($encrypted) === $secret, 'A credencial deve ser recuperável com a chave correta.');

    NewDoc\Session::start();
    try {
        $token = NewDoc\Csrf::token();
        expect(NewDoc\Csrf::verify($token), 'O token CSRF gerado deve ser aceito.');
        expect(!NewDoc\Csrf::verify('token-invalido'), 'Um token CSRF inválido deve ser recusado.');
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) {
            NewDoc\Session::destroy();
        }
    }
}

function testNewbot(PDO $pdo, int $firstCompanyId, int $secondCompanyId, string $now, string $secret): void
{
    $newbotInsert = $pdo->prepare(
        'INSERT INTO newbot_instances (company_id, instance_name, status, created_at, updated_at)
         VALUES (:company_id, :instance_name, :status, :created_at, :updated_at)'
    );
    $newbotInsert->execute([
        'company_id' => $firstCompanyId,
        'instance_name' => 'Newbot principal',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $newbotId = (int) $pdo->lastInsertId();

    $newbotInsert->execute([
        'company_id' => $firstCompanyId,
        'instance_name' => 'Newbot secundário',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $newbotInsert->execute([
        'company_id' => $firstCompanyId,
        'instance_name' => 'Newbot histórico',
        'status' => 'inativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $newbotInsert->execute([
        'company_id' => $secondCompanyId,
        'instance_name' => 'Newbot de outra empresa',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(
        (int) $pdo->query('SELECT COUNT(*) FROM newbot_instances')->fetchColumn() === 4,
        'Registros históricos e instâncias de outras empresas devem ser permitidos no Newbot.'
    );

    expectPdoException(function () use ($newbotInsert, $secondCompanyId, $now): void {
        $newbotInsert->execute([
            'company_id' => $secondCompanyId,
            'instance_name' => 'Status inválido',
            'status' => 'qualquer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }, 'O status da instância Newbot deve ser validado pelo schema.');

    $integrationInsert = $pdo->prepare(
        'INSERT INTO newbot_integrations (newbot_instance_id, name, password_encrypted, status, created_at, updated_at)
         VALUES (:instance_id, :name, :password_encrypted, :status, :created_at, :updated_at)'
    );
    $integrationInsert->execute([
        'instance_id' => $newbotId,
        'name' => 'Integração de teste',
        'password_encrypted' => NewDoc\CredentialCipher::encrypt($secret),
        'status' => 'pendente',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $integrationId = (int) $pdo->lastInsertId();

    $integrationRead = $pdo->prepare('SELECT password_encrypted FROM newbot_integrations WHERE id = :id');
    $integrationRead->execute(['id' => $integrationId]);
    $integrationValue = $integrationRead->fetchColumn();

    expect(is_string($integrationValue) && $integrationValue !== $secret, 'Credenciais Newbot não podem ser armazenadas em texto puro.');
    expect(NewDoc\CredentialCipher::decrypt($integrationValue) === $secret, 'A credencial Newbot deve manter exatamente os caracteres originais.');

    expectPdoException(function () use ($integrationInsert, $newbotId, $now): void {
        $integrationInsert->execute([
            'instance_id' => $newbotId,
            'name' => '   ',
            'password_encrypted' => null,
            'status' => 'pendente',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }, 'O nome da integração Newbot é obrigatório.');

    NewDoc\Audit::record($pdo, 'alteracao', 'newbot_integrations', $integrationId, 'password', null, true);
    $newbotAuditRead = $pdo->prepare(
        'SELECT old_value, new_value, sensitive_field FROM audit_logs WHERE table_name = :table_name'
    );
    $newbotAuditRead->execute(['table_name' => 'newbot_integrations']);
    $newbotAudit = $newbotAuditRead->fetch();

    expect(
        is_array($newbotAudit) && $newbotAudit['old_value'] === null && $newbotAudit['new_value'] === null,
        'Auditoria sensível do Newbot deve omitir valores.'
    );
    expect((int) $newbotAudit['sensitive_field'] === 1, 'Auditoria do Newbot deve marcar o campo como sensível.');
}

$workspace = createTempWorkspace();
putenv('DB_PATH=' . $workspace['db']);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
NewDoc\Database::resetConnection();

try {
    $pdo = NewDoc\Database::connection();
    $now = date('Y-m-d H:i:s');
    $secret = '  credencial de teste: á@  ';

    [$firstCompanyId, $secondCompanyId] = testMigrationsAndCompanies($pdo, $now);
    testNewsicAndAudit($pdo, $firstCompanyId, $now, $secret);
    testSecurityHelpers();
    testNewbot($pdo, $firstCompanyId, $secondCompanyId, $now, $secret);

    $suites = [
        'company_spreadsheet.php',
        'newsic_extension_delete.php',
        'newbot_migration_004.php',
        'newbot_child_delete.php',
        'newbot_instance_fields.php',
        'newbot_create_children.php',
        'newbot_create_page.php',
        'backup.php',
        'backup_ui.php',
        'restore.php',
        'audit_search.php',
        'settings_page.php',
        'user_management.php',
        'action_permissions.php',
        'company_services.php',
        'company_import_planner.php',
        'company_import_integration.php',
        'multiple_active_instances_migration.php',
        'multiple_active_instances_controllers.php',
        'newsic_show_tabs.php',
        'newsic_routing_fields.php',
        'newsic_network_fields.php',
        'newsic_networks_grid.php',
        'newsic_grid_sections.php',
        'newsic_grid_delete.php',
        'newsic_record_delete_js.php',
        'newsic_record_grid_js.php',
        'document_files.php',
        'document_delete.php',
        'newvoz_lines.php',
        'helper_api.php',
        'devices.php',
        'helper_launch.php',
        'helper_popup.php',
        'production_readiness.php',
        'login_preservation.php',
    ];

    foreach ($suites as $suite) {
        fwrite(STDOUT, runSubSuite($suite) . "\n");
    }

    fwrite(STDOUT, "OK: migrations, Newsic, Newbot, Newvoz, homônimos, hash de senha, criptografia, auditoria sensível, CSRF, exclusão de ramais e suítes atuais.\n");
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        NewDoc\Session::destroy();
    }
    $pdo = null;
    cleanupWorkspace($workspace['dir'], $workspace['db']);
}