<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\Audit;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;
use NewDoc\Response;

function runUserManagementSuite(): void
{
    $assert = static function (bool $condition, string $label): void {
        if (!$condition) {
            throw new RuntimeException('Falha gestão de usuários: ' . $label);
        }
    };

    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $app = new Application($pdo);
    $now = date('Y-m-d H:i:s');
    $csrf = 'token-de-teste-' . bin2hex(random_bytes(8));

    $scalar = static function (string $sql, array $params = []) use ($pdo): mixed {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchColumn();
    };
    $seed = static function (string $name, string $email, string $role, int $active) use ($pdo, $now): int {
        $statement = $pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role, active, created_at, updated_at)
             VALUES (:name, :email, :hash, :role, :active, :now, :now2)'
        );
        $statement->execute([
            'name' => $name, 'email' => $email, 'hash' => password_hash('Inicial1', PASSWORD_DEFAULT),
            'role' => $role, 'active' => $active, 'now' => $now, 'now2' => $now,
        ]);

        return (int) $pdo->lastInsertId();
    };
    $login = static function (int $id, string $role) use ($csrf): void {
        $_SESSION = [
            'user' => ['id' => $id, 'name' => 'Sessão de teste', 'email' => 'sessao@newtel.test', 'role' => $role],
            '_csrf' => $csrf,
        ];
    };
    $asMatrix = static function (int $id, string $role, array $grants, bool $reveal = false) use ($csrf): void {
        $matrix = Permissions::emptyMatrix();
        foreach ($grants as $module => $actions) {
            foreach ($actions as $action) {
                $matrix[$module][$action] = true;
            }
        }
        $_SESSION = [
            'user' => [
                'id' => $id, 'name' => 'Sessão de teste', 'email' => 'sessao@newtel.test', 'role' => $role,
                'permissions' => $matrix, 'can_reveal_secrets' => $reveal,
            ],
            '_csrf' => $csrf,
        ];
    };
    $synced = static function (int $id) use ($csrf): void {
        $_SESSION = [
            'user' => ['id' => $id, 'name' => 'x', 'email' => 'x@newtel.test', 'role' => 'viewer', 'synced' => true],
            '_csrf' => $csrf,
        ];
    };
    $send = static function (string $method, string $uri, array $post = [], array $get = []) use ($app, $csrf): Response {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_GET = $get;
        $_POST = $method === 'POST' ? $post + ['_csrf' => $csrf] : [];

        return $app->handle();
    };
    $auditCount = static function (int $recordId, string $field, string $action = 'alteracao') use ($scalar): int {
        return (int) $scalar(
            "SELECT COUNT(*) FROM audit_logs WHERE table_name = 'users' AND record_id = :id AND field_name = :field AND action = :action",
            ['id' => $recordId, 'field' => $field, 'action' => $action]
        );
    };

    $adminId = $seed('Admin Principal', 'admin@newtel.test', 'admin', 1);
    $secondAdminId = $seed('Admin Reserva', 'reserva@newtel.test', 'admin', 1);
    $technicianId = $seed('Técnico Teste', 'tecnico@newtel.test', 'technician', 1);
    $viewerId = $seed('Consulta Teste', 'consulta@newtel.test', 'viewer', 1);

    // 1. Técnico e consulta não acessam nem veem a gestão de usuários.
    foreach (['technician' => $technicianId, 'viewer' => $viewerId] as $role => $id) {
        $login($id, $role);
        foreach ([['GET', '/usuarios'], ['GET', '/usuarios/novo'], ['GET', '/usuarios/' . $viewerId . '/editar'], ['GET', '/usuarios/' . $viewerId . '/senha']] as [$method, $uri]) {
            $assert($send($method, $uri)->status === 403, $role . ' bloqueado em ' . $method . ' ' . $uri);
        }
        $assert($send('POST', '/usuarios', [
            'name' => 'Intruso', 'email' => 'intruso@newtel.test', 'role' => 'admin',
            'password' => 'Abc123', 'password_confirmation' => 'Abc123',
        ])->status === 403, $role . ' não cria usuário');
        $assert($send('POST', '/usuarios/' . $adminId . '/status')->status === 403, $role . ' não altera status');
        $assert($send('POST', '/usuarios/' . $adminId . '/senha', ['password' => 'Hack12', 'password_confirmation' => 'Hack12'])->status === 403, $role . ' não redefine senha');
        $settings = $send('GET', '/configuracoes');
        $assert($settings->status === 200 && !str_contains($settings->body, 'href="/usuarios"'), $role . ' não vê o bloco de usuários');
    }
    $assert((int) $scalar("SELECT COUNT(*) FROM users WHERE email = 'intruso@newtel.test'") === 0, 'nenhum usuário criado sem permissão');
    $assert((int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $adminId]) === 1, 'status intacto sem permissão');

    // 2. Administrador vê o acesso em Configurações e a listagem completa.
    $login($adminId, 'admin');
    $settings = $send('GET', '/configuracoes');
    $assert($settings->status === 200 && str_contains($settings->body, 'href="/usuarios"') && str_contains($settings->body, '<h2>Usuários</h2>'), 'admin vê o card Usuários em Configurações');
    $assert(!str_contains($settings->body, 'Abrir gestão de usuários') && str_contains($settings->body, '>Configurações</a>'), 'botão do card com o novo texto');
    $list = $send('GET', '/usuarios');
    $assert($list->status === 200 && str_contains($list->body, '<h1>Usuários</h1>'), 'listagem renderizada com o novo título');
    $assert(str_contains($list->body, 'class="back-link" href="/configuracoes">← Voltar para configurações</a>'), 'link de retorno no padrão back-link');
    $assert(!str_contains($list->body, 'button button-secondary" href="/configuracoes"'), 'botão Configurações removido do cabeçalho');
    $assert(str_contains($list->body, 'href="/configuracoes" aria-current="page"'), 'Configurações marcada como ativa');
    $assert(str_contains($list->body, 'data-stat="total">4<') && str_contains($list->body, 'data-stat="active">4<')
        && str_contains($list->body, 'data-stat="inactive">0<') && str_contains($list->body, 'data-stat="admins">2<'), 'resumo de totais');
    $assert(str_contains($list->body, 'Novo usuário') && str_contains($list->body, 'name="q"')
        && str_contains($list->body, 'name="role"') && str_contains($list->body, 'name="status"'), 'botão principal, busca e filtros');
    $assert(str_contains($list->body, 'Nunca acessou'), 'usuário sem login mostra Nunca acessou');

    // 3. Busca e filtros.
    $found = $send('GET', '/usuarios', [], ['q' => 'tecnico@']);
    $assert(str_contains($found->body, 'tecnico@newtel.test') && !str_contains($found->body, 'consulta@newtel.test'), 'busca por e-mail');
    $found = $send('GET', '/usuarios', [], ['role' => 'viewer']);
    $assert(str_contains($found->body, 'consulta@newtel.test') && !str_contains($found->body, 'tecnico@newtel.test'), 'filtro por perfil');
    $found = $send('GET', '/usuarios', [], ['status' => 'inativo']);
    $assert(str_contains($found->body, 'Nenhum usuário encontrado'), 'filtro por status sem resultados');
    $found = $send('GET', '/usuarios', [], ['q' => '%']);
    $assert(str_contains($found->body, 'Nenhum usuário encontrado'), 'curinga % é tratado como texto literal');
    $found = $send('GET', '/usuarios', [], ['role' => 'root']);
    $assert(str_contains($found->body, 'tecnico@newtel.test') && str_contains($found->body, 'consulta@newtel.test'), 'perfil inválido é ignorado');

    $login($adminId, 'admin');
    Audit::record($pdo, 'login', 'users', $adminId, 'authentication_succeeded');
    $found = $send('GET', '/usuarios', [], ['q' => 'admin@newtel.test']);
    $assert(str_contains($found->body, 'admin@newtel.test') && !str_contains($found->body, 'Nunca acessou'), 'último acesso vem da auditoria de login');

    // 4. Migration: usuários existentes mantêm o comportamento anterior.
    $assert((int) $scalar('SELECT COUNT(*) FROM user_permissions') === 0, 'usuários criados após a migration não ganham linhas automáticas');
    $assert(Permissions::legacy('technician')['newsic']['delete'] === true && Permissions::legacy('viewer')['newsic']['add'] === false
        && Permissions::legacy('viewer')['audit']['view'] === false, 'matriz legada preserva o comportamento anterior');

    // 5. Formulários exibem a matriz, as predefinições e as opções extras.
    $form = $send('GET', '/usuarios/novo');
    $assert($form->status === 200 && str_contains($form->body, 'Permissões de acesso') && str_contains($form->body, 'data-permission-matrix')
        && str_contains($form->body, 'data-presets=') && str_contains($form->body, 'name="perm[companies][view]"')
        && str_contains($form->body, 'name="perm[documents][delete]"') && !str_contains($form->body, 'name="perm[audit][edit]"'), 'matriz de permissões no formulário de criação');
    $assert(str_contains($form->body, 'Pode visualizar senhas e credenciais sensíveis') && str_contains($form->body, 'Exigir alteração de senha no próximo login'), 'opções extras no formulário');
    $assert(str_contains($form->body, 'src="/assets/users.js"'), 'script de predefinição carregado');
    $assert(str_contains($form->body, 'user-editor-banner') && str_contains($form->body, 'user-editor-avatar')
        && str_contains($form->body, 'role-viewer'), 'banner com avatar e badge do perfil na criação');
    $assert(str_contains($form->body, 'user-editor-grid') && substr_count($form->body, 'class="panel form-section') === 2,
        'formulário de criação organizado em dois cards responsivos');
    $assert(is_file(dirname(__DIR__) . '/public/assets/users.js') && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/users.js'), 'data-permission-matrix'), 'users.js contém a lógica da matriz');

    // 6. Criação com matriz e opções extras.
    $created = $send('POST', '/usuarios', [
        'name' => 'Maria Souza', 'email' => 'MARIA@Newtel.test', 'role' => 'technician',
        'password' => 'Abc@123', 'password_confirmation' => 'Abc@123',
        'perm' => ['companies' => ['view' => '1', 'edit' => '1'], 'newsic' => ['add' => '1'], 'audit' => ['view' => '1', 'edit' => '1']],
        'can_reveal_secrets' => '1', 'must_change_password' => '1',
    ]);
    $assert($created->status === 303 && ($created->headers['Location'] ?? '') === '/usuarios', 'criação redireciona');
    $mariaId = (int) $scalar('SELECT id FROM users WHERE email = :email', ['email' => 'maria@newtel.test']);
    $assert($mariaId > 0 && (string) $scalar('SELECT role FROM users WHERE id = :id', ['id' => $mariaId]) === 'technician', 'usuário criado com e-mail normalizado e perfil');
    $mariaHash = (string) $scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $mariaId]);
    $assert($mariaHash !== 'Abc@123' && password_verify('Abc@123', $mariaHash), 'senha armazenada como hash');
    $matrix = Permissions::load($pdo, $mariaId);
    $assert($matrix !== null && $matrix['companies'] === ['view' => true, 'add' => false, 'edit' => true, 'delete' => false], 'permissões de Empresas gravadas');
    $assert($matrix['newsic']['add'] === true && $matrix['newsic']['view'] === true, 'adicionar exige visualizar (view forçado no servidor)');
    $assert($matrix['audit'] === ['view' => true, 'add' => false, 'edit' => false, 'delete' => false], 'Auditoria só aceita visualizar');
    $assert($matrix['documents'] === ['view' => false, 'add' => false, 'edit' => false, 'delete' => false], 'módulos não marcados ficam sem acesso');
    $assert((int) $scalar('SELECT can_reveal_secrets FROM users WHERE id = :id', ['id' => $mariaId]) === 1
        && (int) $scalar('SELECT must_change_password FROM users WHERE id = :id', ['id' => $mariaId]) === 1, 'opções extras gravadas');
    $assert($auditCount($mariaId, 'user', 'criacao') === 1 && $auditCount($mariaId, 'permissions', 'criacao') === 1
        && $auditCount($mariaId, 'can_reveal_secrets', 'criacao') === 1 && $auditCount($mariaId, 'must_change_password', 'criacao') === 1, 'criação e permissões auditadas');
    $assert(is_string($_SESSION['_flash_success'] ?? null), 'mensagem de sucesso na sessão');

    $invalid = [
        'confirmação divergente' => ['email' => 'novo1@newtel.test', 'password' => 'Abc@123', 'password_confirmation' => 'Abc@124', 'text' => 'A confirmação da senha não confere.'],
        'senha longa demais' => ['email' => 'novo2@newtel.test', 'password' => 'SenhaMuitoLonga1', 'password_confirmation' => 'SenhaMuitoLonga1', 'text' => 'entre 6 e 12 caracteres'],
        'e-mail duplicado' => ['email' => 'TECNICO@newtel.test', 'password' => 'Abc@123', 'password_confirmation' => 'Abc@123', 'text' => 'já está cadastrado'],
        'e-mail inválido' => ['email' => 'sem-arroba', 'password' => 'Abc@123', 'password_confirmation' => 'Abc@123', 'text' => 'e-mail válido'],
    ];
    foreach ($invalid as $label => $case) {
        $response = $send('POST', '/usuarios', [
            'name' => 'Pessoa Inválida', 'email' => $case['email'], 'role' => 'viewer',
            'password' => $case['password'], 'password_confirmation' => $case['password_confirmation'],
            'perm' => ['documents' => ['view' => '1', 'delete' => '1']],
        ]);
        $assert($response->status === 422 && str_contains($response->body, $case['text']), 'rejeita ' . $label);
        $assert(!str_contains($response->body, $case['password']), 'não devolve a senha no HTML (' . $label . ')');
        $assert(str_contains($response->body, 'name="perm[documents][delete]" value="1"') && preg_match('/name="perm\[documents\]\[delete\]"[^>]*checked/', $response->body) === 1, 'matriz preservada após erro (' . $label . ')');
    }
    $response = $send('POST', '/usuarios', [
        'name' => '<b>x</b> Nome', 'email' => 'x', 'role' => 'root',
        'password' => 'Abc@123', 'password_confirmation' => 'Abc@123',
    ]);
    $assert($response->status === 422 && str_contains($response->body, 'Selecione um perfil válido.')
        && str_contains($response->body, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($response->body, '<b>x</b>'), 'perfil inválido e escape de HTML');
    $assert((int) $scalar("SELECT COUNT(*) FROM users WHERE email IN ('novo1@newtel.test','novo2@newtel.test','sem-arroba')") === 0, 'entradas inválidas não criam usuários');

    // 7. Edição de perfil, status e permissões.
    $edit = $send('GET', '/usuarios/' . $viewerId . '/editar');
    $assert($edit->status === 200 && str_contains($edit->body, 'Consulta Teste') && str_contains($edit->body, 'data-permission-matrix'), 'tela de edição com matriz');
    $assert(preg_match('/name="perm\[newsic\]\[view\]"[^>]*checked/', $edit->body) === 1 && preg_match('/name="perm\[newsic\]\[add\]"[^>]*checked/', $edit->body) !== 1, 'edição de usuário legado exibe a matriz do comportamento anterior');
    $updated = $send('POST', '/usuarios/' . $viewerId, [
        'name' => 'Consulta Promovido', 'email' => 'consulta@newtel.test', 'role' => 'technician', 'active' => '1',
        'perm' => ['companies' => ['view' => '1'], 'newsic' => ['view' => '1', 'edit' => '1'], 'newbot' => ['view' => '1'], 'newvoz' => ['view' => '1'], 'documents' => ['view' => '1']],
    ]);
    $assert($updated->status === 303, 'edição redireciona');
    $assert((string) $scalar('SELECT role FROM users WHERE id = :id', ['id' => $viewerId]) === 'technician', 'perfil alterado');
    $assert($auditCount($viewerId, 'name') === 1 && $auditCount($viewerId, 'role') === 1 && $auditCount($viewerId, 'email') === 0 && $auditCount($viewerId, 'active') === 0, 'auditoria apenas dos campos alterados');
    $assert($auditCount($viewerId, 'permissions:newsic') === 1 && $auditCount($viewerId, 'permissions:companies') === 0, 'auditoria apenas dos módulos com permissão alterada');
    $assert((int) $scalar('SELECT COUNT(*) FROM user_permissions WHERE user_id = :id', ['id' => $viewerId]) === 6, 'matriz completa persistida na primeira edição');
    $again = $send('POST', '/usuarios/' . $viewerId, [
        'name' => 'Consulta Promovido', 'email' => 'consulta@newtel.test', 'role' => 'technician', 'active' => '1',
        'perm' => ['companies' => ['view' => '1'], 'newsic' => ['view' => '1', 'edit' => '1'], 'newbot' => ['view' => '1'], 'newvoz' => ['view' => '1'], 'documents' => ['view' => '1']],
    ]);
    $assert($again->status === 303 && $auditCount($viewerId, 'permissions:newsic') === 1, 'salvar sem mudanças não gera auditoria');
    $conflict = $send('POST', '/usuarios/' . $viewerId, ['name' => 'Consulta Promovido', 'email' => 'admin@newtel.test', 'role' => 'technician', 'active' => '1']);
    $assert($conflict->status === 422 && str_contains($conflict->body, 'já está cadastrado'), 'e-mail em uso por outro usuário');
    $assert((int) $scalar("SELECT can_edit FROM user_permissions WHERE user_id = :id AND module = 'newsic'", ['id' => $viewerId]) === 1, 'edição inválida não altera permissões');

    // 8. Ativar/desativar e regras de autoproteção.
    $self = $send('POST', '/usuarios/' . $adminId . '/status');
    $assert($self->status === 422 && str_contains($self->body, 'próprio usuário') && (int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $adminId]) === 1, 'não desativa a si mesmo');
    $self = $send('POST', '/usuarios/' . $adminId, ['name' => 'Admin Principal', 'email' => 'admin@newtel.test', 'role' => 'admin', 'active' => '0']);
    $assert($self->status === 422 && (int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $adminId]) === 1, 'edição não desativa o próprio usuário');
    $selfEdit = $send('GET', '/usuarios/' . $adminId . '/editar');
    $assert(str_contains($selfEdit->body, 'name="active" value="1"') && str_contains($selfEdit->body, 'disabled'), 'tela de edição própria trava a situação');

    $off = $send('POST', '/usuarios/' . $secondAdminId . '/status');
    $assert($off->status === 303 && (int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $secondAdminId]) === 0 && $auditCount($secondAdminId, 'active') === 1, 'desativa outro administrador com auditoria');
    $last = $send('POST', '/usuarios/' . $adminId, ['name' => 'Admin Principal', 'email' => 'admin@newtel.test', 'role' => 'viewer', 'active' => '1']);
    $assert($last->status === 422 && str_contains($last->body, 'último administrador ativo')
        && (string) $scalar('SELECT role FROM users WHERE id = :id', ['id' => $adminId]) === 'admin', 'último administrador ativo não é rebaixado');
    $on = $send('POST', '/usuarios/' . $secondAdminId . '/status');
    $assert($on->status === 303 && (int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $secondAdminId]) === 1, 'reativa usuário');

    $renamed = $send('POST', '/usuarios/' . $adminId, ['name' => 'Admin Principal Novo', 'email' => 'admin@newtel.test', 'role' => 'admin', 'active' => '1']);
    $assert($renamed->status === 303 && ($_SESSION['user']['name'] ?? '') === 'Admin Principal Novo', 'sessão acompanha a edição do próprio usuário');

    $login($secondAdminId, 'admin');
    $demote = $send('POST', '/usuarios/' . $secondAdminId, ['name' => 'Admin Reserva', 'email' => 'reserva@newtel.test', 'role' => 'technician', 'active' => '1']);
    $assert($demote->status === 303 && ($demote->headers['Location'] ?? '') === '/configuracoes' && ($_SESSION['user']['role'] ?? '') === 'technician', 'rebaixamento próprio permitido com outro admin ativo');
    $assert($send('GET', '/usuarios')->status === 403, 'após rebaixado perde acesso à gestão');
    $login($adminId, 'admin');

    // 9. Redefinição de senha.
    $form = $send('GET', '/usuarios/' . $mariaId . '/senha');
    $assert($form->status === 200 && str_contains($form->body, 'data-password-input') && str_contains($form->body, 'name="must_change_password"'), 'tela de redefinição com indicador de força e opção de troca');
    $reset = $send('POST', '/usuarios/' . $mariaId . '/senha', ['password' => 'Nova@456', 'password_confirmation' => 'Nova@456']);
    $newHash = (string) $scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $mariaId]);
    $assert($reset->status === 303 && password_verify('Nova@456', $newHash) && !password_verify('Abc@123', $newHash), 'senha redefinida');
    $assert((int) $scalar('SELECT must_change_password FROM users WHERE id = :id', ['id' => $mariaId]) === 0 && $auditCount($mariaId, 'must_change_password') === 1, 'sem a opção marcada, a troca obrigatória é desligada e auditada');
    $passwordAudit = $pdo->prepare("SELECT sensitive_field, old_value, new_value FROM audit_logs WHERE table_name = 'users' AND record_id = :id AND field_name = 'password'");
    $passwordAudit->execute(['id' => $mariaId]);
    $row = $passwordAudit->fetch();
    $assert(is_array($row) && (int) $row['sensitive_field'] === 1 && $row['old_value'] === null && $row['new_value'] === null, 'auditoria sensível da senha sem valores');
    $passwordAudit = null;
    foreach ([['Nova@999', 'Nova@998'], ['Zq9', 'Zq9'], ['SenhaMuitoLonga1', 'SenhaMuitoLonga1']] as [$password, $confirmation]) {
        $bad = $send('POST', '/usuarios/' . $mariaId . '/senha', ['password' => $password, 'password_confirmation' => $confirmation]);
        $assert($bad->status === 422 && !str_contains($bad->body, $password), 'senha inválida rejeitada sem eco');
    }
    $assert((string) $scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $mariaId]) === $newHash, 'hash preservado após tentativas inválidas');

    // 10. Permissões granulares nas rotas e nos botões.
    $techId = $technicianId;
    $asMatrix($techId, 'technician', ['companies' => ['view']]);
    $page = $send('GET', '/empresas');
    $assert($page->status === 200 && !str_contains($page->body, 'href="/empresas/nova"') && !str_contains($page->body, 'href="/auditoria"'), 'somente visualizar: sem botão Nova empresa e sem Auditoria no menu');
    foreach ([['GET', '/empresas/nova'], ['GET', '/empresas/1/editar'], ['GET', '/auditoria'], ['GET', '/newsic'], ['GET', '/newbot'], ['GET', '/documentos'], ['GET', '/documentos/novo']] as [$method, $uri]) {
        $assert($send($method, $uri)->status === 403, 'matriz bloqueia ' . $method . ' ' . $uri . ' mesmo para técnico');
    }
    $assert($send('POST', '/empresas', ['name' => 'Empresa X'])->status === 403 && $send('POST', '/empresas/1', ['name' => 'Empresa X'])->status === 403, 'matriz bloqueia criação e edição de empresas');
    $asMatrix($techId, 'technician', ['companies' => ['view', 'add'], 'audit' => ['view']]);
    $page = $send('GET', '/empresas');
    $assert($page->status === 200 && str_contains($page->body, 'href="/empresas/nova"') && str_contains($page->body, 'href="/auditoria"'), 'adicionar libera o botão e a Auditoria libera o menu');
    $assert($send('GET', '/empresas/nova')->status === 200 && $send('GET', '/auditoria')->status === 200, 'rotas liberadas pela matriz');
    $assert($send('GET', '/empresas/1/editar')->status === 403, 'sem Editar a rota de edição continua bloqueada');
    $asMatrix($viewerId, 'viewer', ['companies' => ['view', 'add']]);
    $assert($send('GET', '/empresas/nova')->status === 200, 'matriz pode conceder escrita a um perfil Consulta');
    $asMatrix($techId, 'technician', ['newsic' => ['view', 'add', 'edit']]);
    $assert($send('POST', '/newsic/1/ramais/excluir', [])->status === 403 && $send('POST', '/newsic/1/troncos/excluir', [])->status === 403, 'sem Excluir as rotas de exclusão do Newsic são bloqueadas');
    $assert($send('POST', '/newbot/1/dados/excluir', [])->status === 403, 'sem acesso ao Newbot a exclusão é bloqueada');

    // 11. Revelar senhas depende da opção do usuário.
    $asMatrix($techId, 'technician', ['newsic' => ['view']], false);
    $assert($send('POST', '/credenciais/newsic_web/1/revelar')->status === 403, 'sem a opção, revelar senha é negado');
    $asMatrix($techId, 'technician', ['newsic' => ['view']], true);
    $assert($send('POST', '/credenciais/newsic_web/1/revelar')->status === 404, 'com a opção, o pedido chega ao controlador (credencial inexistente)');
    $asMatrix($techId, 'technician', ['companies' => ['view']], true);
    $assert($send('POST', '/credenciais/newsic_web/1/revelar')->status === 403, 'sem acesso ao módulo, revelar senha é negado mesmo com a opção');

    // 12. Troca obrigatória de senha, revogação e desativação refletidas sem novo login.
    $login($adminId, 'admin');
    $temp = $send('POST', '/usuarios', [
        'name' => 'Pedro Temp', 'email' => 'pedro@newtel.test', 'role' => 'viewer',
        'password' => 'Temp@123', 'password_confirmation' => 'Temp@123',
        'perm' => ['companies' => ['view' => '1']], 'must_change_password' => '1',
    ]);
    $assert($temp->status === 303, 'usuário com senha temporária criado');
    $pedroId = (int) $scalar("SELECT id FROM users WHERE email = 'pedro@newtel.test'");
    $synced($pedroId);
    $redirect = $send('GET', '/empresas');
    $assert($redirect->status === 303 && ($redirect->headers['Location'] ?? '') === '/senha', 'troca obrigatória redireciona para /senha');
    $form = $send('GET', '/senha');
    $assert($form->status === 200 && str_contains($form->body, 'Alterar senha') && str_contains($form->body, 'name="current_password"'), 'tela de alteração de senha');
    $assert($send('POST', '/senha', ['current_password' => 'Errada1', 'password' => 'Final@456', 'password_confirmation' => 'Final@456'])->status === 422, 'senha atual errada é recusada');
    $assert($send('POST', '/senha', ['current_password' => 'Temp@123', 'password' => 'Temp@123', 'password_confirmation' => 'Temp@123'])->status === 422, 'nova senha igual à atual é recusada');
    $assert($send('POST', '/senha', ['current_password' => 'Temp@123', 'password' => 'Final@456', 'password_confirmation' => 'Final@457'])->status === 422, 'confirmação divergente é recusada');
    $changed = $send('POST', '/senha', ['current_password' => 'Temp@123', 'password' => 'Final@456', 'password_confirmation' => 'Final@456']);
    $assert($changed->status === 303 && ($changed->headers['Location'] ?? '') === '/', 'senha alterada redireciona');
    $assert((int) $scalar('SELECT must_change_password FROM users WHERE id = :id', ['id' => $pedroId]) === 0
        && password_verify('Final@456', (string) $scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $pedroId])), 'hash novo gravado e troca obrigatória encerrada');
    $assert($send('GET', '/empresas')->status === 200, 'após a troca o acesso é liberado');

    Permissions::save($pdo, $pedroId, Permissions::emptyMatrix());
    $assert($send('GET', '/empresas')->status === 403, 'revogação de permissão vale na próxima requisição');
    $pdo->prepare('UPDATE users SET active = 0 WHERE id = :id')->execute(['id' => $pedroId]);
    $gone = $send('GET', '/empresas');
    $assert($gone->status === 303 && ($gone->headers['Location'] ?? '') === '/login', 'usuário desativado é desconectado na próxima requisição');

    // 13. Registros inexistentes e CSRF.
    $login($adminId, 'admin');
    $assert($send('GET', '/usuarios/9999/editar')->status === 404 && $send('GET', '/usuarios/9999/senha')->status === 404
        && $send('POST', '/usuarios/9999/status')->status === 404, 'usuário inexistente retorna 404');
    foreach ([[], ['_csrf' => 'errado']] as $post) {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/usuarios/' . $mariaId . '/status';
        $_GET = [];
        $_POST = $post;
        $assert($app->handle()->status === 419, 'CSRF ausente ou inválido é recusado');
    }
    $assert((int) $scalar('SELECT active FROM users WHERE id = :id', ['id' => $mariaId]) === 1, 'status intacto após CSRF inválido');

    // 14. Nenhuma senha em texto puro no banco ou na auditoria.
    $dump = json_encode($pdo->query('SELECT * FROM audit_logs')->fetchAll(), JSON_UNESCAPED_UNICODE) ?: '';
    foreach (['Abc@123', 'Nova@456', 'Inicial1', 'Hack12', 'Temp@123', 'Final@456', 'Errada1'] as $secret) {
        $assert(!str_contains($dump, $secret), 'auditoria não contém senhas');
    }
    $assert((int) $scalar('SELECT COUNT(*) FROM audit_logs WHERE sensitive_field = 1 AND (old_value IS NOT NULL OR new_value IS NOT NULL)') === 0, 'campos sensíveis sem valores');
    $assert((int) $scalar("SELECT COUNT(*) FROM users WHERE password_hash NOT LIKE '$%'") === 0, 'todos os hashes usam password_hash');

    echo "OK: usuários em Configurações, matriz de permissões por módulo, predefinições, revelar senhas, troca obrigatória, revogação sem novo login, autoproteção, CSRF e auditoria sem senhas.\n";
}

$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-users-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
}
$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();

try {
    runUserManagementSuite();
} finally {
    Database::resetConnection();
    gc_collect_cycles();
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    if (is_dir($temporaryDirectory)) {
        @rmdir($temporaryDirectory);
    }
    $_SESSION = $previousSession;
    $_SERVER = $previousServer;
}
