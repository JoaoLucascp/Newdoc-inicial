<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\UserController;
use NewDoc\Database;
use NewDoc\Session;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-user-test-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
}

$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();

try {
    $pdo = Database::connection();
    NewDoc\MigrationRunner::migrate($pdo);

    $now = date('Y-m-d H:i:s');
    $insert = $pdo->prepare(
        'INSERT INTO users
            (name, email, password_hash, role, active, created_at, updated_at)
         VALUES
            (:name, :email, :password_hash, :role, :active, :created_at, :updated_at)'
    );

    $insert->execute([
        'name' => 'Administrador Inicial',
        'email' => 'admin@newtel.com.br',
        'password_hash' => password_hash('Senha@2026', PASSWORD_DEFAULT),
        'role' => 'admin',
        'active' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $adminId = (int) $pdo->lastInsertId();

    $insert->execute([
        'name' => 'Técnico Teste',
        'email' => 'tecnico@newtel.com.br',
        'password_hash' => password_hash('Senha@2026', PASSWORD_DEFAULT),
        'role' => 'technician',
        'active' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    Session::start();
    $_SESSION['user'] = [
        'id' => $adminId,
        'name' => 'Administrador Inicial',
        'email' => 'admin@newtel.com.br',
        'role' => 'admin',
    ];

    $controller = new UserController($pdo);

    $_POST = [
        'name' => 'Consulta Teste',
        'email' => 'consulta@newtel.com.br',
        'role' => 'viewer',
        'password' => 'Senha@2026',
    ];
    $controller->store();

    $viewer = $pdo->query("SELECT id, role, active FROM users WHERE email = 'consulta@newtel.com.br'")->fetch();
    expect(is_array($viewer) && $viewer['role'] === 'viewer' && (int) $viewer['active'] === 1, 'O administrador deve criar um usuário de consulta.');

    $_POST = [
        'name' => 'Duplicado',
        'email' => 'consulta@newtel.com.br',
        'role' => 'viewer',
        'password' => 'Senha@2026',
    ];
    $controller->store();

    expect(
        (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'consulta@newtel.com.br'")->fetchColumn() === 1,
        'E-mail duplicado não deve criar outro usuário.'
    );

    $_POST = [
        'name' => 'Consulta Teste',
        'email' => 'consulta@newtel.com.br',
        'role' => 'technician',
        'active' => 0,
    ];
    $controller->update((int) $viewer['id']);

    $updated = $pdo->query("SELECT role, active FROM users WHERE email = 'consulta@newtel.com.br'")->fetch();
    expect(is_array($updated) && $updated['role'] === 'technician' && (int) $updated['active'] === 0, 'O administrador deve alterar perfil e situação.');

    $_POST = ['password' => 'Nova@2026'];
    $controller->resetPassword((int) $viewer['id']);

    $hash = (string) $pdo->query("SELECT password_hash FROM users WHERE email = 'consulta@newtel.com.br'")->fetchColumn();
    expect(password_verify('Nova@2026', $hash), 'A senha redefinida deve autenticar.');

    $audit = $pdo->query(
        "SELECT action, table_name, field_name, sensitive_field, old_value, new_value
         FROM audit_logs
         WHERE table_name = 'users' AND field_name = 'password'
         ORDER BY id DESC LIMIT 1"
    )->fetch();
    expect(
        is_array($audit)
            && $audit['action'] === 'alteracao'
            && (int) $audit['sensitive_field'] === 1
            && $audit['old_value'] === null
            && $audit['new_value'] === null,
        'A redefinição de senha deve ser auditada sem expor valores.'
    );

    $_POST = [
        'name' => 'Administrador Inicial',
        'email' => 'admin@newtel.com.br',
        'role' => 'viewer',
        'active' => 0,
    ];
    $controller->update($adminId);

    $admin = $pdo->query("SELECT role, active FROM users WHERE id = {$adminId}")->fetch();
    expect(is_array($admin) && $admin['role'] === 'admin' && (int) $admin['active'] === 1, 'O último administrador ativo não pode ser rebaixado ou desativado.');

    $_SESSION['user']['role'] = 'viewer';
    $_POST = [
        'name' => 'Tentativa Viewer',
        'email' => 'viewer@newtel.com.br',
        'role' => 'viewer',
        'password' => 'Senha@2026',
    ];
    $controller->store();

    expect(
        (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'viewer@newtel.com.br'")->fetchColumn() === 0,
        'Usuário sem perfil administrador não deve criar usuários.'
    );

    Session::destroy();
    $pdo = null;
    Database::resetConnection();

    fwrite(STDOUT, "OK: gestão de usuários, autorização admin, e-mail único, perfis, status, senha e auditoria sensível.\n");
} finally {
    unset($insert, $viewer, $updated, $hash, $audit, $admin, $controller, $pdo);
    if (session_status() === PHP_SESSION_ACTIVE) {
        Session::destroy();
    }
    Database::resetConnection();
    gc_collect_cycles();

    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}
