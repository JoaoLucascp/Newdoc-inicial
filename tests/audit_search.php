<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

foreach (['Config', 'Auth', 'Audit', 'Flash', 'Response', 'View', 'Csrf', 'CredentialCipher', 'MigrationRunner', 'RouteGuard'] as $class) {
    $file = dirname(__DIR__) . '/app/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
}
require_once dirname(__DIR__) . '/app/Controllers/AuditController.php';
require_once dirname(__DIR__) . '/app/Controllers/CompanyController.php';

use NewDoc\Audit;
use NewDoc\Controllers\AuditController;
use NewDoc\Controllers\CompanyController;
use NewDoc\RouteGuard;

$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Falha busca da auditoria: ' . $label);
    }
};
$at = '2026-01-01 00:00:00';
$previousSession = $_SESSION ?? [];
$previousGet = $_GET ?? [];
try {
    $_SESSION = ['user' => ['id' => 1, 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql', '003_newbot_schema.sql', '004_newbot_management.sql', '008_audit_access_denied.sql'] as $migration) {
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/' . $migration));
        $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')->execute([$migration, $at]);
    }
    $pdo->exec("INSERT INTO users (id, name, email, password_hash, role, created_at, updated_at) VALUES (1, 'Teste', 'teste@example.invalid', 'hash-ficticio', 'technician', '$at', '$at'), (2, 'Maria Souza', 'maria@example.invalid', 'hash-ficticio', 'technician', '$at', '$at')");
    $pdo->exec("INSERT INTO companies (id, name, created_at, updated_at) VALUES (1, 'Newtel Soluções', '$at', '$at'), (2, 'Outra Empresa', '$at', '$at'), (3, 'Cem%Por_Cento', '$at', '$at')");
    $pdo->exec('CREATE TABLE newvoz_lines (id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, status TEXT NOT NULL)');
    for ($i = 1; $i <= 3; $i++) {
        Audit::record(
            $pdo,
            'alteracao',
            'newbot_channels',
            $i,
            'channel_name',
            1,
            false,
            $i === 1 ? 'Canal antigo' : null,
            $i === 1 ? 'Canal novo' : null
        );
    }
    Audit::record($pdo, 'consulta', 'newbot_instances', null, null, 3);
    Audit::record($pdo, 'login', 'users', 1, 'authentication_succeeded');
    $_SESSION['user']['id'] = 2;
    for ($i = 1; $i <= 2; $i++) {
        Audit::record($pdo, 'criacao', 'newsic_trunks', $i, 'record', 2);
    }
    Audit::record($pdo, 'alteracao', 'newbot_integrations', 1, 'password', 1, false, 'senha antiga', 'senha nova');
    $_SESSION['user']['id'] = 1;
    $pdo->exec("UPDATE audit_logs SET created_at = '2026-01-01 12:00:00' WHERE id BETWEEN 1 AND 4");
    $pdo->exec("UPDATE audit_logs SET created_at = '2026-01-02 00:00:00' WHERE id BETWEEN 5 AND 8");

    $controller = new AuditController($pdo);
    $page = static function (array $query) use ($controller): string {
        $_GET = $query;

        return $controller->index()->body;
    };
    $total = static fn (string $html): ?int => preg_match('#<strong>(\d+)</strong> eventos registrados#', $html, $match) === 1 ? (int) $match[1] : null;
    $search = static fn (string $text): ?int => $total($page(['q' => $text]));

    $html = $page([]);
    $assert($total($html) === 8, 'sem busca lista todos os eventos');
    $assert(
        substr_count($html, '<input type="search"') === 1
        && str_contains($html, 'name="user_id"')
        && str_contains($html, 'name="company_id"')
        && str_contains($html, 'name="table_name"')
        && str_contains($html, 'name="action"')
        && str_contains($html, 'name="date_from"')
        && str_contains($html, 'name="date_to"'),
        'filtros estruturados por usuário, empresa, tabela, ação e período'
    );
    $assert(str_contains($html, 'Alteração') && str_contains($html, 'Criação') && !str_contains($html, 'Alteracao'), 'rótulos de ação com acento');

    $assert($search('Newtel') === 4, 'empresa');
    $assert($search('newtel') === 4, 'empresa ignora maiúsculas ASCII');
    $assert($search('Newtel Soluções') === 4, 'nome completo da empresa em duas palavras');
    $assert($search('Maria') === 3 && $search('souza') === 3, 'usuário');
    $assert($search('authentication_succeeded') === 1, 'valor da coluna Campo');
    $assert($search('channel_name') === 3, 'campo comum');
    $assert($search('password') === 0, 'nome de campo sensível não é pesquisável');
    $sensitiveValues = $pdo->query("SELECT old_value, new_value, sensitive_field FROM audit_logs WHERE table_name = 'newbot_integrations'")->fetch();
    $assert(
        $sensitiveValues['old_value'] === null
        && $sensitiveValues['new_value'] === null
        && (int) $sensitiveValues['sensitive_field'] === 1,
        'Audit força a ocultação de campos sensíveis mesmo sem flag explícita'
    );
    $assert($search('sensível') === 1 && $search('sensivel') === 1, 'rótulo de campo sensível');
    $assert($search('alteração') === 4 && $search('alteracao') === 4 && $search('ALTERAÇÃO') === 4, 'ação com e sem acento');
    $assert($search('criação') === 2, 'ação criação');
    $assert($search('login') === 1, 'ação login');
    $assert($search('newsic_trunks #2') === 1, 'registro com tabela e número');
    $assert($search('#1') === 4, 'número do registro');

    $assert($search('maria alteração') === 1, 'palavras combinadas em colunas diferentes');
    $assert($search('maria newtel') === 1, 'usuário e empresa');
    $assert($search('newtel criação') === 0, 'palavras sem evento em comum');


    $assert($total($page(['user_id' => '2'])) === 3, 'filtro independente por usuário');
    $assert($total($page(['company_id' => '1'])) === 4, 'filtro independente por empresa');
    $assert($total($page(['table_name' => 'newbot_channels'])) === 3, 'filtro independente por tabela');
    $assert($total($page(['action' => 'alteracao'])) === 4, 'filtro independente por ação');
    $assert($total($page(['date_from' => '2026-01-02'])) === 4, 'data inicial inclusiva');
    $assert($total($page(['date_to' => '2026-01-01'])) === 4, 'data final inclusiva');
    $assert($total($page(['date_from' => '2026-01-01', 'date_to' => '2026-01-02'])) === 8, 'intervalo de datas inclusivo');
    $assert($total($page(['user_id' => '2', 'company_id' => '1', 'action' => 'alteracao'])) === 1, 'combinação de filtros independentes');
    $assert($total($page(['table_name' => 'audit_logs; DROP TABLE users'])) === 8, 'nome de tabela inválido é ignorado');
    $assert($total($page(['date_from' => '2026-02-31'])) === 8, 'data inválida é ignorada');
    $assert($total($page(['user_id' => ['2']])) === 8, 'ID em formato inválido é ignorado');

    $html = $page(['company_id' => '1']);
    $assert(str_contains($html, 'Campo sensível alterado') && !str_contains($html, 'password'), 'campo sensível é rotulado sem revelar seu nome');
    $assert(!str_contains($html, 'old_value') && !str_contains($html, 'new_value'), 'nomes internos dos campos de log não são renderizados');
    $assert(str_contains($html, 'Canal antigo') && str_contains($html, 'Canal novo'), 'valores de campos não sensíveis são exibidos');

    $assert(RouteGuard::requirement('POST', '/auditoria/1/excluir') === ['audit', ['view']]
        && RouteGuard::requirement('DELETE', '/auditoria/1') === ['audit', ['view']],
        'rotas sob auditoria exigem permissão de visualização');
    $auditMethods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(AuditController::class))->getMethods(ReflectionMethod::IS_PUBLIC)
    );
    $assert(!in_array('update', $auditMethods, true) && !in_array('delete', $auditMethods, true), 'controller não oferece edição ou exclusão de logs');

    $html = $page(['q' => 'EmpresaInexistente']);
    $assert($total($html) === 0 && str_contains($html, 'Nenhum evento encontrado') && str_contains($html, 'corresponde à busca'), 'texto inexistente mostra lista vazia');

    $assert($search('%') === 1, 'percentual é literal');
    $assert($search('Cem_Por') === 0, 'sublinhado é literal');
    $assert($search('Por_Cento') === 1, 'sublinhado literal encontra o nome correto');
    $assert($total($page(['q' => ['x']])) === 8, 'parâmetro em formato inválido é ignorado');
    $assert($search('   ') === 8, 'espaços não filtram');

    for ($i = 1; $i <= 30; $i++) {
        Audit::record($pdo, 'alteracao', 'newbot_channels', 100 + $i, 'notes', 1);
    }
    $html = $page(['q' => 'Newtel']);
    $assert($total($html) === 34 && str_contains($html, 'Página 1 de 2') && str_contains($html, 'q=Newtel'), 'paginação preserva a busca');

    $_SESSION['user']['role'] = 'viewer';
    $assert($controller->index()->status === 403, 'viewer não acessa a auditoria');

    $legacySensitive = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, action, table_name, record_id, field_name, old_value, new_value,
             sensitive_field, company_id, created_at)
         VALUES (1, \'alteracao\', \'legacy_integrations\', 9, \'api_token\',
                 \'LEGACY_SECRET_OLD\', \'LEGACY_SECRET_NEW\', 0, 1, \'2099-12-30 10:00:00\')'
    );
    $legacySensitive->execute();
    $_SESSION['user']['role'] = 'technician';
    $assert($search('api_token') === 0, 'campo sensível legado não pode ser pesquisado');
    $legacyAuditHtml = $page(['company_id' => '1']);
    $assert(
        !str_contains($legacyAuditHtml, 'LEGACY_SECRET_OLD')
        && !str_contains($legacyAuditHtml, 'LEGACY_SECRET_NEW')
        && !str_contains($legacyAuditHtml, 'api_token')
        && str_contains($legacyAuditHtml, 'Campo sensível alterado'),
        'listagem geral oculta valores e nomes de campos sensíveis legados'
    );

    $_SESSION['user']['role'] = 'technician';
    $pdo->exec("UPDATE audit_logs SET created_at = '2099-12-31 23:59:59' WHERE id = 8");
    $pdo->exec("UPDATE audit_logs SET created_at = '2100-01-01 00:00:00' WHERE id = 1");
    $auditCountBeforeCompanyView = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs WHERE company_id = 1')->fetchColumn();
    $companyResponse = (new CompanyController($pdo))->show(1);
    $auditCountAfterCompanyView = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs WHERE company_id = 1')->fetchColumn();
    $assert(
        $companyResponse->status === 200
        && str_contains($companyResponse->body, 'Ver auditoria')
        && !str_contains($companyResponse->body, 'Histórico de alterações')
        && !str_contains($companyResponse->body, 'Campo sensível alterado')
        && !str_contains($companyResponse->body, 'Canal antigo')
        && !str_contains($companyResponse->body, 'Canal novo')
        && !str_contains($companyResponse->body, 'old_value')
        && !str_contains($companyResponse->body, 'new_value')
        && !str_contains($companyResponse->body, 'LEGACY_SECRET_OLD')
        && !str_contains($companyResponse->body, 'LEGACY_SECRET_NEW'),
        'ficha da empresa remove histórico visual e mantém o acesso separado à auditoria'
    );
    $assert(
        $auditCountAfterCompanyView === $auditCountBeforeCompanyView + 1,
        'consulta da ficha continua registrando evento de auditoria no backend'
    );
    $_SESSION['user']['role'] = 'viewer';
    $viewerCompany = (new CompanyController($pdo))->show(1);
    $assert(
        !str_contains($viewerCompany->body, 'Histórico de alterações')
        && !str_contains($viewerCompany->body, 'Ver auditoria'),
        'usuário sem permissão de auditoria não visualiza o acesso à auditoria na ficha'
    );

    echo "OK: filtros por usuário, empresa, tabela, ação e período; histórico por empresa; proteção de campos sensíveis; acesso somente leitura e paginação.\n";
} finally {
    $_SESSION = $previousSession;
    $_GET = $previousGet;
}