<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\CredentialCipher;
use NewDoc\DocumentFileTypes;
use NewDoc\Response;
use NewDoc\View;
use PDO;
use RuntimeException;

/** Abre (PDF, imagem, áudio, texto) ou baixa o arquivo original de um documento, sempre com sessão e auditoria. */
final class DocumentFileController
{
    public function __construct(private readonly PDO $pdo, private readonly ?string $storageDirectory = null)
    {
    }

    public function open(int $id): Response
    {
        return $this->serve($id, false);
    }

    public function download(int $id): Response
    {
        return $this->serve($id, true);
    }

    /** Cria a autorização de 60 segundos (uso único) e aciona o helper com o ID do documento, sem token na URL. */
    public function launchHelper(int $id): Response
    {
        $statement = $this->pdo->prepare('SELECT id, company_id, original_filename FROM documents WHERE id = :id');
        $statement->execute(['id' => $id]);
        $document = $statement->fetch();
        if (!$document) {
            return View::render('errors/404', [], 404);
        }
        $companyId = $document['company_id'] === null ? null : (int) $document['company_id'];
        $extension = DocumentFileTypes::extensionOf((string) $document['original_filename']);
        if (!in_array($extension, ['xlsx', 'xls', 'docx', 'doc'], true)) {
            return View::render('errors/400', [], 400);
        }
        if (!Auth::canRevealSecrets()) {
            return Auth::denyAction($this->pdo, 'documents', 'reveal', 'documents', $id, $companyId);
        }
        $now = time();
        $this->pdo->prepare('DELETE FROM helper_grants WHERE expires_at < :limit')
            ->execute(['limit' => date('Y-m-d H:i:s', $now - 86400)]);
        $this->pdo->prepare(
            'INSERT INTO helper_grants (user_id, document_id, created_at, expires_at) VALUES (:user_id, :document_id, :created_at, :expires_at)'
        )->execute([
            'user_id' => (int) (Auth::user()['id'] ?? 0),
            'document_id' => $id,
            'created_at' => date('Y-m-d H:i:s', $now),
            'expires_at' => date('Y-m-d H:i:s', $now + 60),
        ]);

        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
            return new Response(200, (string) json_encode([
                'target' => 'newdoc://open/' . $id,
                'filename' => (string) $document['original_filename'],
            ], JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }

        return View::render('documents/helper_launch', [
            'documentId' => $id,
            'filename' => (string) $document['original_filename'],
        ]);
    }

    private function serve(int $id, bool $download): Response
    {
        $statement = $this->pdo->prepare(
            'SELECT id, company_id, original_filename, stored_filename, file_hash_sha256 FROM documents WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $document = $statement->fetch();
        if (!$document) {
            return View::render('errors/404', [], 404);
        }
        $companyId = $document['company_id'] === null ? null : (int) $document['company_id'];
        $extension = DocumentFileTypes::extensionOf((string) $document['original_filename']);
        if (!DocumentFileTypes::isAllowed($extension)) {
            return View::render('errors/400', [], 400);
        }
        if (DocumentFileTypes::requiresSecretsPermission($extension) && !Auth::canRevealSecrets()) {
            return Auth::denyAction($this->pdo, 'documents', 'reveal', 'documents', $id, $companyId);
        }

        $inline = !$download && DocumentFileTypes::opensInBrowser($extension);
        $content = $this->readOriginal($document);
        $size = strlen($content);
        $status = 200;
        $body = $content;
        $headers = [
            'Content-Type' => DocumentFileTypes::contentType($extension),
            'Content-Disposition' => DocumentFileTypes::disposition($inline ? 'inline' : 'attachment', (string) $document['original_filename']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        $audit = true;
        if ($inline) {
            $headers['Accept-Ranges'] = 'bytes';
            $range = $this->parseRange((string) ($_SERVER['HTTP_RANGE'] ?? ''), $size);
            if ($range === null) {
                return new Response(416, '', ['Content-Range' => 'bytes */' . $size, 'Cache-Control' => 'private, no-store']);
            }
            if ($range !== false) {
                [$start, $end] = $range;
                $status = 206;
                $body = substr($content, $start, $end - $start + 1);
                $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
                $audit = $start === 0;
            }
        }
        $headers['Content-Length'] = (string) strlen($body);
        if ($audit) {
            Audit::record($this->pdo, 'consulta', 'documents', $id, $inline ? 'open' : 'download', $companyId);
        }

        return new Response($status, $body, $headers);
    }

    /** @return array{0: int, 1: int}|false|null false = ignorar o cabeçalho; null = intervalo não satisfatório */
    private function parseRange(string $header, int $size): array|false|null
    {
        if ($header === '' || preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $matches) !== 1) {
            return false;
        }
        [, $first, $last] = $matches;
        if ($first === '' && $last === '') {
            return false;
        }
        if ($first === '') {
            $length = (int) $last;
            if ($length < 1) {
                return null;
            }

            return [max(0, $size - $length), $size - 1];
        }
        $start = (int) $first;
        $end = $last === '' ? $size - 1 : min((int) $last, $size - 1);
        if ($start >= $size || $start > $end) {
            return null;
        }

        return [$start, $end];
    }

    /** @param array<string, mixed> $document */
    private function readOriginal(array $document): string
    {
        $directory = rtrim($this->storageDirectory ?? (NEWDOC_ROOT . '/storage/documents'), '/\\');
        $path = $directory . DIRECTORY_SEPARATOR . basename((string) $document['stored_filename']);
        if (!is_file($path)) {
            throw new RuntimeException('Arquivo original do documento ' . (int) $document['id'] . ' não encontrado no armazenamento.');
        }
        $payload = file_get_contents($path);
        if ($payload === false) {
            throw new RuntimeException('Não foi possível ler o arquivo armazenado do documento ' . (int) $document['id'] . '.');
        }
        $content = CredentialCipher::decrypt($payload);
        unset($payload);
        if (!hash_equals((string) $document['file_hash_sha256'], hash('sha256', $content))) {
            throw new RuntimeException('A integridade do documento ' . (int) $document['id'] . ' não confere com o hash SHA-256 registrado.');
        }

        return $content;
    }
}
