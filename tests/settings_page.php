<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha página de configurações: ' . $label);
    }
};
$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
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
}
