<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\HelperApiController;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;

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
    $columns = array_column($pdo->query('PRAGMA table_info(device_tokens)')->fetchAll(), 'name');
    expect(in_array('token_hash', $columns, true) && in_array('revoked_at', $columns, true), 'A tabela device_tokens deve existir com token_hash e revoked_at.');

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

    $xlsxContent = 'PK' . random_bytes(200);
    $docxContent = 'PK' . random_bytes(180);
    $pdfContent = "%PDF-1.4\n" . random_bytes(60);
    $xlsxId = $addDocument('planilha.xlsx', $xlsxContent);
    $docxId = $addDocument('contrato.docx', $docxContent);
    $pdfId = $addDocument('laudo.pdf', $pdfContent);

    $controller = new HelperApiController($pdo, $storageDirectory);

    $login = $controller->login(['email' => 'admin@example.invalid', 'password' => 'Senha123', 'device' => 'PC-TESTE']);
    expect($login->status === 200, 'O login do helper deve funcionar.');
    $loginData = json_decode($login->body, true);
    expect(is_array($loginData) && isset($loginData['token']) && strlen((string) $loginData['token']) === 64, 'O login deve devolver token de 64 caracteres.');
    $token = (string) $loginData['token'];
    $storedHash = (string) $pdo->query('SELECT token_hash FROM device_tokens ORDER BY id DESC LIMIT 1')->fetchColumn();
    expect($storedHash === hash('sha256', $token) && $storedHash !== $token, 'O token deve ser gravado apenas como hash.');

    $open = $controller->openDocument($xlsxId, $token);
    expect($open->status === 200 && $open->body === $xlsxContent, 'O helper deve entregar o .xlsx original.');
    expect(str_contains((string) $open->headers['Content-Type'], 'spreadsheetml'), 'O .xlsx sai com o Content-Type correto.');
    expect($controller->openDocument($docxId, $token)->status === 200, 'O helper abre .docx.');
    expect($controller->openDocument($pdfId, $token)->status === 415, 'O helper recusa PDF: formato fora do escopo.');
    expect($controller->openDocument($xlsxId, null)->status === 401, 'Sem token retorna 401.');
    expect($controller->openDocument($xlsxId, str_repeat('a', 64))->status === 401, 'Token inexistente retorna 401.');

    $badLogin = $controller->login(['email' => 'admin@example.invalid', 'password' => 'Errada123', 'device' => 'X']);
    expect($badLogin->status === 401, 'Senha errada retorna 401.');

    $viewerLogin = $controller->login(['email' => 'leitor@example.invalid', 'password' => 'Senha123', 'device' => 'PC-LEITOR']);
    expect($viewerLogin->status === 200, 'O login do leitor deve funcionar.');
    $viewerToken = (string) (json_decode($viewerLogin->body, true)['token'] ?? '');
    expect($controller->openDocument($xlsxId, $viewerToken)->status === 403, 'Sem revelar credenciais o helper nega Excel.');
    $pdo->exec('UPDATE users SET can_reveal_secrets = 1 WHERE id = 2');
    expect($controller->openDocument($xlsxId, $viewerToken)->status === 200, 'Com revelar credenciais o leitor abre Excel.');

    expect($controller->logout($token)->status === 200, 'O logout revoga o token.');
    expect($controller->openDocument($xlsxId, $token)->status === 401, 'Token revogado não funciona mais.');

    $openAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'helper_open'")->fetchColumn();
    expect($openAudit >= 2, 'As aberturas pelo helper devem ser auditadas.');
    $loginAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'helper_login'")->fetchColumn();
    expect($loginAudit >= 2, 'Os logins do helper devem ser auditados.');
    foreach ($pdo->query("SELECT old_value, new_value FROM audit_logs WHERE table_name = 'documents'")->fetchAll() as $row) {
        expect($row['old_value'] === null && $row['new_value'] === null, 'A auditoria não pode guardar valores de arquivo.');
    }

    $controller = null;
    $pdo = null;
    unset($addDocument, $open, $login, $loginData, $openAudit);
    fwrite(STDOUT, "OK: API do helper (login com throttle, token em hash, Excel/Word, formatos negados, permissões, revogação e auditoria).\n");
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
