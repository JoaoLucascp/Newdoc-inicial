<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\Csrf;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha página de configurações: ' . $label);
    }
};
$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
$previousCookie = $_COOKIE;
try {
    $pdo = new PDO('sqlite::memory:');
    MigrationRunner::migrate($pdo);
    $app = new Application($pdo);
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Usuário fictício', 'role' => 'technician']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/configuracoes';
    $response = $app->handle();

    $assert($response->status === 200, 'rota disponível para usuário autenticado');
    $assert(str_contains($response->body, '<h1>Configurações</h1>'), 'página renderizada');
    $assert(str_contains($response->body, 'href="/configuracoes" aria-current="page"'), 'navegação marcada como ativa');
    $assert(str_contains($response->body, 'data-sidebar-mode="auto"') && str_contains($response->body, 'data-sidebar-mode="manual"'), 'opções de recolhimento presentes');
    $assert(str_contains($response->body, 'data-theme-choice="light"') && str_contains($response->body, 'data-theme-choice="dark"'), 'seletor de tema claro e escuro presente');

    $assert(str_contains($response->body, '<html lang="pt-BR" data-theme="light">'), 'tema inicial padrão claro renderizado no HTML');
    $assert(str_contains($response->body, 'name="csrf-token"'), 'token CSRF disponibilizado ao JavaScript');
    $assert(str_contains($response->body, '/assets/theme-init.js?v=') && !str_contains($response->body, '<script>'), 'inicialização do tema usa asset externo compatível com CSP estrita');
    $assert(str_contains($response->body, 'data-theme-icon="sun"') && str_contains($response->body, 'data-theme-icon="moon"'), 'ícones de sol e lua disponíveis para sincronização');

    $csrf = Csrf::token();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/preferencias/tema';
    $_POST = ['_csrf' => $csrf, 'theme' => 'dark'];
    $savedTheme = $app->handle();
    $assert($savedTheme->status === 200 && json_decode($savedTheme->body, true) === ['ok' => true, 'theme' => 'dark'], 'endpoint salva tema e retorna JSON');
    $assert(($_SESSION['preferences']['theme'] ?? null) === 'dark', 'tema escuro persistido na sessão');

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/configuracoes';
    $_POST = [];
    $darkPage = $app->handle();
    $assert(str_contains($darkPage->body, '<html lang="pt-BR" data-theme="dark">'), 'tema escuro da sessão renderizado antes do CSS');

    $_COOKIE['newdoc-theme'] = 'light';
    $sessionPriority = $app->handle();
    $assert(str_contains($sessionPriority->body, '<html lang="pt-BR" data-theme="dark">'), 'preferência da sessão prevalece sobre cookie divergente');

    unset($_SESSION['preferences']['theme']);
    $_COOKIE['newdoc-theme'] = 'dark';
    $cookieFallback = $app->handle();
    $assert(str_contains($cookieFallback->body, '<html lang="pt-BR" data-theme="dark">'), 'cookie restaura tema escuro quando sessão não tem preferência');
    unset($_COOKIE['newdoc-theme']);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/preferencias/tema';
    $_POST = ['_csrf' => 'csrf-invalido', 'theme' => 'light'];
    $invalidCsrf = $app->handle();
    $assert($invalidCsrf->status === 419 && str_contains($invalidCsrf->body, 'csrf_invalid'), 'endpoint rejeita CSRF inválido com JSON');
    $_POST = ['_csrf' => $csrf, 'theme' => 'blue'];
    $invalidTheme = $app->handle();
    $assert($invalidTheme->status === 422 && str_contains($invalidTheme->body, 'invalid_theme'), 'endpoint rejeita tema fora da lista permitida');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/configuracoes';
    $_POST = [];
    $assert(!str_contains($response->body, 'settings-chevron') && !str_contains($response->body, 'data-sidebar-settings-toggle')
        && !str_contains($response->body, 'id="sidebar-settings"'), 'submenu removido da barra lateral');

    $assert(!str_contains($response->body, 'href="/usuarios"'), 'técnico não vê gestão de usuários');
    $_SESSION = ['user' => ['id' => 2, 'name' => 'Administrador fictício', 'role' => 'admin']];
    $adminResponse = $app->handle();
    $assert($adminResponse->status === 200 && str_contains($adminResponse->body, 'href="/usuarios"'), 'administrador vê o acesso à gestão de usuários');
    unset($_SESSION['user']);
    $anonymous = $app->handle();
    $assert($anonymous->status === 303 && ($anonymous->headers['Location'] ?? '') === '/login', 'rota protegida para usuário anônimo');
    echo "OK: rota de configurações, estado ativo da navegação e opções da barra lateral.\n";
} finally {
    $_SESSION = $previousSession;
    $_SERVER = $previousServer;
    $_COOKIE = $previousCookie;
    $_POST = [];
}
