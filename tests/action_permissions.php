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
    $as = static function (array $grants) use ($csrf): void {
        $matrix = Permissions::emptyMatrix();
        foreach ($grants as $module => $actions) {
            foreach ($actions as $action) {
                $matrix[$module][$action] = true;
            }
        }
        $_SESSION = [
            'user' => [
                'id' => 1, 'name' => 'Usuário de teste', 'email' => 'acoes@example.invalid', 'role' => 'technician',
                'permissions' => $matrix, 'can_reveal_secrets' => false,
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
    $assert(str_contains($page, 'data-extension-batch-open disabled hidden'), 'Editar oculta o cadastro em lote');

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
    foreach (['/newsic/1/dados' => $editExtension, '/newbot/1/dados' => $editChannel] as $uri => $payload) {
        $assert($send('POST', $uri, $payload)->status === 403, 'somente visualizar não grava em ' . $uri);
    }
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'value="101"') && !str_contains($page, 'Dados técnicos restritos'), 'somente visualizar enxerga os ramais');
    $assert(str_contains($page, 'data-extension-toggle disabled hidden'), 'somente visualizar não tem Novo ramal');
    $assert(str_contains($page, 'data-extension-save disabled hidden') && str_contains($page, 'data-extension-delete-form hidden'), 'somente visualizar não tem Salvar nem Excluir');
    $assert(preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) === 1, 'somente visualizar não edita os campos');
    $assert(!str_contains($page, '/newsic/1/exportar'), 'somente visualizar não vê Exportar');
    $page = $send('GET', '/newbot/1')->body;
    $assert(str_contains($page, 'Canal editado') && !str_contains($page, 'Dados técnicos restritos'), 'somente visualizar enxerga os registros do Newbot');
    $assert(!str_contains($page, 'class="nbi-add"') && !str_contains($page, 'nbi-icon-edit') && !str_contains($page, '/dados/excluir'), 'somente visualizar não adiciona, edita nem exclui no Newbot');
    $as([]);
    $assert($send('GET', '/newsic/1')->status === 403 && $send('GET', '/newbot/1')->status === 403, 'sem Visualizar não há acesso aos módulos');
    $as(['newsic' => ['view'], 'newbot' => ['view']]);

    // 8. Usuário sem matriz mantém o comportamento anterior.
    $legacy();
    $assert($send('POST', '/newsic/1/dados', array_merge($newExtension, ['extension_number' => '301']))->status === 303, 'legado cria no Newsic');
    $assert($send('POST', '/newbot/1/dados', $newChannel)->status === 303, 'legado cria no Newbot');
    $assert($send('POST', '/newbot/1/dados', $editChannel)->status === 303, 'legado edita no Newbot');
    $page = $send('GET', '/newsic/1')->body;
    $assert(str_contains($page, 'data-extension-toggle aria-controls="extension-rows"') && preg_match('/id="extension-1-ip_address"[^>]*\sdisabled/', $page) !== 1, 'legado vê a tela completa do Newsic');

    // 8b. A CSP do projeto (style-src somente self) bloqueia style inline: ocultar só por hidden e CSS.
    $assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '[hidden]'), 'CSS global de hidden presente');
    foreach (['newsic/_record_grid.php', 'newsic/_extensions.php', 'newsic/_networks.php', 'newsic/show.php', 'newbot/show.php'] as $view) {
        $assert(!str_contains((string) file_get_contents(dirname(__DIR__) . '/resources/views/' . $view), 'style="display:none"'), 'sem style inline em ' . $view);
    }

    // 9. Auditoria das negações: sem valores e sem segredos.
    $total = (int) $scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado'");
    $assert($total >= 5, 'há registros de acesso negado');
    $assert((int) $scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'acesso_negado' AND (old_value IS NOT NULL OR new_value IS NOT NULL)") === 0, 'negações não guardam valores');
    $dump = json_encode($pdo->query('SELECT * FROM audit_logs')->fetchAll(), JSON_UNESCAPED_UNICODE) ?: '';
    $assert(!str_contains($dump, 'Segredo@123'), 'segredo enviado em requisição negada não vai para a auditoria');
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
fwrite(STDOUT, "OK: ações granulares de Newsic e Newbot (adicionar, editar e excluir), botões, campos e auditoria de negações.\n");
