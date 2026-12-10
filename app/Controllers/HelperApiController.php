<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\CredentialCipher;
use NewDoc\DocumentFileTypes;
use NewDoc\LoginThrottle;
use NewDoc\PasswordPolicy;
use NewDoc\Permissions;
use NewDoc\Response;
use PDO;
use RuntimeException;

/**
 * API usada pelo helper local do Windows. O dispositivo se identifica por bearer token (pareado uma vez)
 * e cada abertura exige uma autorização de 60 segundos criada pelo clique do usuário logado no navegador.
 */
final class HelperApiController
{
    private const ALLOWED = ['xlsx', 'xls', 'docx', 'doc'];

    public function __construct(private readonly PDO $pdo, private readonly ?string $storageDirectory = null)
    {
    }

    public function handle(string $method, string $path): Response
    {
        if ($method === 'POST' && $path === '/api/helper/login') {
            $payload = json_decode((string) file_get_contents('php://input'), true);

            return $this->login(is_array($payload) ? $payload : []);
        }
        if ($method === 'POST' && $path === '/api/helper/logout') {
            return $this->logout($this->bearerToken());
        }
        if ($method === 'GET' && preg_match('#^/api/helper/documents/([1-9][0-9]*)$#', $path, $matches) === 1) {
            return $this->openDocument((int) $matches[1], $this->bearerToken());
        }

        return $this->json(['error' => 'Rota não encontrada.'], 404);
    }

