<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

foreach (['Config', 'Auth', 'Audit', 'Flash', 'Response', 'View', 'Csrf', 'CredentialCipher', 'MigrationRunner'] as $class) {
    $file = dirname(__DIR__) . '/app/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
}
require_once dirname(__DIR__) . '/app/Controllers/NewbotController.php';

use NewDoc\Controllers\NewbotController;

$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Falha campos da instância Newbot: ' . $label);
    }
};
$at = '2026-01-01 00:00:00';
$previousSession = $_SESSION ?? [];
$previousPost = $_POST ?? [];
$previousKey = getenv('CREDENTIALS_KEY');
try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $_SESSION = ['user' => ['id' => 1, 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql', '003_newbot_schema.sql', '004_newbot_management.sql'] as $migration) {
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/' . $migration));
        $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')->execute([$migration, $at]);
    }
    $pdo->exec("INSERT INTO companies (id, name, created_at, updated_at) VALUES (1, 'Empresa', '$at', '$at')");
    $pdo->exec("INSERT INTO users (id, name, email, password_hash, role, created_at, updated_at) VALUES (1, 'Teste', 'teste@example.invalid', 'hash-ficticio', 'technician', '$at', '$at')");
    $pdo->exec("INSERT INTO newbot_instances (id, company_id, instance_name, status, created_at, updated_at) VALUES (1, 1, 'A', 'ativo', '$at', '$at'), (2, 1, 'B', 'inativo', '$at', '$at')");
    $pdo->exec("INSERT INTO newbot_channels (id, newbot_instance_id, channel_name, status, created_at, updated_at) VALUES (1, 1, 'Canal A', 'ativo', '$at', '$at')");
    $pdo->exec("INSERT INTO newbot_supervisors (id, newbot_instance_id, login, created_at, updated_at) VALUES (1, 1, 'sup-sem-nome', '$at', '$at')");
    $pdo->exec("INSERT INTO newbot_attendants (id, newbot_instance_id, name, notes, created_at, updated_at) VALUES (1, 1, 'Atendente legado', 'Observação que deve permanecer', '$at', '$at')");
    $legacyAttendantNotes = $pdo->query('SELECT notes FROM newbot_attendants WHERE id = 1')->fetchColumn();
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/019_newbot_attendant_password.sql'));
    $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')->execute(['019_newbot_attendant_password.sql', $at]);
    $assert($pdo->query('SELECT notes FROM newbot_attendants WHERE id = 1')->fetchColumn() === $legacyAttendantNotes, 'migration 019 preserva Observações existentes');
    $controller = new NewbotController($pdo);
    $assert(!method_exists($controller, 'edit'), 'tela antiga de edição removida do controller');
    $assert(!str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Application.php'), '/newbot/([1-9][0-9]*)/editar'), 'rota antiga /newbot/{id}/editar removida');
    $post = static fn (array $extra): array => $extra + [
        'instance_name' => 'Nova', 'status' => 'inativo', 'source_document_id' => '',
        'notes' => '', 'instance_code' => '', 'access_link' => '',
    ];
    $instance = static fn (int $id): array => $pdo->query('SELECT instance_code, access_link FROM newbot_instances WHERE id = ' . $id)->fetch();

    $_POST = $post(['instance_code' => 'newtel-comercial', 'access_link' => 'https://newbot.example.invalid/painel']);
    $assert($controller->store(1)->status === 303, 'criação com ID e link');
    $created = $pdo->query("SELECT instance_code, access_link FROM newbot_instances WHERE instance_name = 'Nova'")->fetch();
    $assert($created['instance_code'] === 'newtel-comercial' && $created['access_link'] === 'https://newbot.example.invalid/painel', 'campos persistidos na criação');

    $before = (int) $pdo->query('SELECT COUNT(*) FROM newbot_instances')->fetchColumn();
    foreach (['javascript:alert(1)', 'ftp://host.invalid/x', 'https://a b.invalid', 'newbot.invalid'] as $bad) {
        $_POST = $post(['access_link' => $bad]);
        $assert($controller->store(1)->status === 422, 'link recusado: ' . $bad);
    }
    $_POST = $post(['instance_code' => str_repeat('a', 161)]);
    $assert($controller->store(1)->status === 422, 'ID acima do limite');
    $_POST = $post(['access_link' => 'https://a.invalid/' . str_repeat('a', 500)]);
    $assert($controller->store(1)->status === 422, 'link acima do limite');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newbot_instances')->fetchColumn() === $before, 'nada gravado com entrada inválida');

    $_POST = $post(['instance_name' => 'A', 'status' => 'ativo', 'instance_code' => 'cod-a', 'access_link' => 'http://a.invalid']);
    $assert($controller->update(1)->status === 303, 'atualização');
    $row = $instance(1);
    $assert($row['instance_code'] === 'cod-a' && $row['access_link'] === 'http://a.invalid', 'campos persistidos na atualização');
    $fields = $pdo->query("SELECT field_name FROM audit_logs WHERE action = 'alteracao' AND table_name = 'newbot_instances' AND record_id = 1")->fetchAll(PDO::FETCH_COLUMN);
    $assert(in_array('instance_code', $fields, true) && in_array('access_link', $fields, true), 'auditoria dos campos novos');

    $_POST = $post(['instance_name' => 'A', 'status' => 'ativo', 'instance_code' => 'cod-a', 'access_link' => 'https://a.invalid/x"y']);
    $assert($controller->update(1)->status === 303, 'link com aspas aceito como texto');
    $html = $controller->show(1)->body;
    $assert(str_contains($html, 'cod-a'), 'ID exibido no detalhe');
    $assert(str_contains($html, 'a.invalid/x'), 'link exibido no detalhe');
    $assert(!str_contains($html, 'x"y'), 'aspas do link escapadas');
    $responsibleTitle = strpos($html, '>Responsável</h2>');
    $responsibleTableStart = $responsibleTitle === false ? false : strpos($html, '<table class="nbi-table">', $responsibleTitle);
    $responsibleTableEnd = $responsibleTableStart === false ? false : strpos($html, '</thead>', $responsibleTableStart);
    $responsibleHead = $responsibleTableStart === false || $responsibleTableEnd === false ? '' : substr($html, $responsibleTableStart, $responsibleTableEnd - $responsibleTableStart);
    $responsibleLabels = array_map(static fn (string $label): int|false => strpos($responsibleHead, '>' . $label . '</th>'), ['Nome', 'Contato', 'E-mail', 'Setor', 'Observação', 'Ações']);
    $sortedResponsibleLabels = $responsibleLabels;
    sort($sortedResponsibleLabels);
    $assert(!in_array(false, $responsibleLabels, true) && $responsibleLabels === $sortedResponsibleLabels, 'colunas do Responsável na ordem exata');
    $assert(!str_contains($html, '>Responsáveis</h2>'), 'título plural Responsáveis removido');
    $assert(substr_count($html, 'role="tab"') === 4 && str_contains($html, 'role="tablist"'), 'quatro abas acessíveis na gestão');
    $assert(str_contains($html, 'data-active-tab="overview"') && str_contains($html, 'id="nbi-panel-overview"'), 'visão geral ativa por padrão');
    $channelsPanel = strpos($html, 'id="nbi-panel-channels"');
    $teamPanel = strpos($html, 'id="nbi-panel-team"');
    $integrationsPanel = strpos($html, 'id="nbi-panel-integrations"');
    $channelsTitle = $channelsPanel === false ? false : strpos($html, 'Canais de Atendimento', $channelsPanel);
    $authenticationsTitle = $channelsPanel === false ? false : strpos($html, 'Autenticações', $channelsPanel);
    $administratorsTitle = $teamPanel === false ? false : strpos($html, 'Administrador', $teamPanel);
    $attendantsTitle = $teamPanel === false ? false : strpos($html, 'Atendente</h2>', $teamPanel);
    $integrationsTitle = $integrationsPanel === false ? false : strpos($html, 'Integrações', $integrationsPanel);
    $assert(
        $channelsPanel !== false && $teamPanel !== false && $integrationsPanel !== false
        && $channelsTitle !== false && $channelsTitle < $teamPanel
        && $authenticationsTitle !== false && $authenticationsTitle < $teamPanel
        && $administratorsTitle !== false && $administratorsTitle < $integrationsPanel
        && $attendantsTitle !== false && $attendantsTitle < $integrationsPanel
        && $integrationsTitle !== false,
        'seções agrupadas em suas abas'
    );
    $_POST = ['section' => 'channels', 'record_id' => '', 'activation_date' => 'data-inválida'];
    $invalidChannel = $controller->saveChild(1);
    $assert(
        $invalidChannel->status === 422
        && str_contains($invalidChannel->body, 'data-active-tab="channels"')
        && str_contains($invalidChannel->body, 'id="nbi-new-channels"') && str_contains($invalidChannel->body, 'data-open'),
        'erros de validação retornam para a aba correta com o diálogo aberto'
    );
    $assert(str_contains($html, '/newbot/1/dados/excluir') && str_contains($html, 'Excluir registro') && str_contains($html, 'nbi-icon-danger'), 'botão Excluir presente e em estilo de perigo');
    $assert(str_contains($html, 'sup-sem-nome') && !str_contains($html, 'Registro #'), 'rótulo do supervisor sem nome');

    $assert(!str_contains($html, 'onsubmit=') && str_contains($html, 'data-confirm='), 'confirmação sem script inline (CSP)');
    $_POST = $post(['instance_name' => 'A', 'status' => 'ativo', 'instance_code' => 'cod-a', 'access_link' => 'newbot.invalid']);
    $bad = $controller->update(1);
    $assert($bad->status === 422 && str_contains($bad->body, 'Informe um link iniciado') && str_contains($bad->body, 'nbi-instance-form'), 'erro de link permanece na página única');
    $assert(str_contains($html, 'nbi-title-icon') && !str_contains($html, '<span class="nb-tag">Newbot</span>'), 'ícones nos títulos e sem etiqueta Newbot');

    // A interface de administradores oculta os campos legados de supervisor,
    // mas a persistência continua preservando os valores existentes.
    $pdo->prepare(
        'INSERT INTO newbot_administrators (newbot_instance_id, login, name, email, supervisor_login, supervisor_email, notes, created_at, updated_at)
         VALUES (1, :login, :name, :email, :supervisor_login, :supervisor_email, :notes, :created, :updated)'
    )->execute([
        'login' => '  admin legado  ',
        'name' => 'Administrador',
        'email' => 'admin@example.invalid',
        'supervisor_login' => '  supervisor legado  ',
        'supervisor_email' => 'supervisor@example.invalid',
        'notes' => 'Nota atual',
        'created' => $at,
        'updated' => $at,
    ]);
    $adminId = (int) $pdo->lastInsertId();
    $adminHtml = $controller->show(1)->body;
    $assert(str_contains($adminHtml, '>Administrador</h2>'), 'seção usa título singular Administrador');
    $assert(!str_contains($adminHtml, '>Administradores</h2>'), 'título plural removido da seção da interface');
    $administratorTitlePosition = strpos($adminHtml, '>Administrador</h2>');
    $tableStart = $administratorTitlePosition === false ? false : strpos($adminHtml, '<table class="nbi-table">', $administratorTitlePosition);
    $tableEnd = $tableStart === false ? false : strpos($adminHtml, '</thead>', $tableStart);
    $tableHead = $tableStart === false || $tableEnd === false ? '' : substr($adminHtml, $tableStart, $tableEnd - $tableStart);
    $positions = array_map(static fn (string $label): int|false => strpos($tableHead, '>' . $label . '</th>'), ['Nome', 'Login', 'Senha', 'E-mail', 'Observação', 'Ações']);
    $sortedPositions = $positions;
    sort($sortedPositions);
    $assert(!in_array(false, $positions, true) && $positions === $sortedPositions, 'colunas do administrador na ordem exata');
    $assert(!str_contains($adminHtml, 'name="supervisor_login"') && !str_contains($adminHtml, 'name="supervisor_email"'), 'inputs de supervisor ausentes nos formulários de inclusão e edição');
    $legacyAdmin = $pdo->query('SELECT supervisor_login, supervisor_email FROM newbot_administrators WHERE id = ' . $adminId)->fetch();
    $assert($legacyAdmin['supervisor_login'] === '  supervisor legado  ' && $legacyAdmin['supervisor_email'] === 'supervisor@example.invalid', 'dados legados permanecem persistidos no banco');

    $_POST = ['section' => 'administrators', 'record_id' => (string) $adminId, 'login' => '  admin legado atualizado  ', 'name' => 'Administrador editado', 'email' => 'admin@example.invalid', 'password' => '', 'notes' => 'Nota editada'];
    $assert($controller->saveChild(1)->status === 303, 'edição de administrador sem campos supervisor');
    $preservedAdmin = $pdo->query('SELECT supervisor_login, supervisor_email, login, name FROM newbot_administrators WHERE id = ' . $adminId)->fetch();
    $assert($preservedAdmin['supervisor_login'] === '  supervisor legado  ' && $preservedAdmin['supervisor_email'] === 'supervisor@example.invalid', 'edição pela interface preserva valores legados do supervisor');
    $assert($preservedAdmin['login'] === '  admin legado atualizado  ' && $preservedAdmin['name'] === 'Administrador editado', 'edição atualiza os campos apresentados');

    $_POST = ['section' => 'administrators', 'record_id' => '', 'login' => '  novo admin  ', 'name' => 'Novo Administrador', 'email' => '', 'password' => '', 'notes' => ''];
    $assert($controller->saveChild(1)->status === 303, 'criação de administrador sem campos supervisor');
    $newAdmin = $pdo->query("SELECT supervisor_login, supervisor_email FROM newbot_administrators WHERE newbot_instance_id = 1 AND name = 'Novo Administrador' ORDER BY id DESC LIMIT 1")->fetch();
    $assert(
        is_array($newAdmin)
        && $newAdmin['supervisor_login'] === null
        && $newAdmin['supervisor_email'] === null,
        'novo administrador grava NULL para campos supervisor ausentes'
    );
    $attendantSecret = 'Senha-Atendente-987';
    $_POST = [
        'section' => 'attendants', 'record_id' => '',
        'name' => 'Atendente Novo', 'username' => 'atendente.novo',
        'password' => $attendantSecret, 'email' => 'atendente@example.invalid',
        'department' => 'Suporte', 'attendant_type' => 'Humano',
        'notes' => 'Observação não pode ser sobrescrita',
    ];
    $assert($controller->saveChild(1)->status === 303, 'criação de atendente com senha');
    $attendant = $pdo->query("SELECT id, password_encrypted, notes FROM newbot_attendants WHERE name = 'Atendente Novo'")->fetch();
    $assert(is_array($attendant) && $attendant['password_encrypted'] !== $attendantSecret
        && NewDoc\CredentialCipher::decrypt((string) $attendant['password_encrypted']) === $attendantSecret,
        'senha do atendente armazenada criptografada e recuperável');
    $assert($attendant['notes'] === 'Observação não pode ser sobrescrita', 'Observações do novo atendente preservadas');
    $secretAudit = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'newbot_attendants' AND record_id = " . (int) $attendant['id'] . " AND field_name = 'password' AND sensitive_field = 1")->fetchColumn();
    $secretLeak = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE COALESCE(old_value, '') LIKE '%" . $attendantSecret . "%' OR COALESCE(new_value, '') LIKE '%" . $attendantSecret . "%'")->fetchColumn();
    $assert((int) $secretAudit === 1 && (int) $secretLeak === 0, 'auditoria registra senha como sensível sem revelar o valor');
    $attendantHtml = $controller->show(1)->body;
    $attendantTitle = strpos($attendantHtml, '>Atendente</h2>');
    $attendantTableStart = $attendantTitle === false ? false : strpos($attendantHtml, '<table class="nbi-table">', $attendantTitle);
    $attendantTableEnd = $attendantTableStart === false ? false : strpos($attendantHtml, '</thead>', $attendantTableStart);
    $attendantHead = $attendantTableStart === false || $attendantTableEnd === false ? '' : substr($attendantHtml, $attendantTableStart, $attendantTableEnd - $attendantTableStart);
    $attendantPositions = array_map(static fn (string $label): int|false => strpos($attendantHead, '>' . $label . '</th>'), ['Nome', 'Usuário', 'Senha', 'E-mail', 'Departamento', 'Tipo', 'Observações', 'Ações']);
    $sortedAttendantPositions = $attendantPositions;
    sort($sortedAttendantPositions);
    $assert(!in_array(false, $attendantPositions, true) && $attendantPositions === $sortedAttendantPositions, 'colunas de Atendente na ordem exata');
    $assert(str_contains($attendantHtml, '••••••••') && !str_contains($attendantHtml, $attendantSecret), 'senha do atendente aparece mascarada');
    $_POST = [
        'section' => 'attendants', 'record_id' => (string) $attendant['id'],
        'name' => 'Atendente Novo', 'username' => 'atendente.novo',
        'password' => '', 'email' => 'atendente@example.invalid',
        'department' => 'Suporte', 'attendant_type' => 'Humano',
        'notes' => 'Observação editada',
    ];
    $assert($controller->saveChild(1)->status === 303, 'edição sem substituir senha mantém credencial');
    $updatedAttendant = $pdo->query('SELECT password_encrypted, notes FROM newbot_attendants WHERE id = ' . (int) $attendant['id'])->fetch();
    $assert(NewDoc\CredentialCipher::decrypt((string) $updatedAttendant['password_encrypted']) === $attendantSecret
        && $updatedAttendant['notes'] === 'Observação editada',
        'senha anterior e Observações permanecem independentes na edição');

    $_SESSION['user']['role'] = 'viewer';
    $assert(!str_contains($controller->show(1)->body, '/dados/excluir'), 'viewer não vê o botão Excluir');
    $_SESSION['user']['role'] = 'technician';

    $_POST = $post(['instance_name' => 'A', 'status' => 'ativo']);
    $assert($controller->update(1)->status === 303, 'limpeza dos campos');
    $row = $instance(1);
    $assert($row['instance_code'] === null && $row['access_link'] === null, 'campos vazios viram NULL');

    echo "OK: ID e link de acesso da instância Newbot, validação http/https, auditoria, escape, rótulo de supervisor e botão Excluir.\n";
} finally {
    $_SESSION = $previousSession;
    $_POST = $previousPost;
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
}