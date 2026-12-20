<?php

declare(strict_types=1);

namespace NewDoc;

use NewDoc\Controllers\AuditController;
use NewDoc\Controllers\BackupController;
use NewDoc\Controllers\AuthController;
use NewDoc\Controllers\CompanyController;
use NewDoc\Controllers\CredentialController;
use NewDoc\Controllers\DashboardController;
use NewDoc\Controllers\DeviceController;
use NewDoc\Controllers\HelperApiController;
use NewDoc\Controllers\DocumentController;
use NewDoc\Controllers\DocumentFileController;
use NewDoc\Controllers\NewbotController;
use NewDoc\Controllers\NewsicController;
use NewDoc\Controllers\NewvozController;
use NewDoc\Controllers\UserController;
use PDO;

final class Application
{
    public function __construct(private ?PDO $pdo)
    {
    }

    public function handle(): Response
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        if (str_starts_with($path, '/api/helper/')) {
            return (new HelperApiController($this->pdo))->handle($method, $path);
        }
        if ($method === 'POST' && $path === '/preferencias/tema' && !Csrf::verify($_POST['_csrf'] ?? null)) {
            return new Response(419, json_encode(['ok' => false, 'error' => 'csrf_invalid'], JSON_THROW_ON_ERROR), [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        if ($method === 'POST' && !Csrf::verify($_POST['_csrf'] ?? null)) {
            return View::render('errors/419', [], 419);
        }

        if ($path === '/login') {
            $controller = new AuthController($this->pdo);
            if ($method === 'GET') {
                return $controller->loginForm();
            }
            if ($method === 'POST') {
                return $controller->login();
            }

            return View::render('errors/404', [], 404);
        }

        if (Auth::user() === null) {
            return Response::redirect('/login');
        }

        if (!Auth::refresh($this->pdo)) {
            unset($_SESSION['user']);
            Session::destroy();

            return Response::redirect('/login');
        }
        if (Auth::mustChangePassword() && !in_array($path, ['/senha', '/logout'], true)) {
            return Response::redirect('/senha');
        }
        if ($path === '/preferencias/tema' && $method === 'POST') {
            $theme = strtolower(trim((string) ($_POST['theme'] ?? '')));
            if (!in_array($theme, ['light', 'dark'], true)) {
                return new Response(422, json_encode(['ok' => false, 'error' => 'invalid_theme'], JSON_THROW_ON_ERROR), [
                    'Content-Type' => 'application/json; charset=UTF-8',
                    'Cache-Control' => 'no-store',
                ]);
            }
            if (!isset($_SESSION['preferences']) || !is_array($_SESSION['preferences'])) {
                $_SESSION['preferences'] = [];
            }
            $_SESSION['preferences']['theme'] = $theme;
            return new Response(200, json_encode(['ok' => true, 'theme' => $theme], JSON_THROW_ON_ERROR), [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        if ($path === '/senha' && in_array($method, ['GET', 'POST'], true)) {
            $account = new \NewDoc\Controllers\AccountController($this->pdo);

            return $method === 'GET' ? $account->form() : $account->update();
        }
        if (!RouteGuard::allows($method, $path)) {
            $required = RouteGuard::requirement($method, $path);
            if ($required !== null && in_array($required[0], ['newsic', 'newbot', 'newvoz'], true)) {
                try {
                    Audit::record($this->pdo, 'acesso_negado', 'access_control', null, $required[0] . ':' . implode('|', $required[1]));
                } catch (\Throwable) {
                    // A resposta 403 não depende da auditoria.
                }
            }

            return View::render('errors/403', [], 403);
        }
        if ($path === '/logout' && $method === 'POST') {
            return (new AuthController($this->pdo))->logout();
        }
        if ($path === '/' && $method === 'GET') {
            return (new DashboardController($this->pdo))->index();
        }
        if ($path === '/configuracoes' && $method === 'GET') {
            return (new BackupController($this->pdo))->settings();
        }
        if ($path === '/configuracoes/backup' && $method === 'GET') {
            return (new BackupController($this->pdo))->index();
        }
        if ($path === '/configuracoes/backup/agora' && $method === 'POST') {
            return (new BackupController($this->pdo))->create();
        }
        if ($path === '/configuracoes/backup/restaurar/listar' && $method === 'POST') {
            return (new BackupController($this->pdo))->listRestores();
        }
        if ($path === '/configuracoes/backup/restaurar' && $method === 'POST') {
            $controller = new BackupController($this->pdo);
            $this->pdo = null;
            return $controller->restore();
        }
        if ($path === '/configuracoes/backup/pasta' && $method === 'POST') {
            return (new BackupController($this->pdo))->saveDirectory();
        }
        if ($path === '/configuracoes/backup/programacao' && $method === 'POST') {
            return (new BackupController($this->pdo))->saveSchedule();
        }
        if (preg_match('#^/configuracoes/backup/baixar/(newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite)$#', $path, $matches) === 1 && $method === 'GET') {
            return (new BackupController($this->pdo))->download($matches[1]);
        }
        if (preg_match('#^/configuracoes/backup/excluir/(newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite)$#', $path, $matches) === 1 && $method === 'POST') {
            return (new BackupController($this->pdo))->delete($matches[1]);
        }
        if ($path === '/configuracoes/dispositivos' && $method === 'GET') {
            return Auth::isAdmin()
                ? (new DeviceController($this->pdo))->index()
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/configuracoes/dispositivos/([1-9][0-9]*)/revogar$#', $path, $matches) === 1 && $method === 'POST') {
            return Auth::isAdmin()
                ? (new DeviceController($this->pdo))->revoke((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if ($path === '/empresas' && $method === 'GET') {
            return (new CompanyController($this->pdo))->index();
        }
        if ($path === '/empresas/nova' && $method === 'GET') {
            return Auth::canManage()
                ? (new CompanyController($this->pdo))->create()
                : View::render('errors/403', [], 403);
        }
        if ($path === '/empresas' && $method === 'POST') {
            return (new CompanyController($this->pdo))->store();
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/editar$#', $path, $matches) === 1 && $method === 'GET') {
            return Auth::canManage()
                ? (new CompanyController($this->pdo))->edit((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)$#', $path, $matches) === 1) {
            $controller = new CompanyController($this->pdo);
            if ($method === 'GET') {
                return $controller->show((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->update((int) $matches[1]);
            }
        }
        if ($path === '/newsic' && $method === 'GET') {
            return (new NewsicController($this->pdo))->index();
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/newsic$#', $path, $matches) === 1) {
            $controller = new NewsicController($this->pdo);
            if ($method === 'GET') {
                return $controller->company((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->store((int) $matches[1]);
            }
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/newsic/nova$#', $path, $matches) === 1 && $method === 'GET') {
            return (new NewsicController($this->pdo))->create((int) $matches[1]);
        }
        if (preg_match('#^/newsic/([1-9][0-9]*)/exportar$#', $path, $matches) === 1) {
            return (new \NewDoc\Controllers\NewsicExportController($this->pdo))->handle((int) $matches[1]);
        }
        if (preg_match('#^/newsic/([1-9][0-9]*)/ramais/lote$#', $path, $matches) === 1) {
            return (new \NewDoc\Controllers\NewsicImportController($this->pdo))->handle((int) $matches[1]);
        }
        if (preg_match('#^/newsic/([1-9][0-9]*)/ramais/excluir$#', $path, $matches) === 1) {
            return (new \NewDoc\Controllers\NewsicDeleteController($this->pdo))->handle((int) $matches[1]);
        }
        foreach (['troncos' => 'trunks', 'direcionamentos' => 'routings', 'ura' => 'ura_options'] as $deleteSlug => $deleteSection) {
            if (preg_match('#^/newsic/([1-9][0-9]*)/' . $deleteSlug . '/excluir$#', $path, $matches) === 1) {
                return (new \NewDoc\Controllers\NewsicRecordDeleteController($this->pdo, $deleteSection))->handle((int) $matches[1]);
            }
        }
        if (preg_match('#^/newsic/([1-9][0-9]*)/dados$#', $path, $matches) === 1 && $method === 'POST') {
            return (new NewsicController($this->pdo))->saveChild((int) $matches[1]);
        }
        if (preg_match('#^/newsic/([1-9][0-9]*)$#', $path, $matches) === 1) {
            $controller = new NewsicController($this->pdo);
            if ($method === 'GET') {
                return $controller->show((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->update((int) $matches[1]);
            }
        }
        if ($path === '/newbot' && $method === 'GET') {
            return (new NewbotController($this->pdo))->index();
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/newbot$#', $path, $matches) === 1) {
            $controller = new NewbotController($this->pdo);
            if ($method === 'GET') {
                return $controller->company((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->store((int) $matches[1]);
            }
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/newbot/nova$#', $path, $matches) === 1 && $method === 'GET') {
            return (new NewbotController($this->pdo))->create((int) $matches[1]);
        }
        if (preg_match('#^/newbot/([1-9][0-9]*)/dados$#', $path, $matches) === 1 && $method === 'POST') {
            return (new NewbotController($this->pdo))->saveChild((int) $matches[1]);
        }
        if (preg_match('#^/newbot/([1-9][0-9]*)/dados/excluir$#', $path, $matches) === 1 && $method === 'POST') {
            return (new NewbotController($this->pdo))->deleteChild((int) $matches[1]);
        }
        if (preg_match('#^/newbot/([1-9][0-9]*)$#', $path, $matches) === 1) {
            $controller = new NewbotController($this->pdo);
            if ($method === 'GET') {
                return $controller->show((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->update((int) $matches[1]);
            }
        }
        if ($path === '/newvoz' && $method === 'GET') {
            return (new NewvozController($this->pdo))->index();
        }
        if (preg_match('#^/empresas/([1-9][0-9]*)/newvoz$#', $path, $matches) === 1) {
            $controller = new NewvozController($this->pdo);
            if ($method === 'GET') {
                return $controller->company((int) $matches[1]);
            }
            if ($method === 'POST') {
                return $controller->store((int) $matches[1]);
            }
        }
        if (preg_match('#^/newvoz/([1-9][0-9]*)/excluir$#', $path, $matches) === 1 && $method === 'POST') {
            return (new NewvozController($this->pdo))->delete((int) $matches[1]);
        }
        if (preg_match('#^/newvoz/([1-9][0-9]*)$#', $path, $matches) === 1 && $method === 'POST') {
            return (new NewvozController($this->pdo))->update((int) $matches[1]);
        }
        if ($path === '/usuarios' && $method === 'GET') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->index()
                : View::render('errors/403', [], 403);
        }
        if ($path === '/usuarios/novo' && $method === 'GET') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->create()
                : View::render('errors/403', [], 403);
        }
        if ($path === '/usuarios' && $method === 'POST') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->store()
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/usuarios/([1-9][0-9]*)/editar$#', $path, $matches) === 1 && $method === 'GET') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->edit((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/usuarios/([1-9][0-9]*)$#', $path, $matches) === 1 && $method === 'POST') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->update((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/usuarios/([1-9][0-9]*)/senha$#', $path, $matches) === 1 && $method === 'POST') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->resetPassword((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/usuarios/([1-9][0-9]*)/senha$#', $path, $matches) === 1 && $method === 'GET') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->passwordForm((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/usuarios/([1-9][0-9]*)/status$#', $path, $matches) === 1 && $method === 'POST') {
            return Auth::isAdmin()
                ? (new UserController($this->pdo))->toggleStatus((int) $matches[1])
                : View::render('errors/403', [], 403);
        }
        if (preg_match('#^/credenciais/([a-z_]+)/([1-9][0-9]*)/revelar$#', $path, $matches) === 1 && $method === 'POST') {
            return (new CredentialController($this->pdo))->reveal($matches[1], (int) $matches[2]);
        }
        if ($path === '/documentos/excluir' && $method === 'POST') {
            return (new DocumentController($this->pdo))->deleteSelected();
        }
        if ($path === '/documentos' && $method === 'GET') {
            return (new DocumentController($this->pdo))->index();
        }
        if (preg_match('#^/documentos/([1-9][0-9]*)/abrir$#', $path, $matches) === 1 && $method === 'GET') {
            return (new DocumentFileController($this->pdo))->open((int) $matches[1]);
        }
        if (preg_match('#^/documentos/([1-9][0-9]*)/baixar$#', $path, $matches) === 1 && $method === 'GET') {
            return (new DocumentFileController($this->pdo))->download((int) $matches[1]);
        }
        if (preg_match('#^/documentos/([1-9][0-9]*)/aplicativo$#', $path, $matches) === 1 && $method === 'POST') {
            return (new DocumentFileController($this->pdo))->launchHelper((int) $matches[1]);
        }
        if ($path === '/documentos/novo' && $method === 'GET') {
            return Auth::canManage()
                ? (new DocumentController($this->pdo))->create()
                : View::render('errors/403', [], 403);
        }
        if ($path === '/documentos' && $method === 'POST') {
            return (new DocumentController($this->pdo))->store();
        }
        if (preg_match('#^/documentos/([1-9][0-9]*)/status$#', $path, $matches) === 1 && $method === 'POST') {
            return (new DocumentController($this->pdo))->updateStatus((int) $matches[1]);
        }
        if ($path === '/auditoria' && $method === 'GET') {
            return (new AuditController($this->pdo))->index();
        }

        return View::render('errors/404', [], 404);
    }
}
