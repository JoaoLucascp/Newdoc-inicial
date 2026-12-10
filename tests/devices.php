<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\DeviceController;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;
use NewDoc\Controllers\HelperApiController;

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
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,active,created_at,updated_at) VALUES (2,'Leitor','leitor@example.invalid','$passwordHash','viewer',1,'$now','$now')");
    $matrix = Permissions::emptyMatrix();
    $matrix['documents']['view'] = true;
    Permissions::save($pdo, 2, $matrix);
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa Alfa','$now','$now')");

    $addDocument = static function (string $name, string $content) use ($pdo, $storageDirectory, $now): int {
        $stored = bin2hex(random_bytes(8)) . '.enc';
        file_put_contents($storageDirectory . DIRECTORY_SEPARATOR . $stored, CredentialCipher::encrypt($content));
        $statement = $pdo->prepare(
            'INSERT INTO documents (company_id, original_filename, stored_filename, file_path, file_hash_sha256, file_size_bytes,
                 document_type, source_status, is_current, uploaded_by, created_at, updated_at)
             VALUES (1, :name, :stored, :path, :hash, :size, :type, :status, 0, 1, :created, :updated)'
        );
        $statement->execute([
            'name' => $name, 'stored' => $stored, 'path' => 'documents/' . $stored, 'hash' => hash('sha256', $content),
            'size' => strlen($content), 'type' => 'outro', 'status' => 'pendente', 'created' => $now, 'updated' => $now,
        ]);

        return (int) $pdo->lastInsertId();
    };
    $grant = static function (int $userId, int $documentId, int $ttl = 60) use ($pdo): void {
        $pdo->prepare('INSERT INTO helper_grants (user_id, document_id, created_at, expires_at) VALUES (:u, :d, :c, :e)')
            ->execute(['u' => $userId, 'd' => $documentId, 'c' => date('Y-m-d H:i:s'), 'e' => date('Y-m-d H:i:s', time() + $ttl)]);
    };

    $rawToken = bin2hex(random_bytes(32));
    $deviceInsert = $pdo->prepare('INSERT INTO device_tokens (user_id, name, token_hash, created_at) VALUES (1, :name, :hash, :now)');
    $deviceInsert->execute(['name' => 'PC-RECEPCAO', 'hash' => hash('sha256', $rawToken), 'now' => $now]);
    $deviceId = (int) $pdo->lastInsertId();
    $deviceInsert->execute(['name' => 'PC-SUPORTE', 'hash' => hash('sha256', bin2hex(random_bytes(32))), 'now' => $now]);
    $duplicateRejected = false;
    try {
        $deviceInsert->execute(['name' => 'PC-SUPORTE', 'hash' => hash('sha256', bin2hex(random_bytes(32))), 'now' => $now]);
    } catch (PDOException) {
        $duplicateRejected = true;
    }
    expect($duplicateRejected, 'O mesmo usuário não pode ter duas linhas para a mesma máquina.');

    $xlsxId = $addDocument('planilha.xlsx', 'PK' . random_bytes(120));
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];
    $devices = new DeviceController($pdo);
    $page = $devices->index();
    expect($page->status === 200 && str_contains($page->body, 'PC-RECEPCAO') && str_contains($page->body, 'PC-SUPORTE'), 'A página lista as máquinas pareadas.');
    expect(str_contains($page->body, 'Revogar'), 'Cada máquina tem o botão Revogar.');

    $helper = new HelperApiController($pdo, $storageDirectory);
    $grant(1, $xlsxId);
    expect($helper->openDocument($xlsxId, $rawToken)->status === 200, 'Antes de revogar, o helper abre o Excel.');

    expect($devices->revoke($deviceId)->status === 303, 'Revogar redireciona de volta para a lista.');
    expect((int) $pdo->query('SELECT COUNT(*) FROM device_tokens')->fetchColumn() === 1, 'Revogar remove a máquina da lista.');
    expect(!str_contains($devices->index()->body, 'PC-RECEPCAO') && str_contains($devices->index()->body, 'PC-SUPORTE'), 'Somente a máquina revogada some da página.');
    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens' AND field_name = 'revoked' AND record_id = " . $deviceId)->fetchColumn() === 1, 'Revogar é auditado.');
    $grant(1, $xlsxId);
    expect($helper->openDocument($xlsxId, $rawToken)->status === 401, 'Token revogado não abre mais, mesmo com autorização web.');

    $before = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens'")->fetchColumn();
    expect($devices->revoke($deviceId)->status === 303 && $devices->revoke(999999)->status === 303, 'Revogar de novo ou um ID inexistente é inofensivo.');
    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'device_tokens'")->fetchColumn() === $before, 'Sem duplicar a auditoria.');

    $devices = null;
    $helper = null;
    $pdo = null;
    unset($addDocument, $grant, $page, $deviceInsert);
    fwrite(STDOUT, "OK: dispositivos autorizados (uma linha por máquina, revogação remove da lista com auditoria e helper negando token removido).\n");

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
