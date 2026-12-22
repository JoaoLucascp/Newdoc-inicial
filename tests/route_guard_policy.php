<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Permissions;
use NewDoc\RouteGuard;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha na política de rotas: ' . $label);
    }
};

$_SESSION = ['user' => ['id' => 1, 'role' => 'viewer', 'permissions' => Permissions::emptyMatrix()]];
$assert(RouteGuard::allows('GET', '/'), 'Dashboard exige autenticação');
$assert(RouteGuard::allows('POST', '/logout'), 'logout exige autenticação');
$assert(RouteGuard::allows('GET', '/configuracoes'), 'configurações gerais exigem autenticação');
$assert(!RouteGuard::allows('GET', '/usuarios'), 'gestão de usuários exige administrador');
$assert(!RouteGuard::allows('GET', '/configuracoes/backup'), 'backup exige administrador');
$assert(!RouteGuard::allows('GET', '/configuracoes/dispositivos'), 'dispositivos exige administrador');

$_SESSION['user']['role'] = 'admin';
$assert(RouteGuard::allows('GET', '/usuarios'), 'administrador acessa usuários');
$assert(RouteGuard::allows('POST', '/configuracoes/backup/agora'), 'administrador cria backup');
$assert(RouteGuard::allows('POST', '/configuracoes/dispositivos/4/revogar'), 'administrador revoga dispositivo');

$_SESSION['user']['role'] = 'technician';
foreach ([
    'companies' => ['view'],
    'newsic' => ['view', 'add'],
    'newbot' => ['view'],
    'newvoz' => ['view'],
    'documents' => ['view'],
    'audit' => ['view'],
] as $module => $actions) {
    foreach ($actions as $action) {
        $_SESSION['user']['permissions'][$module][$action] = true;
    }
}
$allowed = [
    ['GET', '/empresas'], ['GET', '/empresas/1'], ['GET', '/newsic'], ['GET', '/newsic/1'],
    ['GET', '/empresas/1/newsic'], ['GET', '/newbot'], ['GET', '/newbot/1'],
    ['GET', '/empresas/1/newbot'], ['GET', '/newvoz'], ['GET', '/empresas/1/newvoz'],
    ['GET', '/documentos'], ['GET', '/documentos/1/abrir'], ['GET', '/documentos/1/baixar'],
    ['POST', '/documentos/1/aplicativo'], ['GET', '/auditoria'],
];
foreach ($allowed as [$method, $path]) {
    $assert(RouteGuard::allows($method, $path), 'permissão libera ' . $method . ' ' . $path);
}
$denied = [
    ['GET', '/empresas/nova'], ['POST', '/empresas'], ['GET', '/empresas/1/editar'],
    ['POST', '/empresas/1'], ['POST', '/newsic/1/dados'], ['POST', '/newsic/1'],
    ['POST', '/newbot/1/dados'], ['POST', '/newvoz/1'], ['POST', '/newvoz/1/excluir'],
    ['POST', '/documentos'], ['POST', '/documentos/1/status'], ['POST', '/documentos/excluir'],
];
foreach ($denied as [$method, $path]) {
    $assert(!RouteGuard::allows($method, $path), 'ação não concedida nega ' . $method . ' ' . $path);
}

$assert(RouteGuard::allows('POST', '/empresas/1/newsic'), 'criar Newsic exige add');
$assert(RouteGuard::allows('GET', '/empresas/1/newsic/nova'), 'formulário de criação Newsic exige add');
$assert(RouteGuard::allows('POST', '/newsic/1/dados'), 'dados Newsic aceitam add ou edit');
$assert(!RouteGuard::allows('POST', '/credenciais/newsic_extension/3/revelar'), 'revelar exige view do Newsic');
$_SESSION['user']['permissions']['newsic']['view'] = true;
$assert(RouteGuard::allows('POST', '/credenciais/newsic_extension/3/revelar'), 'view libera endpoint de revelação Newsic');
$assert(!RouteGuard::allows('POST', '/credenciais/newbot_administrator/3/revelar'), 'revelação Newbot exige view Newbot');

$assert(RouteGuard::requirement('GET', '/rota-inexistente') === null, 'rota desconhecida não tem regra');
$assert(!RouteGuard::allows('GET', '/rota-inexistente'), 'rota desconhecida é negada pelo guard');
$assert(RouteGuard::requirement('DELETE', '/empresas') === null, 'método não mapeado não tem regra');
$assert(!RouteGuard::allows('DELETE', '/empresas'), 'método não mapeado é negado');
$_SESSION = [];
$assert(!RouteGuard::allows('GET', '/'), 'sem sessão, rota geral é negada');

echo "OK: RouteGuard aplica autenticação, administrador, permissões granulares e negação por padrão.\n";