    /** @param array<string, mixed> $payload */
    public function login(array $payload): Response
    {
        $email = strtolower(trim(substr((string) ($payload['email'] ?? ''), 0, 254)));
        $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
        $device = trim(substr((string) ($payload['device'] ?? ''), 0, 120));
        if ($device === '') {
            $device = 'Máquina sem nome';
        }
        $throttle = new LoginThrottle($this->pdo);
        $ip = Audit::clientIp();
        if ($email === '' || $throttle->isBlocked($email, $ip)) {
            return $this->json(
                ['error' => $email === '' ? 'Informe o e-mail.' : 'Muitas tentativas de acesso. Aguarde 15 minutos.'],
                $email === '' ? 422 : 429
            );
        }
        $passwordIsValid = PasswordPolicy::isValid($password);
        $statement = $this->pdo->prepare(
            'SELECT id, name, password_hash FROM users WHERE email = :email AND active = 1'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();
        if ($user === false || !$passwordIsValid || !password_verify($password, (string) $user['password_hash'])) {
            $throttle->recordFailure($email, $ip);
            $this->audit(null, 'login', 'users', null, 'helper_login_failed', null);

            return $this->json(['error' => 'Não foi possível autenticar.'], 401);
        }
        $throttle->clear($email, $ip);
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $existing = $this->pdo->prepare('SELECT id FROM device_tokens WHERE user_id = :user_id AND name = :name');
        $existing->execute(['user_id' => (int) $user['id'], 'name' => $device]);
        $deviceId = $existing->fetchColumn();
        if ($deviceId !== false) {
            $this->pdo->prepare(
                'UPDATE device_tokens SET token_hash = :hash, revoked_at = NULL, last_used_at = :now WHERE id = :id'
            )->execute(['hash' => hash('sha256', $token), 'now' => $now, 'id' => (int) $deviceId]);
        } else {
            $this->pdo->prepare(
                'INSERT INTO device_tokens (user_id, name, token_hash, created_at) VALUES (:user_id, :name, :hash, :now)'
            )->execute(['user_id' => (int) $user['id'], 'name' => $device, 'hash' => hash('sha256', $token), 'now' => $now]);
        }
        $this->audit((int) $user['id'], 'login', 'users', (int) $user['id'], 'helper_login', null);

        return $this->json(['token' => $token, 'user' => ['name' => (string) $user['name']]]);
    }

    public function logout(?string $token): Response
    {
        $user = $this->authenticate($token);
        if ($user === null) {
            return $this->json(['error' => 'Sessão do helper inválida.'], 401);
        }
        $this->pdo->prepare('DELETE FROM device_tokens WHERE id = :id')->execute(['id' => (int) $user['device_id']]);
        $this->audit((int) $user['id'], 'logout', 'users', (int) $user['id'], 'helper_logout', null);

        return $this->json(['ok' => true]);
    }

    public function openDocument(int $id, ?string $token): Response
    {
        $user = $this->authenticate($token);
        if ($user === null) {
            return $this->json(['error' => 'Sessão do helper inválida.'], 401);
        }
        [$matrix, $reveal] = $this->context(
            (int) $user['id'],
            (string) $user['role'],
            (int) $user['can_reveal_secrets']
        );
        if (($matrix['documents']['view'] ?? false) !== true || !$reveal) {
            $this->audit((int) $user['id'], 'acesso_negado', 'documents', $id, 'documents:view', null);

            return $this->json(['error' => 'Sem permissão para abrir este arquivo.'], 403);
        }
        $statement = $this->pdo->prepare(
            'SELECT id, company_id, original_filename, stored_filename, file_hash_sha256 FROM documents WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $document = $statement->fetch();
        if ($document === false) {
            return $this->json(['error' => 'Documento não encontrado.'], 404);
        }
        $extension = DocumentFileTypes::extensionOf((string) $document['original_filename']);
        if (!in_array($extension, self::ALLOWED, true)) {
            return $this->json(
                ['error' => 'O helper abre apenas Excel e Word. Use o navegador para os demais formatos.'],
                415
            );
        }
        if (!$this->consumeGrant((int) $user['id'], $id)) {
            $this->audit((int) $user['id'], 'acesso_negado', 'documents', $id, 'helper:sem_autorizacao_web', null);

            return $this->json(
                ['error' => 'Abra o arquivo pelo botão "Abrir no aplicativo" no NewDOC, com o usuário logado no navegador.'],
                403
            );
        }
        $content = $this->readOriginal($document);
        $this->audit(
            (int) $user['id'],
            'consulta',
            'documents',
            $id,
            'helper_open',
            $document['company_id'] === null ? null : (int) $document['company_id']
        );

        return new Response(200, $content, [
            'Content-Type' => DocumentFileTypes::contentType($extension),
            'Content-Disposition' => DocumentFileTypes::disposition('attachment', (string) $document['original_filename']),
            'Cache-Control' => 'private, no-store',
            'Content-Length' => (string) strlen($content),
        ]);
    }

    /** Consome, de forma atômica, a autorização criada pelo clique no navegador (uso único, 60 segundos). */
    private function consumeGrant(int $userId, int $documentId): bool
    {
        $now = date('Y-m-d H:i:s');
        $find = $this->pdo->prepare(
            'SELECT id FROM helper_grants
             WHERE user_id = :user_id AND document_id = :document_id AND used_at IS NULL AND expires_at >= :now
             ORDER BY id DESC LIMIT 1'
        );
        $find->execute(['user_id' => $userId, 'document_id' => $documentId, 'now' => $now]);
        $grantId = $find->fetchColumn();
        if ($grantId === false) {
            return false;
        }
        $consume = $this->pdo->prepare('UPDATE helper_grants SET used_at = :now WHERE id = :id AND used_at IS NULL');
        $consume->execute(['now' => $now, 'id' => (int) $grantId]);

        return $consume->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    private function authenticate(?string $token): ?array
    {
        if ($token === null || strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.role, u.can_reveal_secrets, d.id AS device_id
             FROM device_tokens d
             JOIN users u ON u.id = d.user_id
             WHERE d.token_hash = :hash AND d.revoked_at IS NULL AND u.active = 1'
        );
        $statement->execute(['hash' => hash('sha256', $token)]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }
        $this->pdo->prepare('UPDATE device_tokens SET last_used_at = :now WHERE id = :id')
            ->execute(['now' => date('Y-m-d H:i:s'), 'id' => (int) $row['device_id']]);

        return $row;
    }

    /**
     * @return array{0: array<string, array<string, bool>>, 1: bool}
     */
    private function context(int $userId, string $role, int $revealColumn): array
    {
        $matrix = Permissions::load($this->pdo, $userId);
        if ($matrix === null) {
            return [Permissions::legacy($role), in_array($role, ['admin', 'technician'], true)];
        }

        return [$matrix, $revealColumn === 1];
    }

    /** @param array<string, mixed> $document */
    private function readOriginal(array $document): string
    {
        $directory = rtrim($this->storageDirectory ?? (NEWDOC_ROOT . '/storage/documents'), '/\\');
        $path = $directory . DIRECTORY_SEPARATOR . basename((string) $document['stored_filename']);
        if (!is_file($path)) {
            throw new RuntimeException('Arquivo original ausente para o documento ' . (int) $document['id'] . '.');
        }
        $payload = file_get_contents($path);
        if ($payload === false) {
            throw new RuntimeException('Falha ao ler o documento ' . (int) $document['id'] . '.');
        }
        $content = CredentialCipher::decrypt($payload);
        if (!hash_equals((string) $document['file_hash_sha256'], hash('sha256', $content))) {
            throw new RuntimeException('Integridade do documento ' . (int) $document['id'] . ' não confere.');
        }

        return $content;
    }

    private function bearerToken(): ?string
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            $all = getallheaders();
            $header = is_array($all) ? (string) ($all['Authorization'] ?? '') : '';
        }
        if (preg_match('/^Bearer\s+([A-Za-z0-9]+)$/', $header, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function audit(?int $userId, string $action, string $table, ?int $recordId, ?string $field, ?int $companyId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_logs
                (user_id, action, table_name, record_id, field_name, sensitive_field, company_id, ip_address, user_agent, created_at)
             VALUES
                (:user_id, :action, :table_name, :record_id, :field, 0, :company_id, :ip, NULL, :now)'
        );
        $statement->execute([
            'user_id' => $userId,
            'action' => $action,
            'table_name' => $table,
            'record_id' => $recordId,
            'field' => $field,
            'company_id' => $companyId,
            'ip' => Audit::clientIp(),
            'now' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): Response
    {
        return new Response(
            $status,
            json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
            ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }
}
