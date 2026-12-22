<?php

declare(strict_types=1);

namespace NewDoc;

final class RouteGuard
{
    /**
     * [método, regex, tipo de acesso, módulo, ações aceitas].
     * Tipos: auth (qualquer usuário autenticado), admin ou permission.
     * A primeira regra que casar decide.
     */
    private const RULES = [
        // Rotas gerais da sessão.
        ['GET', '#^/$#', 'auth', '', []],
        ['POST', '#^/logout$#', 'auth', '', []],
        ['GET', '#^/configuracoes$#', 'auth', '', []],

        // Administração do sistema.
        ['GET', '#^/usuarios$#', 'admin', '', []],
        ['GET', '#^/usuarios/novo$#', 'admin', '', []],
        ['POST', '#^/usuarios$#', 'admin', '', []],
        ['GET', '#^/usuarios/[1-9][0-9]*/editar$#', 'admin', '', []],
        ['POST', '#^/usuarios/[1-9][0-9]*$#', 'admin', '', []],
        ['GET', '#^/usuarios/[1-9][0-9]*/senha$#', 'admin', '', []],
        ['POST', '#^/usuarios/[1-9][0-9]*/senha$#', 'admin', '', []],
        ['POST', '#^/usuarios/[1-9][0-9]*/status$#', 'admin', '', []],
        ['GET', '#^/configuracoes/dispositivos$#', 'admin', '', []],
        ['POST', '#^/configuracoes/dispositivos/[1-9][0-9]*/revogar$#', 'admin', '', []],
        ['GET', '#^/configuracoes/backup$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/agora$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/restaurar/listar$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/restaurar$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/pasta$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/programacao$#', 'admin', '', []],
        ['GET', '#^/configuracoes/backup/baixar/newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.sqlite$#', 'admin', '', []],
        ['POST', '#^/configuracoes/backup/excluir/newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.sqlite$#', 'admin', '', []],

        // Empresas.
        ['GET', '#^/empresas/[1-9][0-9]*/newsic/nova$#', 'permission', 'newsic', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newsic$#', 'permission', 'newsic', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newsic$#', 'permission', 'newsic', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newbot/nova$#', 'permission', 'newbot', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newbot$#', 'permission', 'newbot', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newbot$#', 'permission', 'newbot', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newvoz$#', 'permission', 'newvoz', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newvoz$#', 'permission', 'newvoz', ['add']],
        ['GET', '#^/empresas/nova$#', 'permission', 'companies', ['add']],
        ['POST', '#^/empresas$#', 'permission', 'companies', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/editar$#', 'permission', 'companies', ['edit']],
        ['POST', '#^/empresas/[1-9][0-9]*$#', 'permission', 'companies', ['edit']],
        ['GET', '#^/empresas(/[1-9][0-9]*)?$#', 'permission', 'companies', ['view']],

        // Newsic.
        ['GET', '#^/newsic$#', 'permission', 'newsic', ['view']],
        ['ANY', '#^/newsic/[1-9][0-9]*/exportar$#', 'permission', 'newsic', ['add', 'edit', 'delete']],
        ['ANY', '#^/newsic/[1-9][0-9]*/ramais/lote$#', 'permission', 'newsic', ['add']],
        ['ANY', '#^/newsic/[1-9][0-9]*/(ramais|troncos|direcionamentos|ura)/excluir$#', 'permission', 'newsic', ['delete']],
        ['POST', '#^/newsic/[1-9][0-9]*/dados$#', 'permission', 'newsic', ['add', 'edit']],
        ['GET', '#^/newsic/[1-9][0-9]*$#', 'permission', 'newsic', ['view']],
        ['POST', '#^/newsic/[1-9][0-9]*$#', 'permission', 'newsic', ['edit']],

        // Newbot.
        ['GET', '#^/newbot$#', 'permission', 'newbot', ['view']],
        ['POST', '#^/newbot/[1-9][0-9]*/dados/excluir$#', 'permission', 'newbot', ['delete']],
        ['POST', '#^/newbot/[1-9][0-9]*/dados$#', 'permission', 'newbot', ['add', 'edit']],
        ['GET', '#^/newbot/[1-9][0-9]*$#', 'permission', 'newbot', ['view']],
        ['POST', '#^/newbot/[1-9][0-9]*$#', 'permission', 'newbot', ['edit']],

        // Newvoz.
        ['GET', '#^/newvoz$#', 'permission', 'newvoz', ['view']],
        ['POST', '#^/newvoz/[1-9][0-9]*/excluir$#', 'permission', 'newvoz', ['delete']],
        ['POST', '#^/newvoz/[1-9][0-9]*$#', 'permission', 'newvoz', ['edit']],

        // Revelação de credenciais: o tipo determina o módulo de autorização.
        ['POST', '#^/credenciais/newsic_(web|ssh|extension|network)/[1-9][0-9]*/revelar$#', 'permission', 'newsic', ['view']],
        ['POST', '#^/credenciais/newbot_(administrator|integration)/[1-9][0-9]*/revelar$#', 'permission', 'newbot', ['view']],

        // Documentos.
        ['POST', '#^/documentos/excluir$#', 'permission', 'documents', ['delete']],
        ['GET', '#^/documentos/novo$#', 'permission', 'documents', ['add']],
        ['POST', '#^/documentos$#', 'permission', 'documents', ['add']],
        ['GET', '#^/documentos/[1-9][0-9]*/abrir$#', 'permission', 'documents', ['view']],
        ['GET', '#^/documentos/[1-9][0-9]*/baixar$#', 'permission', 'documents', ['view']],
        ['POST', '#^/documentos/[1-9][0-9]*/aplicativo$#', 'permission', 'documents', ['view']],
        ['POST', '#^/documentos/[1-9][0-9]*/status$#', 'permission', 'documents', ['edit']],
        ['GET', '#^/documentos$#', 'permission', 'documents', ['view']],

        // Auditoria.
        ['GET', '#^/auditoria$#', 'permission', 'audit', ['view']],
    ];

    /** @return array{0: string, 1: list<string>}|null módulo e ações aceitas; null significa rota não mapeada */
    public static function requirement(string $method, string $path): ?array
    {
        foreach (self::RULES as [$ruleMethod, $pattern, $access, $module, $actions]) {
            if (($ruleMethod === 'ANY' || $ruleMethod === $method) && preg_match($pattern, $path) === 1) {
                return [$access === 'permission' ? $module : '@' . $access, $actions];
            }
        }

        return null;
    }

    public static function allows(string $method, string $path): bool
    {
        foreach (self::RULES as [$ruleMethod, $pattern, $access, $module, $actions]) {
            if ($ruleMethod !== 'ANY' && $ruleMethod !== $method) {
                continue;
            }
            if (preg_match($pattern, $path) !== 1) {
                continue;
            }

            if ($access === 'auth') {
                return Auth::user() !== null;
            }
            if ($access === 'admin') {
                return Auth::isAdmin();
            }
            foreach ($actions as $action) {
                if (Auth::can($module, $action)) {
                    return true;
                }
            }

            return false;
        }

        // Rota não mapeada nunca recebe autorização implícita.
        return false;
    }
}
