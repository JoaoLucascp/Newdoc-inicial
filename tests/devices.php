<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\DeviceController;
use NewDoc\Controllers\HelperApiController;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-test-' . bin2hex(random_bytes(6));
$storageDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'documents';
if (!mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
}
$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();
$sessionBefore = $_SESSION ?? [];
$serverBefore = $_SERVER;

try {
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $now = date('Y-m-d H:i:s');
    $passwordHash = password_hash('Senha123', PASSWORD_DEFAULT);
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,active,created_at,updated_at) VALUES (1,'Admin','admin@example.invalid','$passwordHash','admin',1,'$now','$now')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa Alfa','$now','$now')");

    $rawToken = bin2hex(random_bytes(32));
    $deviceInsert = $pdo->prepare(
        'INSERT INTO device_tokens (user_id, name, token_hash, created_at) VALUES (1, :name, :hash, :now)'
    );
    $deviceInsert->execute(['name' => 'PC-RECEPCAO', 'hash' => hash('sha256', $rawToken), 'now' => $now]);
    $deviceId = (int) $pdo->lastInsertId();
    $deviceInsert->execute(['name' => 'PC-SUPORTE', 'hash' => hash('sha256', bin2hex(random_bytes(32))), 'now' => $now]);

    $content = 'PK' . random_bytes(120);
    $stored = bin2hex(random_bytes(8)) . '.enc';
    file_put_contents($storageDirectory . DIRECTORY_SEPARATOR . $stored, CredentialCipher::encrypt($content));
    $documentInsert = $pdo->prepare(
        'INSERT INTO documents (company_id, original_filename, stored_filename, file_path, file_hash_sha256, file_size_bytes,
             document_type, source_status, is_current, uploaded_by, created_at, updated_at)
         VALUES (1, :name, :stored, :path, :hash, :size, :type, :status, 0, 1, :created, :updated)'
    );
    $documentInsert->execute([
        'name' => 'planilha.xlsx', 'stored' => $stored, 'path' => 'documents/' . $stored, 'hash' => hash('sha256', $content),
        'size' => strlen($content), 'type' => 'outro', 'status' => 'pendente', 'created' => $now, 'updated' => $now,
    ]);
    $documentId = (int) $pdo->lastInsertId();

    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];
    $devices = new DeviceController($pdo);
    $page = $devices->index();
    expect($page->status === 200, 'A página de dispositivos deve abrir.');
    expect(str_contains($page->body, 'PC-RECEPCAO') && str_contains($page->body, 'PC-SUPORTE'), 'A página lista as máquinas autorizadas.');
    expect(str_contains($page->body, 'Revogar'), 'Dispositivo ativo deve ter botão Revogar.');

    $helper = new HelperApiController($pdo, $storageDirectory);
    expect($helper->openDocument($documentId, $rawToken)->status === 200, 'Antes de revogar, o helper abre o Excel.');

    $response = $devices->revoke($deviceId);
    expect($response->status === 303, 'Revogar redireciona de volta para a lista.');
    $revokedAt = $pdo->query('SELECT revoked_at FROM device_tokens WHERE id = ' . $deviceId)->fetchColumn();
    expect($revokedAt !== null && $revokedAt !== false, 'Revogar grava revoked_at.');
    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens' AND field_name = 'revoked' AND record_id = " . $deviceId)->fetchColumn() === 1, 'Revogar é auditado.');

    expect($helper->openDocument($documentId, $rawToken)->status === 401, 'Token revogado não abre mais o arquivo.');

    $before = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens'")->fetchColumn();
    $devices->revoke($deviceId);
    $after = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens'")->fetchColumn();
    expect($after === $before, 'Revogar de novo não altera nada nem duplica a auditoria.');

    expect($devices->revoke(999999)->status === 404, 'Dispositivo inexistente retorna 404.');

    $devices = null;
    $helper = null;
    $pdo = null;
    fwrite(STDOUT, "OK: dispositivos autorizados (lista, revogação com auditoria, idempotência e helper negando token revogado).\n");
} finally {
    $_SESSION = $sessionBefore;
    $_SERVER = $serverBefore;
    Database::resetConnection();
    gc_collect_cycles();
    $pdo = null;
    foreach (glob($storageDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    if (is_dir($storageDirectory)) {
        @rmdir($storageDirectory);
    }
    if (is_dir($temporaryDirectory)) {
        @rmdir($temporaryDirectory);
    }
}
