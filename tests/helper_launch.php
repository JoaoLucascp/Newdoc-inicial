<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\DocumentFileController;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;
use NewDoc\RouteGuard;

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

    $xlsxId = $addDocument('planilha.xlsx', 'PK' . random_bytes(120));
    $pdfId = $addDocument('laudo.pdf', "%PDF-1.4\n" . random_bytes(40));
    $controller = new DocumentFileController($pdo, $storageDirectory);
    $grantCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM helper_grants')->fetchColumn();

    expect(RouteGuard::requirement('POST', '/documentos/7/aplicativo') === ['documents', ['view']], 'A rota do helper exige documents:view.');

    $pdo->prepare('INSERT INTO helper_grants (user_id, document_id, created_at, expires_at) VALUES (1, :d, :c, :e)')
        ->execute(['d' => $xlsxId, 'c' => date('Y-m-d H:i:s', time() - 172800), 'e' => date('Y-m-d H:i:s', time() - 172740)]);
    expect($grantCount() === 1, 'Preparação: uma autorização antiga.');

    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];
    $response = $controller->launchHelper($xlsxId);
    expect($response->status === 200, 'O clique do usuário logado abre a página de acionamento.');
    expect(str_contains($response->body, 'newdoc://open/' . $xlsxId), 'A página aciona o link newdoc:// apenas com o ID do documento.');
    expect(!preg_match('/newdoc:\/\/open\/\d+[?&#a-zA-Z]/', $response->body), 'O link não carrega token nem parâmetros.');
    expect($grantCount() === 1, 'A autorização antiga é limpa e uma nova é criada.');
    $row = $pdo->query('SELECT * FROM helper_grants')->fetch();
    expect((int) $row['user_id'] === 1 && (int) $row['document_id'] === $xlsxId && $row['used_at'] === null, 'A autorização é do usuário logado, deste documento e ainda não usada.');
    $ttl = strtotime((string) $row['expires_at']) - strtotime((string) $row['created_at']);
    expect($ttl >= 55 && $ttl <= 65, 'A autorização dura cerca de 60 segundos.');

    expect($controller->launchHelper($pdfId)->status === 400 && $grantCount() === 1, 'PDF não aciona o helper nem cria autorização.');
    expect($controller->launchHelper(999999)->status === 404, 'Documento inexistente retorna 404.');

    $_SESSION = ['user' => ['id' => 2, 'name' => 'Leitor', 'role' => 'viewer', 'can_reveal_secrets' => false,
        'permissions' => array_replace_recursive(Permissions::emptyMatrix(), ['documents' => ['view' => true]])]];
    expect($controller->launchHelper($xlsxId)->status === 403 && $grantCount() === 1, 'Sem revelar credenciais não há autorização.');

    $controller = null;
    $pdo = null;
    unset($addDocument, $grant, $grantCount, $response, $row);
    fwrite(STDOUT, "OK: acionamento do helper pelo navegador (sessão obrigatória, autorização de 60s, só Excel/Word, sem token na URL e permissões).\n");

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
