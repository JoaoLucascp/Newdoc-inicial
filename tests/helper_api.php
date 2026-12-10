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

    $xlsxContent = 'PK' . random_bytes(200);
    $docxContent = 'PK' . random_bytes(180);
    $pdfContent = "%PDF-1.4\n" . random_bytes(60);
    $xlsxId = $addDocument('planilha.xlsx', $xlsxContent);
    $docxId = $addDocument('contrato.docx', $docxContent);
    $pdfId = $addDocument('laudo.pdf', $pdfContent);

    $controller = new HelperApiController($pdo, $storageDirectory);
    $deviceCount = static fn (string $name): int => (int) $pdo->query("SELECT COUNT(*) FROM device_tokens WHERE name = '" . $name . "'")->fetchColumn();

    $login = $controller->login(['email' => 'admin@example.invalid', 'password' => 'Senha123', 'device' => 'PC-TESTE']);
    expect($login->status === 200, 'O login do helper deve funcionar.');
    $oldToken = (string) (json_decode($login->body, true)['token'] ?? '');
    expect(strlen($oldToken) === 64, 'O login deve devolver token de 64 caracteres.');
    expect((string) $pdo->query('SELECT token_hash FROM device_tokens ORDER BY id DESC LIMIT 1')->fetchColumn() === hash('sha256', $oldToken), 'O token deve ser gravado apenas como hash.');

    $second = $controller->login(['email' => 'admin@example.invalid', 'password' => 'Senha123', 'device' => 'PC-TESTE']);
    $token = (string) (json_decode($second->body, true)['token'] ?? '');
    expect($deviceCount('PC-TESTE') === 1, 'Logar de novo na mesma máquina não cria novo registro.');
    $grant(1, $xlsxId);
    expect($controller->openDocument($xlsxId, $oldToken)->status === 401, 'O token anterior da mesma máquina deixa de valer.');

    $open = $controller->openDocument($xlsxId, $token);
    expect($open->status === 200 && $open->body === $xlsxContent, 'Com autorização web, o helper entrega o .xlsx original.');
    expect(str_contains((string) $open->headers['Content-Type'], 'spreadsheetml'), 'O .xlsx sai com o Content-Type correto.');
    expect($controller->openDocument($xlsxId, $token)->status === 403, 'A autorização é de uso único: o segundo uso é negado.');

    $grant(1, $docxId);
    expect($controller->openDocument($docxId, $token)->status === 200, 'O helper abre .docx com autorização.');
    $grant(1, $pdfId);
    expect($controller->openDocument($pdfId, $token)->status === 415, 'O helper recusa PDF: formato fora do escopo.');
    $grant(1, $xlsxId, -5);
    expect($controller->openDocument($xlsxId, $token)->status === 403, 'Autorização expirada é negada.');
    $grant(2, $xlsxId);
    expect($controller->openDocument($xlsxId, $token)->status === 403, 'Autorização de outro usuário não vale.');
    expect($controller->openDocument($xlsxId, null)->status === 401, 'Sem token retorna 401.');
    expect($controller->openDocument($xlsxId, str_repeat('a', 64))->status === 401, 'Token inexistente retorna 401.');
    expect($controller->login(['email' => 'admin@example.invalid', 'password' => 'Errada123', 'device' => 'X'])->status === 401, 'Senha errada retorna 401.');

    $viewerToken = (string) (json_decode($controller->login(['email' => 'leitor@example.invalid', 'password' => 'Senha123', 'device' => 'PC-LEITOR'])->body, true)['token'] ?? '');
    $pdo->exec('DELETE FROM helper_grants');
    $grant(2, $xlsxId);
    expect($controller->openDocument($xlsxId, $viewerToken)->status === 403, 'Sem revelar credenciais o helper nega Excel.');
    $pdo->exec('UPDATE users SET can_reveal_secrets = 1 WHERE id = 2');
    expect($controller->openDocument($xlsxId, $viewerToken)->status === 200, 'Com revelar credenciais e autorização web o leitor abre Excel.');

    expect($controller->logout($token)->status === 200, 'O logout remove a máquina.');
    expect($deviceCount('PC-TESTE') === 0, 'O registro da máquina é removido no logout.');
    expect($controller->openDocument($xlsxId, $token)->status === 401, 'Token removido não funciona mais.');

    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'helper_open'")->fetchColumn() >= 3, 'As aberturas pelo helper são auditadas.');
    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE field_name = 'helper:sem_autorizacao_web'")->fetchColumn() >= 1, 'A falta de autorização web é auditada.');
    foreach ($pdo->query("SELECT old_value, new_value FROM audit_logs WHERE table_name = 'documents'")->fetchAll() as $row) {
        expect($row['old_value'] === null && $row['new_value'] === null, 'A auditoria não pode guardar valores de arquivo.');
    }

    $controller = null;
    $pdo = null;
    unset($addDocument, $grant, $open, $login, $second, $deviceCount);
    fwrite(STDOUT, "OK: API do helper (pareamento sem duplicar máquina, token em hash, autorização web de uso único, Excel/Word, permissões, logout e auditoria).\n");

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
