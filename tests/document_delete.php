<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\DocumentFileTypes;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;
use NewDoc\RouteGuard;
use NewDoc\Controllers\DocumentController;

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-document-delete-' . bin2hex(random_bytes(6));
if (!mkdir($workspace, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de teste.');
}
$databasePath = $workspace . DIRECTORY_SEPARATOR . 'test.sqlite';
$storageDirectory = $workspace . DIRECTORY_SEPARATOR . 'documents';
if (!mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
    throw new RuntimeException('Não foi possível preparar o armazenamento de teste.');
}
$createdFiles = [];
$sessionBefore = $_SESSION ?? [];
$serverBefore = $_SERVER ?? [];
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();

try {
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $now = date('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Usuário documentos','documentos@example.invalid','hash-ficticio','technician','$now','$now')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa atual','$now','$now'),(2,'Outra empresa','$now','$now')");

    $insert = $pdo->prepare(
        'INSERT INTO documents
            (company_id, original_filename, stored_filename, file_path, file_hash_sha256,
             file_size_bytes, document_type, source_status, is_current, uploaded_by, notes, created_at, updated_at)
         VALUES
            (:company_id, :original_filename, :stored_filename, :file_path, :file_hash_sha256,
             :file_size_bytes, :document_type, :source_status, 0, 1, NULL, :created_at, :updated_at)'
    );
    $createDocument = static function (int $companyId, string $name) use ($insert, $storageDirectory, $now, &$createdFiles): array {
        $stored = bin2hex(random_bytes(24)) . '.enc';
        $plain = 'CONTEUDO-CRIPTOGRAFADO-' . $name;
        $encrypted = CredentialCipher::encrypt($plain);
        $path = $storageDirectory . DIRECTORY_SEPARATOR . $stored;
        if (file_put_contents($path, $encrypted, LOCK_EX) !== strlen($encrypted)) {
            throw new RuntimeException('Não foi possível criar o arquivo de teste.');
        }
        $createdFiles[] = $path;
        $insert->execute([
            'company_id' => $companyId, 'original_filename' => $name, 'stored_filename' => $stored,
            'file_path' => 'documents/' . $stored, 'file_hash_sha256' => hash('sha256', $plain),
            'file_size_bytes' => strlen($plain), 'document_type' => 'outro', 'source_status' => 'pendente',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return ['id' => (int) Database::connection()->lastInsertId(), 'path' => $path];
    };

    $current = $createDocument(1, 'empresa-atual.pdf');
    $other = $createDocument(2, 'outra-empresa.pdf');
    $controller = new DocumentController($pdo, $storageDirectory);
    $matrix = Permissions::emptyMatrix();
    $matrix['documents']['view'] = true;
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Usuário documentos', 'role' => 'technician', 'permissions' => $matrix]];

    $_GET = ['company_id' => '1'];
    $viewOnlyPage = $controller->index();
    $documentView = file_get_contents(dirname(__DIR__) . '/resources/views/documents/index.php');
    $documentStyles = file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
    if (str_contains($viewOnlyPage->body, 'ACERVO DE ORIGINAIS · EMPRESA')
        || str_contains($viewOnlyPage->body, 'O status “Validado” não importa o conteúdo.')
        || !is_string($documentView) || !is_string($documentStyles)
        || !str_contains($documentView, 'document-file-actions')
        || !str_contains($documentStyles, '.document-file-actions { display: flex; flex-wrap: nowrap;')
    ) {
        throw new RuntimeException('A tela de documentos ainda exibe textos auxiliares removidos ou não mantém as ações de arquivo lado a lado.');
    }
    if ($viewOnlyPage->status !== 200 || !str_contains($viewOnlyPage->body, 'empresa-atual.pdf')
        || str_contains($viewOnlyPage->body, 'outra-empresa.pdf')
        || str_contains($viewOnlyPage->body, '<th>Empresa</th>')
        || str_contains($viewOnlyPage->body, '<th>Tipo</th>')
        || str_contains($viewOnlyPage->body, 'doc-company')
        || str_contains($viewOnlyPage->body, 'data-document-delete-toggle')
        || str_contains($viewOnlyPage->body, 'document_ids[]')
    ) {
        throw new RuntimeException('A listagem não respeita o escopo da empresa ou as permissões de exclusão.');
    }
    $_GET = [];
    if ($controller->index()->status !== 303) {
        throw new RuntimeException('A listagem sem empresa deve voltar para a seleção de empresas.');
    }
    if (DocumentFileTypes::openHint('xlsx') !== '') {
        throw new RuntimeException('O aviso antigo de planilhas ainda está configurado.');
    }

    if (RouteGuard::requirement('POST', '/documentos/excluir') !== ['documents', ['delete']]
        || RouteGuard::allows('POST', '/documentos/excluir')
    ) {
        throw new RuntimeException('A rota de exclusão não exige a permissão granular documents:delete.');
    }
    $_POST = ['company_id' => '1', 'document_ids' => [(string) $current['id']]];
    if ($controller->deleteSelected()->status !== 403 || !is_file($current['path'])) {
        throw new RuntimeException('Usuário sem documents:delete conseguiu excluir um documento.');
    }

    $matrix['documents']['delete'] = true;
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Usuário documentos', 'role' => 'technician', 'permissions' => $matrix]];
    $_GET = ['company_id' => '1'];
    $canDeletePage = $controller->index();
    if (!str_contains($canDeletePage->body, 'data-document-delete-toggle')
        || !str_contains($canDeletePage->body, 'document_ids[]')
        || str_contains($canDeletePage->body, '<th>Excluir</th>')
    ) {
        throw new RuntimeException('A interface de seleção não está disponível sem criar uma coluna extra.');
    }

    $_POST = ['company_id' => '1', 'document_ids' => [(string) $other['id']]];
    if ($controller->deleteSelected()->status !== 404 || !is_file($other['path'])) {
        throw new RuntimeException('A exclusão aceitou um documento pertencente a outra empresa.');
    }

    $_POST = ['company_id' => '1', 'document_ids' => [(string) $current['id']]];
    $deleted = $controller->deleteSelected();
    if ($deleted->status !== 303 || is_file($current['path'])
        || (int) $pdo->query('SELECT COUNT(*) FROM documents WHERE id = ' . $current['id'])->fetchColumn() !== 0
    ) {
        throw new RuntimeException('A exclusão não removeu o registro e o arquivo criptografado.');
    }
    $audit = $pdo->prepare(
        "SELECT action, table_name, record_id, field_name, company_id, old_value, new_value
         FROM audit_logs WHERE action = 'exclusao' AND table_name = 'documents' AND record_id = :id"
    );
    $audit->execute(['id' => $current['id']]);
    $auditRow = $audit->fetch();
    if (!$auditRow || $auditRow['field_name'] !== 'record' || (int) $auditRow['company_id'] !== 1
        || $auditRow['old_value'] !== null || $auditRow['new_value'] !== null
    ) {
        throw new RuntimeException('A exclusão não foi auditada sem expor valores.');
    }
    $auditDump = json_encode($auditRow, JSON_UNESCAPED_UNICODE) ?: '';
    if (str_contains($auditDump, 'CONTEUDO-CRIPTOGRAFADO')) {
        throw new RuntimeException('A auditoria expôs conteúdo do arquivo.');
    }

    fwrite(STDOUT, "OK: escopo por empresa, colunas e filtros removidos, permissão granular de exclusão, arquivo criptografado e auditoria sem conteúdo sensível.\n");
} finally {
    foreach ($createdFiles as $path) {
        if (is_file($path)) unlink($path);
    }

    // Libera statements, closure e controller antes de remover o banco SQLite.
    if (isset($audit) && $audit instanceof \PDOStatement) {
        $audit->closeCursor();
    }
    if (isset($insert) && $insert instanceof \PDOStatement) {
        $insert->closeCursor();
    }
    unset($auditRow, $audit, $createDocument, $insert, $controller, $pdo);
    Database::resetConnection();
    gc_collect_cycles();

    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Não foi possível remover o arquivo temporário do SQLite: ' . basename($path));
        }
    }
    if (is_dir($storageDirectory) && !rmdir($storageDirectory)) {
        throw new RuntimeException('Não foi possível remover o diretório temporário de documentos do teste.');
    }
    if (is_dir($workspace) && !rmdir($workspace)) {
        throw new RuntimeException('Não foi possível remover o diretório temporário do teste.');
    }
    $_SESSION = $sessionBefore;
    $_SERVER = $serverBefore;
}
