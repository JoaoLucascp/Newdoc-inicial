<?php

declare(strict_types=1);

namespace NewDoc;

final class RouteGuard
{
    /** [método|ANY, regex, módulo, ações aceitas (qualquer uma)] — a primeira regra que casar decide. */
    private const RULES = [
        ['GET', '#^/empresas/[1-9][0-9]*/newsic/nova$#', 'newsic', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newsic$#', 'newsic', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newsic$#', 'newsic', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newbot/nova$#', 'newbot', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/newbot$#', 'newbot', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newbot$#', 'newbot', ['add']],
        ['GET', '#^/empresas/nova$#', 'companies', ['add']],
        ['POST', '#^/empresas$#', 'companies', ['add']],
        ['GET', '#^/empresas/[1-9][0-9]*/editar$#', 'companies', ['edit']],
        ['POST', '#^/empresas/[1-9][0-9]*$#', 'companies', ['edit']],
        ['GET', '#^/empresas(/[1-9][0-9]*)?$#', 'companies', ['view']],
        ['GET', '#^/newsic$#', 'newsic', ['view']],
        ['ANY', '#^/newsic/[1-9][0-9]*/exportar$#', 'newsic', ['add', 'edit', 'delete']],
        ['ANY', '#^/newsic/[1-9][0-9]*/ramais/lote$#', 'newsic', ['add']],
        ['ANY', '#^/newsic/[1-9][0-9]*/(ramais|troncos|direcionamentos|ura)/excluir$#', 'newsic', ['delete']],
        ['POST', '#^/newsic/[1-9][0-9]*/dados$#', 'newsic', ['add', 'edit']],
        ['GET', '#^/newsic/[1-9][0-9]*$#', 'newsic', ['view']],
        ['POST', '#^/newsic/[1-9][0-9]*$#', 'newsic', ['edit']],
        ['GET', '#^/newbot$#', 'newbot', ['view']],
        ['POST', '#^/newbot/[1-9][0-9]*/dados/excluir$#', 'newbot', ['delete']],
        ['POST', '#^/newbot/[1-9][0-9]*/dados$#', 'newbot', ['add', 'edit']],
        ['GET', '#^/newbot/[1-9][0-9]*$#', 'newbot', ['view']],
        ['POST', '#^/newbot/[1-9][0-9]*$#', 'newbot', ['edit']],
        ['GET', '#^/newvoz$#', 'newvoz', ['view']],
        ['GET', '#^/empresas/[1-9][0-9]*/newvoz$#', 'newvoz', ['view']],
        ['POST', '#^/empresas/[1-9][0-9]*/newvoz$#', 'newvoz', ['add']],
        ['POST', '#^/newvoz/[1-9][0-9]*/excluir$#', 'newvoz', ['delete']],
        ['POST', '#^/newvoz/[1-9][0-9]*$#', 'newvoz', ['edit']],
        ['POST', '#^/credenciais/newsic_[a-z_]+/[1-9][0-9]*/revelar$#', 'newsic', ['view']],
        ['POST', '#^/credenciais/newbot_[a-z_]+/[1-9][0-9]*/revelar$#', 'newbot', ['view']],
        ['POST', '#^/documentos/excluir$#', 'documents', ['delete']],
        ['GET', '#^/documentos/novo$#', 'documents', ['add']],
        ['POST', '#^/documentos$#', 'documents', ['add']],
        ['GET', '#^/documentos/[1-9][0-9]*/abrir$#', 'documents', ['view']],
        ['GET', '#^/documentos/[1-9][0-9]*/baixar$#', 'documents', ['view']],
        ['POST', '#^/documentos/[1-9][0-9]*/aplicativo$#', 'documents', ['view']],
        ['POST', '#^/documentos/[1-9][0-9]*/status$#', 'documents', ['edit']],
        ['GET', '#^/documentos$#', 'documents', ['view']],
        // Auditoria é somente leitura: qualquer rota sob /auditoria exige view e não há handlers de escrita.
        ['ANY', '#^/auditoria(?:/.*)?$#', 'audit', ['view']],
    ];

    /** @return array{0: string, 1: list<string>}|null módulo e ações aceitas pela primeira regra que casa */
    public static function requirement(string $method, string $path): ?array
    {
        foreach (self::RULES as [$ruleMethod, $pattern, $module, $actions]) {
            if (($ruleMethod === 'ANY' || $ruleMethod === $method) && preg_match($pattern, $path) === 1) {
                return [$module, $actions];
            }
        }

        return null;
    }

    public static function allows(string $method, string $path): bool
    {
        foreach (self::RULES as [$ruleMethod, $pattern, $module, $actions]) {
            if ($ruleMethod !== 'ANY' && $ruleMethod !== $method) {
                continue;
            }
            if (preg_match($pattern, $path) !== 1) {
                continue;
            }
            foreach ($actions as $action) {
                if (Auth::can($module, $action)) {
                    return true;
                }
            }

            return false;
        }

        return true; // nenhuma regra casa, então não há restrição
    }
}
