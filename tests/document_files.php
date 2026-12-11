<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\DocumentFileController;
use NewDoc\CredentialCipher;
use NewDoc\Database;
use NewDoc\DocumentFileTypes;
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
if (!mkdir($storageDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
}
$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();
$sessionBefore = $_SESSION ?? [];
$serverBefore = $_SERVER;

try {
    foreach (['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'txt', 'log'] as $extension) {
        expect(DocumentFileTypes::isAllowed($extension) && DocumentFileTypes::opensInBrowser($extension), 'Deve abrir no navegador: ' . $extension);
    }
    foreach (['xlsx', 'xls', 'ods', 'csv', 'docx', 'doc', 'odt', 'pptx', 'json', 'xml', 'zip'] as $extension) {
        expect(DocumentFileTypes::isAllowed($extension) && !DocumentFileTypes::opensInBrowser($extension), 'Deve ser somente download: ' . $extension);
    }
    foreach (['svg', 'html', 'htm', 'js', 'php', 'exe', 'bat', 'xlsm', 'docm', 'hta', 'ps1', 'swf', ''] as $extension) {
        expect(!DocumentFileTypes::isAllowed($extension), 'Formato perigoso não pode ser aceito: ' . $extension);
    }
    expect(DocumentFileTypes::extensionOf('Relatório.FINAL.PDF') === 'pdf' && DocumentFileTypes::extensionOf('C:\\x\\a.XLSX') === 'xlsx', 'A extensão vem do último trecho, em minúsculas.');
    expect(DocumentFileTypes::matchesMime('pdf', 'application/pdf') && !DocumentFileTypes::matchesMime('pdf', 'text/html') && !DocumentFileTypes::matchesMime('pdf', false), 'O MIME detectado deve corresponder à extensão.');
    expect(DocumentFileTypes::matchesMime('xlsx', 'application/zip') && DocumentFileTypes::matchesMime('xls', 'application/CDFV2'), 'Office moderno e legado aceitam os MIMEs detectados pelo finfo.');
    foreach (['pdf', 'png', 'mp3'] as $extension) {
        expect(!DocumentFileTypes::requiresSecretsPermission($extension), 'Mídia não exige permissão de credenciais: ' . $extension);
    }
    foreach (['xlsx', 'docx', 'txt', 'zip', 'csv'] as $extension) {
        expect(DocumentFileTypes::requiresSecretsPermission($extension), 'Formato técnico exige permissão de credenciais: ' . $extension);
    }
    expect(DocumentFileTypes::openHint('xlsx') === '' && str_contains(DocumentFileTypes::openHint('docx'), 'Word'), 'Planilhas não devem exibir a dica removida; documentos Word devem citar o aplicativo instalado.');
    $disposition = DocumentFileTypes::disposition('attachment', "rel\"a\r\ntório\\x/y.pdf");
    expect(!str_contains($disposition, "\r") && !str_contains($disposition, "\n") && substr_count($disposition, '"') === 2, 'O nome do arquivo não pode injetar cabeçalhos nem aspas.');
    expect(str_starts_with($disposition, 'attachment; filename="') && str_contains($disposition, "filename*=UTF-8''"), 'Content-Disposition com nome ASCII e UTF-8.');

    expect(RouteGuard::requirement('GET', '/documentos/7/abrir') === ['documents', ['view']], 'Abrir exige documents:view.');
    expect(RouteGuard::requirement('GET', '/documentos/7/baixar') === ['documents', ['view']], 'Baixar exige documents:view.');
    expect(RouteGuard::requirement('POST', '/documentos/7/baixar') === null, 'Somente GET para baixar.');

    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $now = date('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Admin fictício','admin@example.invalid','hash-ficticio','admin','$now','$now')");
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

    $pdf = "%PDF-1.4\n%fake\n" . str_repeat('A', 60);
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    $mp3 = 'ID3' . random_bytes(300);
    $xlsx = 'PK' . random_bytes(200);
    $txt = "senha=valor-secreto-de-teste\n";
    $pdfId = $addDocument('contrato.pdf', $pdf);
    $pngId = $addDocument('foto.PNG', $png);
    $mp3Id = $addDocument('ligação.mp3', $mp3);
    $xlsxId = $addDocument('planilha.xlsx', $xlsx);
    $txtId = $addDocument('notas.txt', $txt);
    $htmlId = $addDocument('malicioso.html', '<script>alert(1)</script>');
    $oddId = $addDocument("rel\"a\r\ntório.pdf", $pdf . 'variante');

    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];
    $controller = new DocumentFileController($pdo, $storageDirectory);

    $response = $controller->open($pdfId);
    expect($response->status === 200 && $response->body === $pdf, 'PDF abre com o conteúdo original.');
    expect($response->headers['Content-Type'] === 'application/pdf' && str_starts_with($response->headers['Content-Disposition'], 'inline;'), 'PDF é servido inline com o tipo correto.');
    expect($response->headers['Content-Length'] === (string) strlen($pdf) && $response->headers['X-Content-Type-Options'] === 'nosniff', 'Tamanho e nosniff definidos.');
    expect($response->headers['Cache-Control'] === 'private, no-store', 'Arquivos não ficam em cache compartilhado.');
    $imageResponse = $controller->open($pngId);
    expect($imageResponse->status === 200 && $imageResponse->headers['Content-Type'] === 'image/png' && $imageResponse->body === $png, 'Imagem abre inline (extensão em maiúsculas).');
    $audioResponse = $controller->open($mp3Id);
    expect($audioResponse->headers['Content-Type'] === 'audio/mpeg' && $audioResponse->headers['Accept-Ranges'] === 'bytes', 'Áudio abre inline e anuncia suporte a intervalos.');

    $size = strlen($pdf);
    $_SERVER['HTTP_RANGE'] = 'bytes=0-3';
    $partial = $controller->open($pdfId);
    expect($partial->status === 206 && $partial->body === substr($pdf, 0, 4) && $partial->headers['Content-Range'] === 'bytes 0-3/' . $size && $partial->headers['Content-Length'] === '4', 'Intervalo inicial devolve 206.');
    $_SERVER['HTTP_RANGE'] = 'bytes=-5';
    $suffix = $controller->open($pdfId);
    expect($suffix->status === 206 && $suffix->body === substr($pdf, -5) && $suffix->headers['Content-Range'] === 'bytes ' . ($size - 5) . '-' . ($size - 1) . '/' . $size, 'Intervalo final (sufixo) devolve 206.');
    $_SERVER['HTTP_RANGE'] = 'bytes=5-9';
    expect($controller->open($pdfId)->status === 206, 'Intervalo do meio devolve 206.');
    $_SERVER['HTTP_RANGE'] = 'bytes=99999-';
    $unsatisfiable = $controller->open($pdfId);
    expect($unsatisfiable->status === 416 && $unsatisfiable->headers['Content-Range'] === 'bytes */' . $size, 'Intervalo fora do arquivo devolve 416.');
    $_SERVER['HTTP_RANGE'] = 'bytes=abc';
    expect($controller->open($pdfId)->status === 200, 'Cabeçalho Range inválido é ignorado.');
    $_SERVER['HTTP_RANGE'] = 'bytes=0-3';
    $downloadWithRange = $controller->download($pdfId);
    expect($downloadWithRange->status === 200 && $downloadWithRange->body === $pdf, 'Download ignora Range e entrega o arquivo inteiro.');
    unset($_SERVER['HTTP_RANGE']);

    $download = $controller->download($pdfId);
    expect($download->status === 200 && str_starts_with($download->headers['Content-Disposition'], 'attachment;') && $download->body === $pdf, 'Baixar força attachment com o conteúdo original.');

    $office = $controller->open($xlsxId);
    expect($office->status === 200 && str_starts_with($office->headers['Content-Disposition'], 'attachment;') && !isset($office->headers['Accept-Ranges']), 'Excel nunca abre inline: cai para download.');
    expect(str_contains($office->headers['Content-Type'], 'spreadsheetml.sheet') && $office->body === $xlsx, 'O download do Excel mantém o tipo e o conteúdo originais.');
    expect($controller->open($txtId)->headers['Content-Type'] === 'text/plain; charset=UTF-8', 'Texto simples é servido como text/plain.');

    expect($controller->open($htmlId)->status === 400 && $controller->download($htmlId)->status === 400, 'Extensão não permitida (ex.: .html) nunca é servida.');
    expect($controller->open(999999)->status === 404, 'Documento inexistente retorna 404.');
    $odd = $controller->download($oddId)->headers['Content-Disposition'];
    expect(!str_contains($odd, "\r") && !str_contains($odd, "\n") && substr_count($odd, '"') === 2, 'Nome de arquivo hostil não injeta cabeçalhos.');

    $openCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'documents' AND action = 'consulta' AND field_name = 'open' AND record_id = " . $pdfId)->fetchColumn();
    expect($openCount === 3, 'Cada abertura é auditada; requisições de intervalo que não começam em 0 não repetem o registro (esperado 3, obtido ' . $openCount . ').');
    $downloadCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'documents' AND action = 'consulta' AND field_name = 'download' AND record_id = " . $xlsxId)->fetchColumn();
    expect($downloadCount === 1, 'O download de Excel é auditado como download.');
    foreach ($pdo->query("SELECT old_value, new_value, sensitive_field FROM audit_logs WHERE table_name = 'documents'")->fetchAll() as $auditRow) {
        expect($auditRow['old_value'] === null && $auditRow['new_value'] === null, 'A auditoria de arquivos não guarda valores.');
    }

    $restricted = ['id' => 1, 'name' => 'Leitor', 'role' => 'viewer', 'can_reveal_secrets' => false,
        'permissions' => array_replace_recursive(Permissions::emptyMatrix(), ['documents' => ['view' => true]])];
    $_SESSION = ['user' => $restricted];
    expect($controller->open($pdfId)->status === 200 && $controller->download($pngId)->status === 200, 'Somente leitura abre e baixa mídia (PDF, imagem, áudio).');
    expect($controller->download($xlsxId)->status === 403 && $controller->open($txtId)->status === 403, 'Sem a permissão de revelar credenciais, formatos técnicos são negados.');
    expect((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado' AND table_name = 'documents'")->fetchColumn() >= 2, 'As negações são auditadas.');
    $_SESSION = ['user' => array_replace($restricted, ['can_reveal_secrets' => true])];
    expect($controller->download($xlsxId)->status === 200, 'Com a permissão de revelar credenciais o formato técnico é liberado.');
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Admin fictício', 'role' => 'admin']];

    $tamperedId = $addDocument('adulterado.pdf', $pdf . 'adulterado');
    $tamperedFile = $pdo->query('SELECT stored_filename FROM documents WHERE id = ' . $tamperedId)->fetchColumn();
    file_put_contents($storageDirectory . DIRECTORY_SEPARATOR . $tamperedFile, CredentialCipher::encrypt('conteúdo diferente'));
    $integrityRejected = false;
    try {
        $controller->open($tamperedId);
    } catch (RuntimeException) {
        $integrityRejected = true;
    }
    expect($integrityRejected, 'Arquivo cujo hash não confere nunca é entregue.');
    unlink($storageDirectory . DIRECTORY_SEPARATOR . $tamperedFile);
    $missingRejected = false;
    try {
        $controller->download($tamperedId);
    } catch (RuntimeException) {
        $missingRejected = true;
    }
    expect($missingRejected, 'Arquivo ausente no armazenamento gera erro, não resposta vazia.');

    unset($controller, $response, $imageResponse, $audioResponse, $partial, $suffix, $unsatisfiable, $downloadWithRange, $download, $office, $addDocument);
    $pdo = null;
    fwrite(STDOUT, "OK: documentos como repositório de arquivos (abrir PDF/imagem/áudio, baixar, intervalos, Excel/Word somente download), formatos perigosos bloqueados, integridade, permissões e auditoria.\n");
} finally {
    $_SESSION = $sessionBefore;
    $_SERVER = $serverBefore;
    $pdo = null;
    $addDocument = null;
    $controller = null;
    Database::resetConnection();
    gc_collect_cycles();
    foreach (glob($storageDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($storageDirectory)) {
        rmdir($storageDirectory);
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}
