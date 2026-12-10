<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\DocumentFileController;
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

    $xlsxId = $addDocument('planilha.xlsx', 'PK' . random_bytes(120));
    $controller = new DocumentFileController($pdo, $storageDirectory);
    $grantCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM helper_grants')->fetchColumn();

    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
    $json = $controller->launchHelper($xlsxId);
    expect($json->status === 200 && str_contains((string) $json->headers['Content-Type'], 'application/json'), 'Requisição do pop-up recebe JSON.');
    $data = json_decode($json->body, true);
    expect(is_array($data) && $data['target'] === 'newdoc://open/' . $xlsxId && $data['filename'] === 'planilha.xlsx', 'O JSON traz só o alvo newdoc://open/ID e o nome do arquivo.');
    expect(count($data) === 2 && !str_contains($json->body, 'token'), 'O JSON não carrega token nem outros dados.');
    expect($grantCount() === 1, 'A requisição do pop-up cria a autorização de 60 segundos.');

    unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    $html = $controller->launchHelper($xlsxId);
    expect($html->status === 200 && str_contains($html->body, 'newdoc://open/' . $xlsxId) && str_contains($html->body, 'Abrindo no aplicativo'), 'Sem JavaScript, o fluxo em página inteira continua funcionando.');

    $_SESSION = ['user' => ['id' => 2, 'name' => 'Leitor', 'role' => 'viewer', 'can_reveal_secrets' => false,
        'permissions' => array_replace_recursive(Permissions::emptyMatrix(), ['documents' => ['view' => true]])]];
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
    $before = $grantCount();
    expect($controller->launchHelper($xlsxId)->status === 403 && $grantCount() === $before, 'Sem permissão, o pop-up recebe 403 e nenhuma autorização é criada.');

    $root = dirname(__DIR__);
    $script = (string) file_get_contents($root . '/public/assets/helper-launch.js');
    $style = (string) file_get_contents($root . '/public/assets/helper-launch.css');
    $view = (string) file_get_contents($root . '/resources/views/documents/index.php');
    expect($script !== '' && str_contains($script, 'showModal') && str_contains($script, 'X-Requested-With') && str_contains($script, 'data-helper-launch'), 'O JavaScript do pop-up existe e usa dialog, fetch marcado e o atributo do formulário.');
    expect(str_contains($script, 'event.target === dialog') && str_contains($script, 'data-helper-close'), 'O pop-up fecha ao clicar fora e pelo botão Fechar.');
    expect(!str_contains($script, 'innerHTML') && !str_contains($script, 'eval('), 'O JavaScript não usa innerHTML nem eval (nome do arquivo entra só como texto).');
    expect(str_contains($script, 'newdoc:\\/\\/open\\/[0-9]+'), 'O JavaScript só aceita alvos newdoc://open/ID.');
    expect(str_contains($style, '.helper-dialog::backdrop'), 'O CSS do pop-up existe.');
    foreach (['data-helper-launch', '<dialog class="helper-dialog"', 'data-helper-close', '/assets/helper-launch.js', '/assets/helper-launch.css'] as $needle) {
        expect(str_contains($view, $needle), 'A lista de documentos deve conter: ' . $needle);
    }
    expect(preg_match('/<script(?![^>]*\bsrc=)/', $view) === 0 && !str_contains($view, 'onclick='), 'Sem script inline nem onclick (compatível com a CSP).');

    $controller = null;
    $pdo = null;
    unset($addDocument, $grantCount, $json, $html, $data);
    fwrite(STDOUT, "OK: pop-up do helper (JSON só com o alvo, fallback sem JavaScript, permissões, fechar por botão e por clique fora, sem script inline).\n");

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
