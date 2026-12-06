<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewsicController;
use NewDoc\Application;
use NewDoc\CredentialCipher;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha abas da página Newsic: ' . $label);
    }
};
$sessionBefore = $_SESSION ?? [];
$postBefore = $_POST ?? [];
$serverBefore = $_SERVER ?? [];
$credentialKeyBefore = getenv('CREDENTIALS_KEY');
try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $webCipher = CredentialCipher::encrypt('senha-web-atual');
    $sshCipher = CredentialCipher::encrypt('senha-ssh-atual');
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Técnico fictício', 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql'] as $migration) {
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/' . $migration));
    }
    $timestamp = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','teste@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa fictícia','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,web_password_encrypted,ssh_password_encrypted,status,created_at,updated_at) VALUES (1,1,'Servidor fictício','$webCipher','$sshCipher','ativo','$timestamp','$timestamp')");
    $extensionCipher = CredentialCipher::encrypt('senha-ramal-atual');
    $pdo->exec("INSERT INTO newsic_extensions (id,newsic_instance_id,extension_number,registration_password_encrypted,status,created_at,updated_at) VALUES (1,1,'2001','$extensionCipher','ativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_extensions (id,newsic_instance_id,extension_number,status,created_at,updated_at) VALUES (2,1,'2002','ativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_trunks (id,newsic_instance_id,pilot_number,trunk_type,carrier,receives_calls,channel_quantity,ddrs,status,notes,created_at,updated_at) VALUES (1,1,'2733727000','sip','MEGALINK',1,20,'15','ativo','Teste','$timestamp','$timestamp')");

    $controller = new NewsicController($pdo);
    $html = $controller->show(1)->body;
    $assert(substr_count($html, 'role="tab"') === 4 && str_contains($html, 'role="tablist"'), 'quatro abas acessíveis');
    $assert(str_contains($html, 'data-active-tab="server"'), 'servidor e acesso ativos por padrão');
    $serverPanel = strpos($html, 'id="newsic-panel-server"');
    $extensionsPanel = strpos($html, 'id="newsic-panel-extensions"');
    $trunksPanel = strpos($html, 'id="newsic-panel-trunks-networks"');
    $routesPanel = strpos($html, 'id="newsic-panel-routes-ura"');
    $serverTitle = $serverPanel === false ? false : strpos($html, 'Dados do servidor', $serverPanel);
    $credentialNotice = $serverPanel === false ? false : strpos($html, 'Credenciais protegidas', $serverPanel);
    $extensionsTitle = $extensionsPanel === false ? false : strpos($html, 'Ramais', $extensionsPanel);
    $trunksTitle = $trunksPanel === false ? false : strpos($html, 'Troncos', $trunksPanel);
    $networksTitle = $trunksPanel === false ? false : strpos($html, 'Redes', $trunksPanel);
    $routingsTitle = $routesPanel === false ? false : strpos($html, 'Direcionamentos', $routesPanel);
    $uraTitle = $routesPanel === false ? false : strpos($html, 'Opções de URA', $routesPanel);
    $assert(
        $serverPanel !== false && $extensionsPanel !== false && $trunksPanel !== false && $routesPanel !== false
        && $serverTitle !== false && $serverTitle < $extensionsPanel
        && $credentialNotice !== false && $credentialNotice < $extensionsPanel
        && $extensionsTitle !== false && $extensionsTitle < $trunksPanel
        && $trunksTitle !== false && $trunksTitle < $routesPanel
        && $networksTitle !== false && $networksTitle < $routesPanel
        && $routingsTitle !== false && $uraTitle !== false && $routingsTitle < $uraTitle,
        'seções agrupadas nas abas corretas'
    );
    $serverFields = [
        'server_name', 'internal_ip', 'external_ip', 'web_port', 'web_username', 'web_password',
        'ssh_port', 'ssh_username', 'ssh_password', 'server_type', 'freemyip_link',
        'documentation_path', 'software_version', 'source_document_id', 'notes', 'status',
    ];
    $assert(
        str_contains($html, 'Servidor e acessos')
        && str_contains($html, 'Dados do servidor Newsic')
        && str_contains($html, 'action="/newsic/1"')
        && str_contains($html, 'newsic-server-grid')
        && substr_count($html, 'newsic-access-grid') === 2
        && str_contains($html, 'Salvar alterações')
        && !str_contains($html, 'Editar servidor')
        && !str_contains($html, $webCipher)
        && !str_contains($html, $sshCipher)
        && !str_contains($html, 'clear_web_password')
        && !str_contains($html, 'clear_ssh_password')
        && str_contains($html, 'aria-controls="web_password"')
        && str_contains($html, 'aria-controls="ssh_password"')
        && str_contains($html, 'data-credential-toggle'),
        'edição direta com credenciais protegidas'
    );
    preg_match('/<input\b(?=[^>]*\bname="web_password")([^>]*)>/i', $html, $webPasswordInput);
    preg_match('/<input\b(?=[^>]*\bname="ssh_password")([^>]*)>/i', $html, $sshPasswordInput);
    $assert(
        isset($webPasswordInput[0], $sshPasswordInput[0])
        && str_contains($webPasswordInput[0], 'type="password"')
        && str_contains($sshPasswordInput[0], 'type="password"')
        && !preg_match('/\s(?:readonly|disabled)(?:\s|=|>)/i', $webPasswordInput[0])
        && !preg_match('/\s(?:readonly|disabled)(?:\s|=|>)/i', $sshPasswordInput[0]),
        'campos de senha permanecem editáveis'
    );
    foreach ($serverFields as $field) {
        $assert(str_contains($html, 'name="' . $field . '"'), 'campo de servidor renderizado: ' . $field);
    }
    $assert(
        str_contains($html, 'Última atualização em')
        && str_contains($html, 'Apague o campo da senha desejada e salve para removê-la')
        && str_contains($html, 'uma máscara inalterada mantém a credencial'),
        'data de atualização e regra de remoção de senha identificadas'
    );
    $createHtml = $controller->create(1)->body;
    $assert(str_contains($createHtml, 'value="Newsic"'), 'nome Newsic usado como padrão na criação');

    $serverPost = [
        'server_name' => 'Newsic principal',
        'server_type' => 'cloud',
        'internal_ip' => '192.0.2.10',
        'external_ip' => 'https://pbx.example.invalid/acesso',
        'web_port' => '443',
        'web_username' => 'admin-atualizado',
        'web_password' => '',
        'ssh_port' => '2222',
        'ssh_username' => 'tecnico-atualizado',
        'ssh_password' => '',
        'freemyip_link' => 'https://pbx.example.invalid',
        'software_version' => '2.1',
        'documentation_path' => 'C:\\Newsic\\arquivos',
        'status' => 'ativo',
        'notes' => 'Dados atualizados',
        'source_document_id' => '',
    ];
    $omittedPasswordPost = $serverPost;
    unset($omittedPasswordPost['web_password'], $omittedPasswordPost['ssh_password']);
    $_POST = $omittedPasswordPost;
    $omittedPasswordResponse = $controller->update(1);
    $omittedPasswordInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $omittedPasswordResponse->status === 303
        && $omittedPasswordInstance['server_name'] === 'Newsic principal'
        && $omittedPasswordInstance['external_ip'] === 'https://pbx.example.invalid/acesso'
        && $omittedPasswordInstance['documentation_path'] === 'C:\\Newsic\\arquivos'
        && $omittedPasswordInstance['web_password_encrypted'] === $webCipher
        && $omittedPasswordInstance['ssh_password_encrypted'] === $sshCipher,
        'campos de senha ausentes mantêm as credenciais criptografadas'
    );

    $_POST = array_replace($serverPost, ['web_password' => '', 'ssh_password' => '********']);
    $webClearResponse = $controller->update(1);
    $webClearedInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $webClearResponse->status === 303
        && $webClearedInstance['web_password_encrypted'] === null
        && $webClearedInstance['ssh_password_encrypted'] === $sshCipher,
        'campo web vazio remove apenas a senha web e preserva a máscara SSH'
    );
    $restoreWeb = $pdo->prepare('UPDATE newsic_instances SET web_password_encrypted = :credential WHERE id = 1');
    $restoreWeb->execute(['credential' => $webCipher]);

    $_POST = array_replace($serverPost, ['web_password' => '*', 'ssh_password' => '   ']);
    $sshClearResponse = $controller->update(1);
    $sshClearedInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $sshClearResponse->status === 303
        && $sshClearedInstance['web_password_encrypted'] === $webCipher
        && $sshClearedInstance['ssh_password_encrypted'] === null,
        'campo SSH em branco após trim remove apenas a senha SSH e preserva a máscara web'
    );
    $restoreSsh = $pdo->prepare('UPDATE newsic_instances SET ssh_password_encrypted = :credential WHERE id = 1');
    $restoreSsh->execute(['credential' => $sshCipher]);

    $_POST = array_replace($serverPost, ['web_password' => '********', 'ssh_password' => '*']);
    $maskResponse = $controller->update(1);
    $maskedInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $maskResponse->status === 303
        && $maskedInstance['web_password_encrypted'] === $webCipher
        && $maskedInstance['ssh_password_encrypted'] === $sshCipher,
        'máscaras de um ou vários asteriscos não sobrescrevem credenciais existentes'
    );

    $_POST = array_replace($serverPost, [
        'web_password' => 'senha-web-atual',
        'ssh_password' => 'senha-ssh-atual',
    ]);
    $unchangedResponse = $controller->update(1);
    $unchangedInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $unchangedResponse->status === 303
        && $unchangedInstance['web_password_encrypted'] === $webCipher
        && $unchangedInstance['ssh_password_encrypted'] === $sshCipher,
        'senhas inalteradas mantêm o ciphertext existente'
    );

    $_POST = array_replace($serverPost, [
        'web_password' => 'nova-senha-web',
        'ssh_password' => 'nova-senha-ssh',
    ]);
    $newPasswordResponse = $controller->update(1);
    $newPasswordInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $newPasswordResponse->status === 303
        && $newPasswordInstance['web_password_encrypted'] !== $webCipher
        && $newPasswordInstance['ssh_password_encrypted'] !== $sshCipher
        && CredentialCipher::decrypt($newPasswordInstance['web_password_encrypted']) === 'nova-senha-web'
        && CredentialCipher::decrypt($newPasswordInstance['ssh_password_encrypted']) === 'nova-senha-ssh',
        'novas senhas são criptografadas e salvas'
    );

    $currentWebCipher = $newPasswordInstance['web_password_encrypted'];
    $currentSshCipher = $newPasswordInstance['ssh_password_encrypted'];
    $_POST = array_replace($serverPost, [
        'web_password' => 'web-alterada-isolada',
        'ssh_password' => '********',
    ]);
    $webOnlyResponse = $controller->update(1);
    $webOnlyInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $webOnlyResponse->status === 303
        && $webOnlyInstance['web_password_encrypted'] !== $currentWebCipher
        && CredentialCipher::decrypt($webOnlyInstance['web_password_encrypted']) === 'web-alterada-isolada'
        && $webOnlyInstance['ssh_password_encrypted'] === $currentSshCipher,
        'alterar apenas senha web preserva a credencial SSH'
    );

    $currentWebCipher = $webOnlyInstance['web_password_encrypted'];
    $_POST = array_replace($serverPost, [
        'web_password' => '********',
        'ssh_password' => 'ssh-alterada-isolada',
    ]);
    $sshOnlyResponse = $controller->update(1);
    $sshOnlyInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $sshOnlyResponse->status === 303
        && $sshOnlyInstance['ssh_password_encrypted'] !== $currentSshCipher
        && CredentialCipher::decrypt($sshOnlyInstance['ssh_password_encrypted']) === 'ssh-alterada-isolada'
        && $sshOnlyInstance['web_password_encrypted'] === $currentWebCipher,
        'alterar apenas senha SSH preserva a credencial web'
    );
    $currentSshCipher = $sshOnlyInstance['ssh_password_encrypted'];

    $_POST = array_replace($serverPost, [
        'web_password' => '*',
        'web_password_changed' => '1',
        'ssh_password' => '********',
    ]);
    $starPasswordResponse = $controller->update(1);
    $starPasswordInstance = $pdo->query('SELECT * FROM newsic_instances WHERE id = 1')->fetch();
    $assert(
        $starPasswordResponse->status === 303
        && CredentialCipher::decrypt($starPasswordInstance['web_password_encrypted']) === '*'
        && $starPasswordInstance['ssh_password_encrypted'] === $currentSshCipher,
        'marcador de alteração permite salvar literalmente um asterisco como senha'
    );

    $invalidServerPost = array_replace($serverPost, ['server_name' => '']);
    $_POST = $invalidServerPost;
    $invalidServerResponse = $controller->update(1);
    $assert(
        $invalidServerResponse->status === 422,
        'validação de servidor retorna status 422'
    );
    $assert(str_contains($invalidServerResponse->body, 'data-active-tab="server"'), 'validação ativa a aba Servidor');
    $assert(str_contains($invalidServerResponse->body, 'Este campo é obrigatório.'), 'validação de servidor mostra o erro');
    $assert(
        str_contains($invalidServerResponse->body, 'name="server_name" maxlength="160" required value=""'),
        'validação preserva o formulário direto aberto'
    );

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/newsic/1/editar';
    $legacyEditResponse = (new Application($pdo))->handle();
    $assert($legacyEditResponse->status === 404, 'página antiga de edição removida');

    $assert(
        str_contains($html, 'data-newsic-add-toggle')
        && str_contains($html, 'aria-controls="newsic-add-1-ura_options"')
        && str_contains($html, 'id="newsic-add-1-ura_options"')
        && !str_contains($html, 'aria-controls="newsic-add-1-trunks"')
        && !str_contains($html, 'class="section-number"'),
        'ações de inclusão nos cabeçalhos sem badges numéricas soltas; Troncos usa a grade editável'
    );
    $assert(
        strrpos($html, '</section>') < strrpos($html, '</div>'),
        'wrapper Newsic permanece aberto até o fechamento da última aba'
    );
    $assert(
        str_contains($html, 'data-extension-select-all')
        && str_contains($html, 'data-extension-select')
        && str_contains($html, 'id="extension-row-1"')
        && str_contains($html, 'aria-controls="extension-1-registration_password"')
        && str_contains($html, 'id="extension-1-registration_password"')
        && str_contains($html, 'name="registration_password"')
        && str_contains($html, 'name="ip_address"')
        && str_contains($html, 'name="user_name"')
        && str_contains($html, 'name="department"')
        && str_contains($html, 'name="notes"')
        && str_contains($html, 'data-extension-flag')
        && str_contains($html, 'data-extension-save')
        && substr_count($html, '>Salvar</button>') === 3
        && !str_contains($html, 'extension-save-button')
        && !str_contains($html, 'Editar ramal')
        && str_contains($html, 'Cadastrar Lote')
        && str_contains($html, 'Novo ramal')
        && str_contains($html, 'Excluir')
        && !str_contains($html, 'Atualizar lista')
        && !str_contains($html, '<h2>Ramais</h2><p>')
        && str_contains($html, 'data-extension-selection-status role="status" hidden>0 selecionado(s)</span>'),
        'barra e cabeçalho de ramais sem atualização, com contador selecionado inicialmente oculto (Salvar de Ramais, Troncos e Redes)'
    );
    $extensionsTableStart = strpos($html, '<table class="data-table extensions-table">');
    $extensionsTableEnd = $extensionsTableStart === false ? false : strpos($html, '</table>', $extensionsTableStart);
    $extensionsTable = $extensionsTableStart === false || $extensionsTableEnd === false
        ? ''
        : substr($html, $extensionsTableStart, $extensionsTableEnd - $extensionsTableStart);
    $extensionsHeaderStart = strpos($html, 'class="panel-heading newsic-card-head extensions-card-head"');
    $extensionsToolbarStart = strpos($html, 'class="extensions-toolbar"');
    $assert(
        $extensionsHeaderStart !== false
        && $extensionsToolbarStart !== false
        && $extensionsTableStart !== false
        && $extensionsHeaderStart < $extensionsToolbarStart
        && $extensionsToolbarStart < $extensionsTableStart
        && preg_match(
            '/<button\b[^>]*data-extension-toggle[^>]*>Novo ramal<\/button>\s*<button\b[^>]*data-extension-save[^>]*>Salvar<\/button>/',
            $html
        ) === 1
        && substr_count($html, 'class="extensions-toolbar"') === 1,
        'ações de ramais posicionadas no cabeçalho e Salvar à direita de Novo ramal'
    );
    $newExtensionTemplateStart = strpos($html, '<template data-extension-row-template>');
    $newExtensionTemplateEnd = $newExtensionTemplateStart === false
        ? false
        : strpos($html, '</template>', $newExtensionTemplateStart);
    $newExtensionTemplate = $newExtensionTemplateStart === false || $newExtensionTemplateEnd === false
        ? ''
        : substr($html, $newExtensionTemplateStart, $newExtensionTemplateEnd - $newExtensionTemplateStart);
    $assert(
        $newExtensionTemplate !== ''
        && str_contains($newExtensionTemplate, 'action="/newsic/1/dados"')
        && str_contains($newExtensionTemplate, 'name="section" value="extensions"')
        && str_contains($newExtensionTemplate, 'name="record_id" value=""')
        && str_contains($newExtensionTemplate, 'id="extension-new-__ROW__-extension_number"')
        && str_contains($newExtensionTemplate, 'name="extension_number"')
        && str_contains($newExtensionTemplate, 'name="registration_password"')
        && str_contains($newExtensionTemplate, 'name="ip_address"')
        && str_contains($newExtensionTemplate, 'name="user_name"')
        && str_contains($newExtensionTemplate, 'name="department"')
        && str_contains($newExtensionTemplate, 'name="call_recording"')
        && str_contains($newExtensionTemplate, 'name="permission_lof"')
        && str_contains($newExtensionTemplate, 'name="permission_ddi"')
        && str_contains($newExtensionTemplate, 'name="notes"')
        && str_contains($newExtensionTemplate, 'value="ativo"'),
        'modelo de nova linha mantém os campos do ramal dentro da grade'
    );
    $assert(
        $extensionsTable !== ''
        && !str_contains($extensionsTable, 'title="Status"')
        && !str_contains($extensionsTable, '>Ações</th>')
        && str_contains($extensionsTable, '>LOF</th>')
        && str_contains($extensionsTable, '>LOC</th>')
        && str_contains($extensionsTable, '>DDF</th>')
        && str_contains($extensionsTable, '>DDC</th>')
        && str_contains($extensionsTable, '>DDI</th>')
        && str_contains($extensionsTable, '>SRV</th>')
        && substr_count($extensionsTable, 'class="extension-permission-checkbox"') === 12
        && !str_contains($extensionsTable, 'Campo vazio mantém a senha. Use o olho para consultar.')
        && !str_contains($extensionsTable, 'clear_registration_password')
        && !str_contains($extensionsTable, 'Remover senha')
        && str_contains($extensionsTable, 'id="extension-1-registration_password"')
        && str_contains($extensionsTable, 'aria-controls="extension-1-registration_password"')
        && str_contains($extensionsTable, 'extension-inline-flag')
        && str_contains($html, 'name="status"')
        && str_contains($html, 'id="extension-rows"')
        && str_contains($html, 'data-extension-feedback')
        && !str_contains($extensionsTable, 'extension-save-button'),
        'Status mantido fora da tabela, permissões em checkboxes e cabeçalho Ações removido'
    );
    foreach (['permission_lof', 'permission_loc', 'permission_ddf', 'permission_ddc', 'permission_ddi', 'permission_srv'] as $permissionField) {
        $permissionInputPattern = '/<input\b(?=[^>]*\bclass="extension-permission-checkbox")(?=[^>]*\btype="checkbox")(?=[^>]*\bname="' . preg_quote($permissionField, '/') . '")(?=[^>]*\bform="extension-row-1")[^>]*>/';
        $assert(preg_match($permissionInputPattern, $extensionsTable) === 1, 'checkbox associado ao salvamento do ramal: ' . $permissionField);
    }

    $_POST = [
        'section' => 'extensions',
        'record_id' => '1',
        'extension_number' => '2001',
        'status' => 'ativo',
        'permission_lof' => '1',
        'permission_ddi' => '1',
    ];
    $savedPermissions = $controller->saveChild(1);
    $firstExtensionPermissions = $pdo->query(
        'SELECT permission_lof, permission_loc, permission_ddf, permission_ddc, permission_ddi, permission_srv
         FROM newsic_extensions WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    $secondExtensionPermissions = $pdo->query(
        'SELECT permission_lof, permission_loc, permission_ddf, permission_ddc, permission_ddi, permission_srv
         FROM newsic_extensions WHERE id = 2'
    )->fetch(PDO::FETCH_ASSOC);
    $assert(
        $savedPermissions->status === 303
        && array_values($firstExtensionPermissions) === [1, 0, 0, 0, 1, 0]
        && array_values($secondExtensionPermissions) === [0, 0, 0, 0, 0, 0],
        'checkboxes salvam sim/não e alteram somente o ramal enviado'
    );

    $_POST = [
        'section' => 'extensions',
        'record_id' => '',
        'extension_number' => '3001',
    ];
    $createdExtension = $controller->saveChild(1);
    $createdExtensionValues = $pdo->query(
        'SELECT status, registration_password_encrypted, ip_address, call_recording,
                permission_lof, permission_loc, permission_ddf, permission_ddc, permission_ddi, permission_srv
         FROM newsic_extensions WHERE extension_number = "3001"'
    )->fetch(PDO::FETCH_ASSOC);
    $assert(
        $createdExtension->status === 303
        && $createdExtensionValues['status'] === 'ativo'
        && $createdExtensionValues['registration_password_encrypted'] === null
        && $createdExtensionValues['ip_address'] === null
        && array_slice(array_values($createdExtensionValues), 3) === [0, 0, 0, 0, 0, 0, 0],
        'criação somente com o número usa status ativo e os demais valores padrão'
    );

    $_POST = ['section' => 'extensions', 'record_id' => '', 'extension_number' => ''];
    $invalidExtension = $controller->saveChild(1);
    $assert(
        $invalidExtension->status === 422
        && str_contains($invalidExtension->body, 'data-active-tab="extensions"')
        && str_contains($invalidExtension->body, 'data-extension-row-template')
        && str_contains($invalidExtension->body, 'id="extension-rows"'),
        'erro de ramal reabre a aba com a grade e seu modelo de inclusão'
    );

    $pdo->exec('DELETE FROM newsic_extensions WHERE newsic_instance_id = 1');
    $emptyExtensionsHtml = $controller->show(1)->body;
    $assert(
        str_contains($emptyExtensionsHtml, 'Nenhum ramal cadastrado.')
        && str_contains($emptyExtensionsHtml, 'class="data-table extensions-table"')
        && str_contains($emptyExtensionsHtml, 'data-extension-row-template')
        && str_contains($emptyExtensionsHtml, 'data-extension-save'),
        'grade e ações permanecem disponíveis quando a instância ainda não possui ramais'
    );

    $trunkPageHtml = $controller->show(1)->body;
    $trunkTabStart = strpos($trunkPageHtml, 'id="newsic-panel-trunks-networks"');
    $trunkTabEnd = strpos($trunkPageHtml, 'id="newsic-panel-routes-ura"');
    $trunkTab = $trunkTabStart === false || $trunkTabEnd === false
        ? ''
        : substr($trunkPageHtml, $trunkTabStart, $trunkTabEnd - $trunkTabStart);
    $trunkPanelStart = strpos($trunkTab, 'data-trunks-panel');
    $trunkPanelEnd = $trunkPanelStart === false ? false : strpos($trunkTab, '</section>', $trunkPanelStart);
    $trunkPanelHtml = $trunkPanelStart === false || $trunkPanelEnd === false
        ? ''
        : substr($trunkTab, $trunkPanelStart, $trunkPanelEnd - $trunkPanelStart);
    $trunkHeaderStart = strpos($trunkPanelHtml, 'class="panel-heading newsic-card-head extensions-card-head"');
    $trunkToolbarStart = strpos($trunkPanelHtml, 'class="extensions-toolbar trunks-toolbar"');
    $trunkTableStart = strpos($trunkPanelHtml, '<table class="data-table extensions-table trunks-table">');
    $trunkTableEnd = $trunkTableStart === false ? false : strpos($trunkPanelHtml, '</table>', $trunkTableStart);
    $trunkTable = $trunkTableStart === false || $trunkTableEnd === false
        ? ''
        : substr($trunkPanelHtml, $trunkTableStart, $trunkTableEnd - $trunkTableStart);
    $assert(
        $trunkPanelHtml !== ''
        && $trunkHeaderStart !== false
        && $trunkToolbarStart !== false
        && $trunkTableStart !== false
        && $trunkHeaderStart < $trunkToolbarStart
        && $trunkToolbarStart < $trunkTableStart
        && preg_match(
            '/<button\b[^>]*data-trunk-toggle[^>]*>Novo tronco<\/button>\s*<button\b[^>]*data-trunk-save[^>]*>Salvar<\/button>/',
            $trunkPanelHtml
        ) === 1
        && str_contains($trunkPanelHtml, '<span class="newsic-card-count">1 tronco</span>')
        && !str_contains($trunkPanelHtml, 'registro(s)')
        && !str_contains($trunkPanelHtml, 'Salvar registro')
        && !str_contains($trunkPanelHtml, '<details')
        && !str_contains($trunkPanelHtml, '<h2>Troncos</h2><p>'),
        'cabeçalho de troncos com Novo tronco, Salvar e contador à direita, sem Salvar registro por item'
    );
    $assert(
        $trunkTable !== ''
        && substr_count($trunkTable, 'data-trunk-row-form') === 1
        && str_contains($trunkTable, 'id="trunk-row-1"')
        && str_contains($trunkTable, 'name="section" value="trunks"')
        && str_contains($trunkTable, 'name="record_id" value="1"')
        && str_contains($trunkTable, 'action="/newsic/1/dados"')
        && str_contains($trunkTable, '>Número piloto</th>')
        && str_contains($trunkTable, '>Tipo</th>')
        && str_contains($trunkTable, '>Operadora</th>')
        && str_contains($trunkTable, '>Recebe chamadas</th>')
        && str_contains($trunkTable, '>Quantidade de canais</th>')
        && str_contains($trunkTable, '>DDRs</th>')
        && str_contains($trunkTable, '>Status</th>')
        && str_contains($trunkTable, '>Observações</th>')
        && str_contains($trunkTable, 'value="2733727000"')
        && str_contains($trunkTable, 'value="MEGALINK"')
        && str_contains($trunkTable, '<option value="sip" selected>SIP</option>')
        && str_contains($trunkTable, '<option value="1" selected>Sim</option>')
        && str_contains($trunkTable, 'value="20"')
        && str_contains($trunkTable, '>15</textarea>')
        && str_contains($trunkTable, '<option value="ativo" selected>Ativo</option>')
        && str_contains($trunkTable, '>Teste</textarea>'),
        'tabela de troncos com todos os campos e valores atuais editáveis na linha'
    );
    foreach (['pilot_number' => 'input', 'trunk_type' => 'select', 'carrier' => 'input', 'receives_calls' => 'select', 'channel_quantity' => 'input', 'ddrs' => 'textarea', 'status' => 'select', 'notes' => 'textarea'] as $trunkFieldName => $trunkTag) {
        $trunkFieldPattern = '/<' . $trunkTag . '\b(?=[^>]*\bname="' . $trunkFieldName . '")(?=[^>]*\bform="trunk-row-1")[^>]*>/';
        $assert(preg_match($trunkFieldPattern, $trunkTable) === 1, 'campo do tronco associado à linha editável: ' . $trunkFieldName);
    }
    $trunkTemplateStart = strpos($trunkPanelHtml, '<template data-trunk-row-template>');
    $trunkTemplateEnd = $trunkTemplateStart === false ? false : strpos($trunkPanelHtml, '</template>', $trunkTemplateStart);
    $trunkTemplate = $trunkTemplateStart === false || $trunkTemplateEnd === false
        ? ''
        : substr($trunkPanelHtml, $trunkTemplateStart, $trunkTemplateEnd - $trunkTemplateStart);
    $assert(
        $trunkTemplate !== ''
        && str_contains($trunkTemplate, 'id="trunk-row-__ROW__"')
        && str_contains($trunkTemplate, 'action="/newsic/1/dados"')
        && str_contains($trunkTemplate, 'name="section" value="trunks"')
        && str_contains($trunkTemplate, 'name="record_id" value=""')
        && str_contains($trunkTemplate, 'id="trunk-new-__ROW__-pilot_number"')
        && str_contains($trunkTemplate, 'form="trunk-row-__ROW__"')
        && str_contains($trunkTemplate, 'name="trunk_type"')
        && str_contains($trunkTemplate, 'name="carrier"')
        && str_contains($trunkTemplate, 'name="receives_calls"')
        && str_contains($trunkTemplate, 'name="channel_quantity"')
        && str_contains($trunkTemplate, 'name="ddrs"')
        && str_contains($trunkTemplate, 'name="notes"')
        && str_contains($trunkTemplate, '<option value="ativo" selected>Ativo</option>')
        && str_contains($trunkPanelHtml, 'id="trunk-rows"')
        && str_contains($trunkPanelHtml, 'data-trunk-feedback'),
        'modelo de nova linha de tronco com todos os campos'
    );
    $routesTabStart = strpos($trunkPageHtml, 'id="newsic-panel-routes-ura"');
    $routesTab = $routesTabStart === false ? '' : substr($trunkPageHtml, $routesTabStart);
    $assert(
        str_contains($trunkPageHtml, 'Troncos e Rede')
        && str_contains($trunkPageHtml, 'Direcionamentos e URA')
        && !str_contains($trunkPageHtml, 'Troncos e URA')
        && !str_contains($trunkPageHtml, 'Direcionamentos e redes')
        && str_contains($trunkTab, 'Redes')
        && !str_contains($trunkTab, 'Opções de URA')
        && !str_contains($trunkTab, 'Direcionamentos')
        && str_contains($trunkTab, '/assets/newsic-trunks.css?v=1')
        && str_contains($trunkTab, '/assets/newsic-trunks.js?v=1')
        && $routesTab !== ''
        && str_contains($routesTab, 'Direcionamentos')
        && str_contains($routesTab, 'Opções de URA')
        && str_contains($routesTab, 'aria-controls="newsic-add-1-ura_options"')
        && str_contains($routesTab, 'Adicionar registro')
        && !str_contains($routesTab, 'data-trunks-panel'),
        'Troncos e Rede juntos e Direcionamentos e URA na outra aba, sem mistura de conteúdo'
    );
    $trunkJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/newsic-trunks.js');
    $assert(
        is_file(dirname(__DIR__) . '/public/assets/newsic-trunks.css')
        && str_contains($trunkJs, 'data-trunk-row-form')
        && str_contains($trunkJs, "redirect: 'manual'")
        && str_contains($trunkJs, 'opaqueredirect')
        && str_contains($trunkJs, "form.getAttribute('action')"),
        'JS dos troncos salva por linha sem seguir o redirect'
    );

    $_POST = [
        'section' => 'trunks',
        'record_id' => '1',
        'pilot_number' => '2733727000',
        'trunk_type' => 'sip_trunk',
        'carrier' => 'OPERADORA-NOVA',
        'receives_calls' => '0',
        'channel_quantity' => '30',
        'ddrs' => '20',
        'status' => 'manutencao',
        'notes' => 'Atualizado',
    ];
    $savedTrunk = $controller->saveChild(1);
    $trunkRow = $pdo->query(
        'SELECT trunk_type, carrier, receives_calls, channel_quantity, ddrs, status, notes FROM newsic_trunks WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    $assert(
        $savedTrunk->status === 303
        && $trunkRow['trunk_type'] === 'sip_trunk'
        && $trunkRow['carrier'] === 'OPERADORA-NOVA'
        && (int) $trunkRow['receives_calls'] === 0
        && (int) $trunkRow['channel_quantity'] === 30
        && (string) $trunkRow['ddrs'] === '20'
        && $trunkRow['status'] === 'manutencao'
        && $trunkRow['notes'] === 'Atualizado',
        'edição na linha persiste todos os campos do tronco pelo endpoint existente'
    );

    $_POST = ['section' => 'trunks', 'record_id' => '', 'pilot_number' => '2733727001'];
    $createdTrunk = $controller->saveChild(1);
    $trunkCount = (int) $pdo->query('SELECT COUNT(*) FROM newsic_trunks WHERE newsic_instance_id = 1')->fetchColumn();
    $assert(
        $createdTrunk->status === 303
        && $trunkCount === 2
        && (int) $pdo->query("SELECT COUNT(*) FROM newsic_trunks WHERE pilot_number = '2733727001'")->fetchColumn() === 1,
        'nova linha de tronco cria somente o registro enviado'
    );

    $_POST = ['section' => 'trunks', 'record_id' => '', 'pilot_number' => '', 'carrier' => 'OPERADORA-ERRO'];
    $invalidTrunk = $controller->saveChild(1);
    $assert(
        $invalidTrunk->status === 422
        && str_contains($invalidTrunk->body, 'data-active-tab="trunks-networks"')
        && str_contains($invalidTrunk->body, 'data-trunk-row-template')
        && str_contains($invalidTrunk->body, 'id="trunk-rows"')
        && str_contains($invalidTrunk->body, 'extension-new-row')
        && str_contains($invalidTrunk->body, 'OPERADORA-ERRO'),
        'erro de tronco reabre a aba com a grade, o modelo e a linha nova preenchida'
    );

    $batchJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/newsic-extensions.js');
    $importView = (string) file_get_contents(dirname(__DIR__) . '/resources/views/newsic/import.php');
    $assert(
        str_contains($html, 'data-extension-batch-open')
        && str_contains($html, 'data-batch-url="/newsic/1/ramais/lote"'),
        'botão Cadastrar Lote abre o modal com a URL do lote'
    );
    $assert(
        substr_count($importView, 'name="action"') === 3
        && str_contains($importView, 'data-batch-upload-form')
        && str_contains($importView, 'data-batch-confirm-form')
        && str_contains($importView, 'data-batch-cancel-form'),
        'formulários do lote usam campo action e ganchos do modal'
    );
    $assert(
        str_contains($batchJs, "form.getAttribute('action')")
        && !str_contains($batchJs, 'new URL(form.action'),
        'JS lê o atributo action, não a propriedade sombreada pelo campo action'
    );
    $assert(
    str_contains($batchJs, "document.addEventListener('submit'")
    && str_contains($batchJs, 'dialog.contains(form)'),
    'envios do modal são sempre interceptados'
    );
    echo "OK: abas Newsic, agrupamento de seções, ações de ramais, grade editável de troncos e retorno da validação.\n";
} finally {
    $_SESSION = $sessionBefore;
    $_POST = $postBefore;
    $_SERVER = $serverBefore;
    if ($credentialKeyBefore === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $credentialKeyBefore);
    }
}
