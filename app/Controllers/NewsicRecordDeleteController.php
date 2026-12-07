<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Auth;
use NewDoc\Csrf;
use NewDoc\Flash;
use NewDoc\NewsicRecordDelete;
use NewDoc\Response;
use PDO;
use Throwable;

final class NewsicRecordDeleteController
{
    public function __construct(private readonly PDO $pdo, private readonly string $section) {}

    public function handle(int $id): Response
    {
        $response = $this->dispatch($id);

        return new Response($response->status, $response->body, array_merge($response->headers, [
            'Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    private function wantsJson(): bool
    {
        return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private function json(array $data, int $status = 200): Response
    {
        return new Response($status, json_encode($data, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    private function dispatch(int $id): Response
    {
        if (!$this->wantsJson()) {
            return Response::redirect('/newsic/' . $id);
        }
        $userId = (int) (Auth::user()['id'] ?? 0);
        if (!Auth::can('newsic', 'delete') || $userId < 1) {
            return $this->json(['success' => false, 'error' => 'Acesso negado.'], 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return new Response(405, '', ['Allow' => 'POST']);
        }
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            return $this->json(['success' => false, 'error' => 'Sessão ou formulário inválido.'], 419);
        }
        try {
            $definition = NewsicRecordDelete::definition($this->section);
        } catch (Throwable) {
            return $this->json(['success' => false, 'error' => 'Solicitação inválida.'], 400);
        }
        $singular = $definition['singular'];
        $plural = $definition['plural'];
        $key = $definition['draft_key'];
        $query = $this->pdo->prepare('SELECT n.id FROM newsic_instances n WHERE n.id = :id');
        $query->execute(['id' => $id]);
        $exists = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!$exists) {
            return $this->json(['success' => false, 'error' => 'Servidor não encontrado.'], 404);
        }

        $service = new NewsicRecordDelete($this->pdo, $this->section);
        $action = $_POST['action'] ?? '';
        if ($action === 'cancel') {
            $draft = $_SESSION[$key] ?? null;
            $providedToken = $_POST['draft_token'] ?? null;
            if (is_array($draft) && is_string($providedToken) && is_string($draft['token'] ?? null)
                && hash_equals($draft['token'], $providedToken)
                && ($draft['instance_id'] ?? null) === $id && ($draft['user_id'] ?? null) === $userId
            ) {
                unset($_SESSION[$key]);
            }

            return $this->json(['success' => true]);
        }
        if ($action === 'preview') {
            unset($_SESSION[$key]);
            $ids = $_POST['ids'] ?? [];
            try {
                if (!is_array($ids)) {
                    throw new \RuntimeException('Seleção inválida.');
                }
                $preview = $service->preview($id, $ids);
                $token = bin2hex(random_bytes(32));
                $_SESSION[$key] = [
                    'instance_id' => $id, 'user_id' => $userId, 'token' => $token,
                    'expires' => $preview['expires'], 'sealed' => $preview['sealed'],
                ];

                return $this->json([
                    'success' => true, 'instance' => $preview['instance'], 'rows' => $preview['rows'],
                    'token' => $token, 'expires' => $preview['expires'],
                ]);
            } catch (Throwable) {
                return $this->json(['success' => false, 'error' => 'Não foi possível preparar a exclusão. Selecione de 1 a 500 ' . $plural . ' deste servidor e tente novamente. Nenhum ' . $singular . ' foi excluído.'], 422);
            }
        }
        if ($action === 'confirm') {
            $draft = $_SESSION[$key] ?? null;
            $providedToken = $_POST['draft_token'] ?? null;
            if (!is_array($draft) || !is_string($providedToken) || !is_string($draft['token'] ?? null)
                || !hash_equals($draft['token'], $providedToken) || ($draft['instance_id'] ?? null) !== $id
                || ($draft['user_id'] ?? null) !== $userId || (int) ($draft['expires'] ?? 0) <= time()
                || ($_POST['confirm_delete'] ?? '') !== '1' || !is_string($draft['sealed'] ?? null)
            ) {
                return $this->json(['success' => false, 'error' => 'Confirmação inválida ou expirada. Volte à tabela e selecione os ' . $plural . ' novamente. Nenhum ' . $singular . ' foi excluído.'], 422);
            }
            unset($_SESSION[$key]);
            try {
                $count = $service->commit($id, $draft['sealed'], true);
                Flash::success($count . ' ' . $singular . '(s) excluído(s) definitivamente. Operação registrada na auditoria.');

                return $this->json(['success' => true, 'count' => $count]);
            } catch (Throwable) {
                return $this->json(['success' => false, 'error' => 'Nenhum ' . $singular . ' foi excluído. A seleção pode ter mudado; volte à tabela e gere uma nova confirmação.'], 422);
            }
        }

        return $this->json(['success' => false, 'error' => 'Solicitação inválida.'], 400);
    }
}
