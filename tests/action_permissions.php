<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\Permissions;
use NewDoc\Response;

function runActionPermissionsBody(): void
{
    $assert = static function (bool $condition, string $label): void {
        if (!$condition) {
            throw new RuntimeException('Falha em ações granulares: ' . $label);
        }
    };

    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $app = new Application($pdo);
    $csrf = 'token-de-teste-' . bin2hex(random_bytes(8));
    $now = '2026-01-01 00:00:00';

    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Usuário de teste','acoes@example.invalid','hash-ficticio','technician','$now','$now')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa teste','$now','$now')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor A','ativo','$now','$now')");
    $pdo->exec("INSERT INTO newsic_extensions (id,newsic_instance_id,extension_number,status,created_at,updated_at) VALUES (1,1,'101','ativo','$now','$now')");
    $pdo->exec("INSERT INTO newbot_instances (id,company_id,instance_name,status,created_at,updated_at) VALUES (1,1,'Bot A','ativo','$now','$now')");
    $pdo->exec("INSERT INTO newbot_channels (id,newbot_instance_id,channel_name,status,created_at,updated_at) VALUES (1,1,'Canal A','ativo','$now','$now'),(2,1,'Canal B','ativo','$now','$now')");

    $scalar = static function (string $sql, array $params = []) use ($pdo): mixed {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchColumn();
    };
    $as = static function (array $grants, bool $reveal = false) use ($csrf): void {
        $matrix = Permissions::emptyMatrix();
        foreach ($grants as $module => $actions) {
            foreach ($actions as $action) {
                $matrix[$module][$action] = true;
            }
        }
        $_SESSION = [
            'user' => [
                'id' => 1, 'name' => 'Usuário de teste', 'email' => 'acoes@example.invalid', 'role' => 'technician',
                'permissions' => $matrix, 'can_reveal_secrets' => $reveal,
            ],
            '_csrf' => $csrf,
        ];
    };
    $legacy = static function () use ($csrf): void {
        $_SESSION = [
            'user' => ['id' => 1, 'name' => 'Usuário de teste', 'email' => 'acoes@example.invalid', 'role' => 'technician'],
            '_csrf' => $csrf,
        ];
    };
    $send = static function (string $method, string $uri, array $post = [], bool $json = false) use ($app, $csrf): Response {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        unset($_SERVER['HTTP_ACCEPT']);
        if ($json) {
            $_SERVER['HTTP_ACCEPT'] = 'application/json';
        }
        $_GET = [];
        $_POST = $method === 'POST' ? $post + ['_csrf' => $csrf] : [];

        return $app->handle();
    };
    $denials = static function (string $table, string $field, ?int $recordId = null) use ($scalar): int {
        if ($recordId === null) {
            return (int) $scalar(
                "SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado' AND table_name = :t AND field_name = :f",
                ['t' => $table, 'f' => $field]
            );
        }

        return (int) $scalar(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado' AND table_name = :t AND field_name = :f AND record_id = :r",
            ['t' => $table, 'f' => $field, 'r' => $recordId]
        );
    };
    $extensions = static fn (): int => (int) $scalar('SELECT COUNT(*) FROM newsic_extensions');
    $channels = static fn (): int => (int) $scalar('SELECT COUNT(*) FROM newbot_channels');

    $newExtension = ['section' => 'extensions', 'record_id' => '', 'extension_number' => '201', 'status' => 'ativo'];
    $editExtension = ['section' => 'extensions', 'record_id' => '1', 'extension_number' => '101', 'status' => 'ativo', 'notes' => 'editado'];
    $forgedExtension = $editExtension + ['registration_password' => 'Segredo@123'];
    $newChannel = ['section' => 'channels', 'record_id' => '', 'channel_name' => 'Canal novo'];
    $editChannel = ['section' => 'channels', 'record_id' => '1', 'channel_name' => 'Canal editado'];

    // 1. Newsic com Adicionar: cria, mas não edita por requisição forjada.
    $as(['newsic' => ['view', 'add']]);
    $assert($send('POST', '/newsic/1/dados', $newExtension)->status === 303 && $extensions() === 2, 'Adicionar cria ramal');
    $forged = $send('POST', '/newsic/1/dados', $forgedExtension);
    $assert($forged->status === 403, 'Adicionar não edita ramal existente');
    $assert($scalar('SELECT notes FROM newsic_extensions WHERE id = 1') === null, 'ramal intacto após tentativa de edição');
    $assert($denials('newsic_extensions', 'newsic:edit', 1) === 1, 'tentativa de edição negada fica na auditoria');
    $assert($send('POST', '/newsic/1/ramais/excluir', ['action' => 'preview', 'ids' => ['1']], true)->status === 403, 'Adicionar não exclui ramais');
    $assert($denials('access_control', 'newsic:delete') === 1, 'exclusão negada fica na auditoria');
    $assert($send('POST', '/newsic/1', ['server_name' => 'X'])->status === 403, 'Adicionar não altera a instância');

    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'data-extension-toggle aria-controls="extension-rows"'), 'Adicionar mantém o botão Novo ramal');
    $assert(preg_match('/data-extension-delete-form hidden/', $page) === 1, 'Adicionar oculta o formulário de exclusão');
    $assert(preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) === 1, 'Adicionar desabilita os campos de ramais existentes');

    // 2. Newsic com Editar: altera, mas não cria.
    $as(['newsic' => ['view', 'edit']]);
    $before = $extensions();
    $assert($send('POST', '/newsic/1/dados', $newExtension)->status === 403 && $extensions() === $before, 'Editar não cria ramal');
    $assert($denials('newsic_extensions', 'newsic:add') === 1, 'tentativa de criação negada fica na auditoria');
    $assert($send('POST', '/newsic/1/dados', $editExtension)->status === 303, 'Editar altera ramal');
    $assert($scalar('SELECT notes FROM newsic_extensions WHERE id = 1') === 'editado', 'alteração gravada');
    $assert($send('POST', '/empresas/1/newsic', ['server_name' => 'Novo'])->status === 403, 'Editar não cria instância');
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'data-extension-toggle disabled hidden'), 'Editar oculta o botão Novo ramal');
    $assert(preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) !== 1, 'Editar mantém campos habilitados');

    // 3. Newsic com Excluir: só a exclusão passa.
    $as(['newsic' => ['view', 'delete']]);
    $assert($send('POST', '/newsic/1/ramais/excluir', ['action' => 'preview', 'ids' => ['1']], true)->status !== 403, 'Excluir alcança a rotina de exclusão');
    $assert($send('POST', '/newsic/1/dados', $editExtension)->status === 403 && $send('POST', '/newsic/1/dados', $newExtension)->status === 403, 'Excluir não cria nem edita');
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'data-extension-save disabled hidden'), 'Excluir oculta o botão Salvar');
    $assert(str_contains($page, 'data-extension-delete-form action=') && str_contains($page, 'data-extension-select form="extension-delete-form"'), 'Excluir mantém seleção e exclusão');

    // 4. Newbot com Adicionar.
    $as(['newbot' => ['view', 'add']]);
    $assert($send('POST', '/newbot/1/dados', $newChannel)->status === 303 && $channels() === 3, 'Adicionar cria registro no Newbot');
    $assert($send('POST', '/newbot/1/dados', $editChannel)->status === 403, 'Adicionar não edita registro do Newbot');
    $assert($scalar('SELECT channel_name FROM newbot_channels WHERE id = 1') === 'Canal A', 'registro do Newbot intacto');
    $assert($denials('newbot_channels', 'newbot:edit', 1) === 1, 'edição negada no Newbot fica na auditoria');
    $assert($send('POST', '/newbot/1/dados/excluir', ['section' => 'channels', 'record_id' => '2'])->status === 403, 'Adicionar não exclui no Newbot');
    $assert((int) $scalar('SELECT COUNT(*) FROM newbot_channels WHERE id = 2') === 1, 'registro continua após exclusão negada');
    $assert($denials('access_control', 'newbot:delete') === 1, 'exclusão negada no Newbot fica na auditoria');
    $page = $send('GET', '/newbot/1')->body;
    $assert(str_contains($page, 'class="nbi-add"'), 'Adicionar mantém o botão de adicionar do Newbot');
    $assert(!str_contains($page, 'nbi-icon-edit'), 'Adicionar não renderiza o botão de editar');
    $assert(!str_contains($page, '/dados/excluir'), 'Adicionar não renderiza o formulário de excluir');
    $assert(!str_contains($page, 'id="nbi-instance-form"'), 'Adicionar não edita os dados da instância Newbot');

    // 5. Newbot com Editar.
    $as(['newbot' => ['view', 'edit']]);
    $before = $channels();
    $assert($send('POST', '/newbot/1/dados', $newChannel)->status === 403 && $channels() === $before, 'Editar não cria registro no Newbot');
    $assert($send('POST', '/newbot/1/dados', $editChannel)->status === 303, 'Editar altera registro do Newbot');
    $assert($scalar('SELECT channel_name FROM newbot_channels WHERE id = 1') === 'Canal editado', 'alteração do Newbot gravada');
    $page = $send('GET', '/newbot/1')->body;
    $assert(!str_contains($page, 'class="nbi-add"') && str_contains($page, 'id="nbi-instance-form"'), 'Editar oculta adicionar e mantém o formulário da instância');
    $assert(str_contains($page, 'nbi-icon-edit" type="button" data-dialog-open'), 'Editar mantém o botão de editar');

    // 6. Newbot com Excluir.
    $as(['newbot' => ['view', 'delete']]);
    $assert($send('POST', '/newbot/1/dados', $newChannel)->status === 403 && $send('POST', '/newbot/1/dados', $editChannel)->status === 403, 'Excluir não cria nem edita no Newbot');
    $assert($send('POST', '/newbot/1/dados/excluir', ['section' => 'channels', 'record_id' => '2'])->status === 303, 'Excluir remove registro do Newbot');
    $assert((int) $scalar('SELECT COUNT(*) FROM newbot_channels WHERE id = 2') === 0, 'registro removido');

    // 7. Somente visualizar.
    $as(['newsic' => ['view'], 'newbot' => ['view']]);
    $assert($send('GET', '/newsic/1/exportar')->status === 404, 'rota antiga de exportação CSV/PDF Newsic removida');
    $assert($send('POST', '/newsic/1/ramais/lote')->status === 404, 'rota antiga de importação CSV de ramais removida');
    $assert($send('GET', '/empresas/1/planilha/modelo')->status === 403, 'sem companies:view não baixa modelo XLSX');
    $assert($send('POST', '/empresas/1/planilha/exportar', ['sections' => ['company']])->status === 403, 'sem companies:view não exporta XLSX');
    $assert($send('POST', '/empresas/1/planilha/importar', ['confirm_import' => '1', 'sections' => ['company']])->status === 403, 'sem companies:view não importa XLSX');
    foreach (['/newsic/1/dados' => $editExtension, '/newbot/1/dados' => $editChannel] as $uri => $payload) {
        $assert($send('POST', $uri, $payload)->status === 403, 'somente visualizar não grava em ' . $uri);
    }
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'value="101"') && !str_contains($page, 'Dados técnicos restritos'), 'somente visualizar enxerga os ramais');
    $assert(str_contains($page, 'data-extension-toggle disabled hidden'), 'somente visualizar não tem Novo ramal');
    $assert(str_contains($page, 'data-extension-save disabled hidden') && str_contains($page, 'data-extension-delete-form hidden'), 'somente visualizar não tem Salvar nem Excluir');
    $assert(preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) === 1, 'somente visualizar não edita os campos');
    $page = $send('GET', '/newbot/1')->body;
    $assert(str_contains($page, 'Canal editado') && !str_contains($page, 'Dados técnicos restritos'), 'somente visualizar enxerga os registros do Newbot');
    $assert(!str_contains($page, 'class="nbi-add"') && !str_contains($page, 'nbi-icon-edit') && !str_contains($page, '/dados/excluir'), 'somente visualizar não adiciona, edita nem exclui no Newbot');
    $as([]);
    $assert($send('GET', '/newsic/1')->status === 403 && $send('GET', '/newbot/1')->status === 403, 'sem Visualizar não há acesso aos módulos');

    $as(['companies' => ['view']]);
    $templateResponse = $send('GET', '/empresas/1/planilha/modelo');
    $assert(
        $templateResponse->status === 200
        && str_contains($templateResponse->headers['Content-Type'] ?? '', 'spreadsheetml.sheet')
        && str_starts_with($templateResponse->body, 'PK'),
        'companies:view pode baixar o modelo XLSX oficial'
    );
    $exportResponse = $send('POST', '/empresas/1/planilha/exportar', ['sections' => ['company']]);
    $assert(
        $exportResponse->status === 200
        && str_contains($exportResponse->headers['Content-Type'] ?? '', 'spreadsheetml.sheet'),
        'companies:view pode exportar somente a aba cadastral'
    );
    $companyPage = $send('GET', '/empresas/1')->body;
    $assert(
        str_contains($companyPage, 'data-company-dialog-open="export"')
        && !str_contains($companyPage, 'data-company-dialog-open="import"')
        && !str_contains($companyPage, 'Histórico de alterações'),
        'ficha exibe exportação permitida, oculta importação sem edição e remove o histórico visual'
    );
    $as(['companies' => ['view', 'edit']]);
    $companyPage = $send('GET', '/empresas/1')->body;
    $assert(
        str_contains($companyPage, 'data-company-dialog-open="import"')
        && str_contains($companyPage, 'Baixar modelo oficial')
        && str_contains($companyPage, 'Enviar arquivo local'),
        'companies:edit pode abrir o modal de importação'
    );
    $as(['newsic' => ['view'], 'newbot' => ['view']]);

    // 8. Usuário sem matriz mantém o comportamento anterior.
    $legacy();
    $assert($send('POST', '/newsic/1/dados', array_merge($newExtension, ['extension_number' => '301']))->status === 303, 'legado cria no Newsic');
    $assert($send('POST', '/newbot/1/dados', $newChannel)->status === 303, 'legado cria no Newbot');
    $assert($send('POST', '/newbot/1/dados', $editChannel)->status === 303, 'legado edita no Newbot');
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'data-extension-toggle aria-controls="extension-rows"') && preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) !== 1, 'legado vê a tela completa do Newsic');

    // 8a. Troncos, Direcionamentos e URA usam a mesma grade: as regras por ação valem para as três.
    $legacy();
    $assert($send('POST', '/newsic/1/dados', ['section' => 'trunks', 'record_id' => '', 'pilot_number' => '1000', 'trunk_type' => 'sip', 'receives_calls' => '1', 'channel_quantity' => '2', 'status' => 'ativo'])->status === 303, 'semente de tronco');
    $assert($send('POST', '/newsic/1/dados', ['section' => 'routings', 'record_id' => '', 'number' => '2001', 'name' => 'Recepção', 'forwarding' => 'nao', 'recording' => 'nao'])->status === 303, 'semente de direcionamento');
    $assert($send('POST', '/newsic/1/dados', ['section' => 'ura_options', 'record_id' => '', 'ura_type' => 'Principal', 'option' => '1'])->status === 303, 'semente de URA');
    $assert($send('POST', '/newsic/1/dados', ['section' => 'extensions', 'record_id' => '', 'extension_number' => '401', 'registration_password' => 'Reveal#456', 'status' => 'ativo'])->status === 303, 'semente de ramal com senha');
    $trunkId = (int) $scalar('SELECT id FROM newsic_trunks LIMIT 1');
    $routingId = (int) $scalar('SELECT id FROM newsic_routings LIMIT 1');
    $uraId = (int) $scalar('SELECT id FROM newsic_ura_options LIMIT 1');
    $secretExtensionId = (int) $scalar("SELECT id FROM newsic_extensions WHERE extension_number = '401'");
    $gridInputs = ['trunk-' . $trunkId . '-pilot_number', 'routing-' . $routingId . '-number', 'ura-' . $uraId . '-option'];
    $gridPage = static function (array $grants, bool $reveal = false) use ($as, $send): string {
        $as($grants, $reveal);

        return $send('GET', '/newsic/1')->body;
    };
    $hidden = static fn (string $page, string $attribute, string $suffix): int => substr_count($page, $attribute . $suffix);
    $disabledInputs = static function (string $page) use ($gridInputs): int {
        $count = 0;
        foreach ($gridInputs as $id) {
            $count += preg_match('/id="' . preg_quote($id, '/') . '"[^>]*\sdisabled/', $page) === 1 ? 1 : 0;
        }

        return $count;
    };
    // Perfil => [novo oculto, salvar oculto, excluir oculto, campos travados]
    $profiles = [
        'Adicionar' => [['view', 'add'], [false, false, true, 3]],
        'Editar' => [['view', 'edit'], [true, false, true, 0]],
        'Excluir' => [['view', 'delete'], [true, true, false, 3]],
        'Visualizar' => [['view'], [true, true, true, 3]],
    ];
    foreach ($profiles as $label => [$grants, [$newHidden, $saveHidden, $deleteHidden, $locked]]) {
        $page = $gridPage(['newsic' => $grants]);
        $assert($hidden($page, 'data-trunk-toggle', ' disabled hidden') === ($newHidden ? 1 : 0) && $hidden($page, 'data-grid-toggle', ' disabled hidden') === ($newHidden ? 2 : 0), $label . ': botão de novo registro nas três grades');
        $assert($hidden($page, 'data-trunk-save', ' disabled hidden') === ($saveHidden ? 1 : 0) && $hidden($page, 'data-grid-save', ' disabled hidden') === ($saveHidden ? 2 : 0), $label . ': botão Salvar nas três grades');
        $assert($hidden($page, 'data-trunk-delete-form', ' hidden') === ($deleteHidden ? 1 : 0) && $hidden($page, 'data-grid-delete-form', ' hidden') === ($deleteHidden ? 2 : 0), $label . ': exclusão nas três grades');
        $assert($disabledInputs($page) === $locked, $label . ': campos dos registros existentes');
    }

    $as(['newsic' => ['view', 'add']]);
    foreach (['troncos', 'direcionamentos', 'ura'] as $slug) {
        $assert($send('POST', '/newsic/1/' . $slug . '/excluir', ['action' => 'preview', 'ids' => ['1']], true)->status === 403, 'Adicionar não exclui em ' . $slug);
    }
    $assert($send('POST', '/newsic/1/dados', ['section' => 'trunks', 'record_id' => (string) $trunkId, 'pilot_number' => '1000', 'trunk_type' => 'sip', 'receives_calls' => '1', 'channel_quantity' => '3', 'status' => 'ativo'])->status === 403, 'Adicionar não edita tronco');
    $assert((int) $scalar('SELECT channel_quantity FROM newsic_trunks WHERE id = :id', ['id' => $trunkId]) === 2, 'tronco intacto após edição negada');
    $as(['newsic' => ['view', 'edit']]);
    $routings = (int) $scalar('SELECT COUNT(*) FROM newsic_routings');
    $assert($send('POST', '/newsic/1/dados', ['section' => 'routings', 'record_id' => '', 'number' => '2002', 'name' => 'Nova', 'forwarding' => 'nao', 'recording' => 'nao'])->status === 403, 'Editar não cria direcionamento');
    $assert((int) $scalar('SELECT COUNT(*) FROM newsic_routings') === $routings, 'nenhum direcionamento criado');
    $as(['newsic' => ['view', 'delete']]);
    foreach (['troncos', 'direcionamentos', 'ura'] as $slug) {
        $assert($send('POST', '/newsic/1/' . $slug . '/excluir', ['action' => 'preview', 'ids' => ['1']], true)->status !== 403, 'Excluir alcança a exclusão de ' . $slug);
    }

    // 8a-2. O ícone de revelar senha acompanha a opção de revelar, não a escrita.
    $assert(!str_contains($gridPage(['newsic' => ['view']], false), 'data-credential-toggle'), 'sem a opção de revelar não há ícone');
    $assert(str_contains($gridPage(['newsic' => ['view']], true), 'data-credential-toggle'), 'Visualizar com a opção de revelar mostra o ícone');
    $as(['newsic' => ['view']], false);
    $assert($send('POST', '/credenciais/newsic_extension/' . $secretExtensionId . '/revelar')->status === 403, 'sem a opção a revelação é negada');
    $as(['newsic' => ['view']], true);
    $revealed = $send('POST', '/credenciais/newsic_extension/' . $secretExtensionId . '/revelar');
    $assert($revealed->status === 200 && str_contains($revealed->body, 'Reveal#456'), 'com a opção, só Visualizar revela a senha');

    // 8a-3. Newbot em modo leitura: o ícone de revelar aparece com a opção de revelar.
    $legacy();
    $assert($send('POST', '/newbot/1/dados', ['section' => 'administrators', 'record_id' => '', 'name' => 'Admin', 'login' => 'admin', 'email' => 'admin@example.invalid', 'password' => 'BotReveal#789'])->status === 303, 'semente de administrador do Newbot');
    $botAdminId = (int) $scalar("SELECT id FROM newbot_administrators WHERE login = 'admin'");
    $botPage = static function (bool $reveal) use ($as, $send): string {
        $as(['newbot' => ['view']], $reveal);

        return $send('GET', '/newbot/1')->body;
    };
    $assert(!str_contains($botPage(false), 'data-credential-toggle'), 'Newbot sem a opção de revelar não mostra o ícone');
    $assert(str_contains($botPage(true), 'id="nbi-secret-administrators-' . $botAdminId . '"') && str_contains($botPage(true), 'data-credential-url="/credenciais/newbot_administrator/' . $botAdminId . '/revelar"'), 'Newbot em modo leitura tem o olho dentro do campo Senha da tabela');
    $assert(!str_contains($botPage(false), 'nbi-secret-') && str_contains($botPage(false), '••••••••'), 'Newbot sem a opção de revelar mantém a senha mascarada, sem olho');
    $assert(!str_contains($botPage(true), 'nbi-icon-edit') && !str_contains($botPage(true), 'class="nbi-add"'), 'o olho não libera editar nem adicionar');
    $as(['newbot' => ['view']], false);
    $assert($send('POST', '/credenciais/newbot_administrator/' . $botAdminId . '/revelar')->status === 403, 'Newbot sem a opção a revelação é negada');
    $as(['newbot' => ['view']], true);
    $botRevealed = $send('POST', '/credenciais/newbot_administrator/' . $botAdminId . '/revelar');
    $assert($botRevealed->status === 200 && str_contains($botRevealed->body, 'BotReveal#789'), 'Newbot com a opção revela a senha em modo leitura');

    $credentialJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
    $assert(
        str_contains($credentialJs, "field?.querySelector('input[type=\"password\"]')?.id")
        && !str_contains($credentialJs, "box.parentElement?.querySelector('input[type=\"password\"]')?.id"),
        'carregamento automático localiza o campo no contêiner .form-field'
    );

    // 8a-4. Administradores visualizam automaticamente mesmo com flag individual desligada.
    $adminMatrix = Permissions::emptyMatrix();
    $adminMatrix['newsic']['view'] = true;
    $adminMatrix['newbot']['view'] = true;
    $_SESSION = [
        'user' => [
            'id' => 1,
            'name' => 'Administrador',
            'email' => 'admin@example.invalid',
            'role' => 'admin',
            'permissions' => $adminMatrix,
            'can_reveal_secrets' => false,
        ],
        '_csrf' => $csrf,
    ];
    $adminNewsicPage = $send('GET', '/newsic/1')->body;
    $assert(
        str_contains($adminNewsicPage, 'data-credential-autoload="true')
        && !str_contains($adminNewsicPage, 'data-credential-toggle'),
        'administrador recebe carregamento automático de senha Newsic sem olho'
    );
    $adminNewsicSecret = $send('POST', '/credenciais/newsic_extension/' . $secretExtensionId . '/revelar');
    $assert($adminNewsicSecret->status === 200 && str_contains($adminNewsicSecret->body, 'Reveal#456'),
        'administrador consulta credencial Newsic mesmo com can_reveal_secrets desativada');

    $pdo->prepare(
        'INSERT INTO newbot_supervisors (newbot_instance_id, name, login, email, password_encrypted, created_at, updated_at)
         VALUES (1, :name, :login, :email, :password, :created_at, :updated_at)'
    )->execute([
        'name' => 'Supervisor de teste',
        'login' => 'supervisor.teste',
        'email' => 'supervisor@example.invalid',
        'password' => NewDoc\CredentialCipher::encrypt('Supervisor#321'),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $supervisorId = (int) $pdo->lastInsertId();
    $adminBotPage = $send('GET', '/newbot/1')->body;
    $assert(
        str_contains($adminBotPage, 'data-credential-autoload="true')
        && str_contains($adminBotPage, 'data-credential-url="/credenciais/newbot_supervisor/' . $supervisorId . '/revelar"')
        && !str_contains($adminBotPage, 'data-credential-toggle'),
        'administrador recebe carregamento automático da senha de supervisor Newbot'
    );
    $adminBotSecret = $send('POST', '/credenciais/newbot_supervisor/' . $supervisorId . '/revelar');
    $assert($adminBotSecret->status === 200 && str_contains($adminBotSecret->body, 'Supervisor#321'),
        'administrador consulta credencial de supervisor Newbot');

    // A opção individual não substitui a permissão de leitura do módulo.
    $as([], true);
    $assert($send('POST', '/credenciais/newsic_extension/' . $secretExtensionId . '/revelar')->status === 403,
        'não administrador sem newsic:view não consulta credencial mesmo com flag ativa');
    $assert($send('POST', '/credenciais/newbot_supervisor/' . $supervisorId . '/revelar')->status === 403,
        'não administrador sem newbot:view não consulta credencial mesmo com flag ativa');

    // 8b. A CSP do projeto (style-src somente self) bloqueia style inline: ocultar só por hidden e CSS.
    $assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '[hidden]'), 'CSS global de hidden presente');
    $assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/credentials.css'), '.nbi-secret-field'), 'CSS da largura do campo Senha do Newbot presente');
    foreach (['newsic/_record_grid.php', 'newsic/_extensions.php', 'newsic/_networks.php', 'newsic/show.php', 'newbot/show.php'] as $view) {
        $assert(!str_contains((string) file_get_contents(dirname(__DIR__) . '/resources/views/' . $view), 'style="display:none"'), 'sem style inline em ' . $view);
    }

    // 9. Auditoria das negações: sem valores e sem segredos.
    $total = (int) $scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado'");
    $assert($total >= 5, 'há registros de acesso negado');
    $assert((int) $scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado' AND (old_value IS NOT NULL OR new_value IS NOT NULL)") === 0, 'negações não guardam valores');
    $dump = json_encode($pdo->query('SELECT * FROM audit_logs')->fetchAll(), JSON_UNESCAPED_UNICODE) ?: '';
    $assert(!str_contains($dump, 'Segredo@123') && !str_contains($dump, 'Reveal#456'), 'segredos não vão para a auditoria');
}

function runActionPermissionsSuite(): void
{
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-actions-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700, true)) {
        throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
    }
    $databasePath = $directory . DIRECTORY_SEPARATOR . 'test.sqlite';
    putenv('DB_PATH=' . $databasePath);
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    Database::resetConnection();

    try {
        runActionPermissionsBody();
    } finally {
        Database::resetConnection();
        gc_collect_cycles();
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}

runActionPermissionsSuite();
fwrite(STDOUT, "OK: ações granulares, visualização de credenciais por administrador, permissão individual, escopo de módulo e auditoria.\n");
