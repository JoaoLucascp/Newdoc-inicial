<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CompanySpreadsheet;
use NewDoc\CompanySpreadsheetSchema;
use NewDoc\CompanySpreadsheetXlsx;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha planilha XLSX de empresa: ' . $label);
    }
};

if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
    throw new RuntimeException('Os testes XLSX exigem as extensões ZipArchive e DOM/XML do PHP.');
}

$previousSession = $_SESSION ?? [];
$previousRemoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
try {
    $_SESSION = [
        'user' => [
            'id' => 1,
            'name' => 'Administrador XLSX',
            'email' => 'xlsx@example.invalid',
            'role' => 'admin',
        ],
    ];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    MigrationRunner::migrate($pdo);

    $now = '2026-12-29 12:00:00';
    $pdo->prepare(
        'INSERT INTO users (id, name, email, password_hash, role, active, created_at, updated_at)
         VALUES (1, :name, :email, :password_hash, :role, 1, :created_at, :updated_at)'
    )->execute([
        'name' => 'Administrador XLSX',
        'email' => 'xlsx@example.invalid',
        'password_hash' => 'hash-de-teste',
        'role' => 'admin',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        "INSERT INTO companies (id, name, cnpj, contract_status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 'Empresa XLSX', '12345678000199', 'ativo', :created_at, :updated_at, 1, 1)"
    )->execute(['created_at' => $now, 'updated_at' => $now]);

    $newsicSecret = 'NEWSIC_SECRET_MUST_NOT_EXPORT';
    $extensionSecret = 'EXTENSION_SECRET_MUST_NOT_EXPORT';
    $newbotSecret = 'NEWBOT_SECRET_MUST_NOT_EXPORT';

    $pdo->prepare(
        'INSERT INTO newsic_instances
            (id, company_id, server_name, web_username, web_password_encrypted, ssh_password_encrypted,
             status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 1, :server_name, :web_username, :web_password, :ssh_password,
                 :status, :created_at, :updated_at, 1, 1)'
    )->execute([
        'server_name' => 'PBX principal',
        'web_username' => 'operador',
        'web_password' => $newsicSecret,
        'ssh_password' => 'SSH_SECRET_MUST_NOT_EXPORT',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $extension = $pdo->prepare(
        'INSERT INTO newsic_extensions
            (newsic_instance_id, extension_number, registration_password_encrypted, ip_address,
             status, created_at, updated_at)
         VALUES (1, :extension_number, :secret, :ip_address, :status, :created_at, :updated_at)'
    );
    $extension->execute([
        'extension_number' => '101',
        'secret' => $extensionSecret,
        'ip_address' => '10.0.0.101',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $firstExtensionId = (int) $pdo->lastInsertId();
    $extension->execute([
        'extension_number' => '102',
        'secret' => 'SECOND_EXTENSION_SECRET',
        'ip_address' => '10.0.0.102',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $secondExtensionId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO newsic_trunks
            (newsic_instance_id, pilot_number, trunk_type, carrier, status, created_at, updated_at)
         VALUES (1, :pilot, :type, :carrier, :status, :created_at, :updated_at)'
    )->execute([
        'pilot' => '2130001000',
        'type' => 'sip',
        'carrier' => 'Operadora Teste',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newsic_ura_options
            (newsic_instance_id, ura_type, "option", schedule, destination, created_at, updated_at)
         VALUES (1, :type, :option, :schedule, :destination, :created_at, :updated_at)'
    )->execute([
        'type' => 'Principal',
        'option' => '1',
        'schedule' => 'Comercial',
        'destination' => 'Ramal 101',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newsic_routings
            (newsic_instance_id, number, name, forwarding, recording, destination, created_at, updated_at)
         VALUES (1, :number, :name, :forwarding, :recording, :destination, :created_at, :updated_at)'
    )->execute([
        'number' => '200',
        'name' => 'Rota principal',
        'forwarding' => 'nao',
        'recording' => 'sim',
        'destination' => 'Ramal 101',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newsic_networks
            (newsic_instance_id, device_ip, device_name, network_ip, gateway, created_at, updated_at)
         VALUES (1, :device_ip, :device_name, :network_ip, :gateway, :created_at, :updated_at)'
    )->execute([
        'device_ip' => '10.0.0.2',
        'device_name' => 'PABX',
        'network_ip' => '10.0.0.0',
        'gateway' => '10.0.0.1',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $pdo->prepare(
        'INSERT INTO newbot_instances
            (id, company_id, instance_name, status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 1, :instance_name, :status, :created_at, :updated_at, 1, 1)'
    )->execute([
        'instance_name' => 'Bot principal',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_administrators
            (newbot_instance_id, login, password_encrypted, name, supervisor_login, supervisor_email, created_at, updated_at)
         VALUES (1, :login, :password, :name, :supervisor_login, :supervisor_email, :created_at, :updated_at)'
    )->execute([
        'login' => 'admin-bot',
        'password' => $newbotSecret,
        'name' => 'Administrador Bot',
        'supervisor_login' => 'supervisor.bot',
        'supervisor_email' => 'supervisor.bot@example.invalid',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_channels
            (newbot_instance_id, external_id, channel_name, activation_time, status, created_at, updated_at)
         VALUES (1, :external_id, :channel_name, :activation_time, :status, :created_at, :updated_at)'
    )->execute([
        'external_id' => 'canal-principal',
        'channel_name' => 'WhatsApp',
        'activation_time' => '09:15',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_responsibles
            (newbot_instance_id, name, contact, email, department, notes, created_at, updated_at)
         VALUES (1, :name, :contact, :email, :department, :notes, :created_at, :updated_at)'
    )->execute([
        'name' => 'Responsável Bot',
        'contact' => '21999990000',
        'email' => 'responsavel@example.invalid',
        'department' => 'Operações',
        'notes' => 'Responsável principal',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_authentications
            (newbot_instance_id, platform, status, created_at, updated_at)
         VALUES (1, :platform, :status, :created_at, :updated_at)'
    )->execute([
        'platform' => 'whatsapp',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_integrations
            (newbot_instance_id, name, username, password_encrypted, status, created_at, updated_at)
         VALUES (1, :name, :username, :password, :status, :created_at, :updated_at)'
    )->execute([
        'name' => 'Integração principal',
        'username' => 'integracao.bot',
        'password' => 'INTEGRATION_SECRET_MUST_NOT_EXPORT',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_attendants
            (newbot_instance_id, name, username, email, department, attendant_type, created_at, updated_at)
         VALUES (1, :name, :username, :email, :department, :type, :created_at, :updated_at)'
    )->execute([
        'name' => 'Atendente Bot',
        'username' => 'atendente.bot',
        'email' => 'atendente@example.invalid',
        'department' => 'Atendimento',
        'type' => 'Humano',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO newbot_supervisors
            (newbot_instance_id, name, login, email, password_encrypted, created_at, updated_at)
         VALUES (1, :name, :login, :email, :password, :created_at, :updated_at)'
    )->execute([
        'name' => 'Supervisor Bot',
        'login' => 'supervisor.bot',
        'email' => 'supervisor@example.invalid',
        'password' => 'SUPERVISOR_SECRET_MUST_NOT_EXPORT',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $pdo->prepare(
        'INSERT INTO newvoz_lines
            (company_id, phone_number, extension, carrier, plan, minute_limit, due_date, status, notes,
             created_at, updated_at, created_by, updated_by)
         VALUES (1, :phone, :extension, :carrier, :plan, :limit, :due, :status, :notes,
                 :created_at, :updated_at, 1, 1)'
    )->execute([
        'phone' => '+55 21 3000-1000',
        'extension' => '1000',
        'carrier' => 'Operadora Teste',
        'plan' => 'Corporativo',
        'limit' => 500,
        'due' => '2027-01-10',
        'status' => 'ativo',
        'notes' => 'Linha principal',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $xlsx = new CompanySpreadsheetXlsx();
    $service = new CompanySpreadsheet($pdo, $xlsx);
    $labels = CompanySpreadsheetSchema::sectionLabels();

    $assert(array_values($labels) === [
        'Dados Empresa',
        'Newsic - Instâncias',
        'Newsic - Ramais',
        'Newsic - Troncos',
        'Newsic - URA',
        'Newsic - Roteamentos',
        'Newsic - Redes',
        'Newbot - Instâncias',
        'Newbot - Canais',
        'Newbot - Administradores',
        'Newbot - Responsáveis',
        'Newbot - Autenticações',
        'Newbot - Integrações',
        'Newbot - Atendentes',
        'Newbot - Supervisores',
        'Newvoz - Linhas',
    ], 'contrato contém as 16 abas oficiais na ordem solicitada');

    foreach ($labels as $section => $sheetName) {
        $headers = CompanySpreadsheetSchema::headers($section);
        $assert($headers !== [], 'aba possui cabeçalhos: ' . $sheetName);
        $assert(!in_array('record_type', $headers, true), 'aba não expõe record_type: ' . $sheetName);
        $assert(!in_array('instance_ref', $headers, true), 'referência interna usa rótulo PT-BR: ' . $sheetName);
        $assert(
            !array_filter($headers, static fn (string $header): bool => preg_match('/^[a-z][a-z0-9_]*$/D', $header) === 1),
            'nenhum cabeçalho de coluna está em inglês/chave de banco: ' . $sheetName
        );
    }
    $assert(
        CompanySpreadsheetSchema::fieldMap('newsic_instances')['Nome do servidor'] === 'server_name'
        && CompanySpreadsheetSchema::fieldMap('newsic_extensions')['Número do ramal'] === 'extension_number',
        'mapeamento canônico PT-BR para campos internos está definido'
    );

    $assert(
        CompanySpreadsheetSchema::headers('newbot_supervisors') === ['Referência da instância', 'ID do registro', 'Nome do supervisor', 'Login do supervisor', 'E-mail', 'Observação'],
        'aba Newbot - Supervisores mantém ordem e campos canônicos de importação/exportação'
    );
    $assert(
        !in_array('Senha', CompanySpreadsheetSchema::headers('newbot_supervisors'), true),
        'senha de supervisor permanece fora do contrato XLSX por segurança'
    );
    $allExport = $service->export(1, array_keys($labels));
    $assert(str_starts_with($allExport['content'], "PK"), 'exportação gera um pacote ZIP/XLSX');
    $sheets = $xlsx->read($allExport['content']);
    $serializedSheets = serialize($sheets);
    foreach ([
        $newsicSecret,
        $extensionSecret,
        'SSH_SECRET_MUST_NOT_EXPORT',
        'SECOND_EXTENSION_SECRET',
        $newbotSecret,
        'INTEGRATION_SECRET_MUST_NOT_EXPORT',
        'SUPERVISOR_SECRET_MUST_NOT_EXPORT',
    ] as $secret) {
        $assert(!str_contains($serializedSheets, $secret), 'nenhuma credencial aparece nas células do XLSX');
    }
    $assert(array_keys($sheets) === array_values($labels), 'exportação completa contém exatamente as 16 abas oficiais');
    $adminSheet = $sheets['Newbot - Administradores'];
    $adminHeaders = array_values($adminSheet[1] ?? []);
    $supervisorLoginColumn = array_search('Login do supervisor', $adminHeaders, true);
    $supervisorEmailColumn = array_search('E-mail do supervisor', $adminHeaders, true);
    $adminFieldDefinitions = CompanySpreadsheetSchema::fieldDefinitions('newbot_administrators');
    $assert(
        $supervisorLoginColumn !== false
        && $supervisorEmailColumn !== false
        && ($adminSheet[2][$supervisorLoginColumn + 1] ?? null) === 'supervisor.bot'
        && ($adminSheet[2][$supervisorEmailColumn + 1] ?? null) === 'supervisor.bot@example.invalid',
        'exportação XLSX mantém os campos legados opcionais do supervisor'
    );
    $assert(
        empty($adminFieldDefinitions['supervisor_login']['required'])
        && empty($adminFieldDefinitions['supervisor_email']['required'])
        && ($adminFieldDefinitions['supervisor_login']['nullable'] ?? true)
        && ($adminFieldDefinitions['supervisor_email']['nullable'] ?? true),
        'campos legados do supervisor continuam opcionais e anuláveis no parser XLSX'
    );
    foreach ($labels as $section => $sheetName) {
        $assert(
            array_values($sheets[$sheetName][1] ?? []) === CompanySpreadsheetSchema::headers($section),
            'exportação escreve cabeçalhos PT-BR na aba ' . $sheetName
        );
    }
    $assert(count($sheets['Newsic - Instâncias']) >= 2, 'aba de instâncias Newsic contém o registro pai');
    $assert(count($sheets['Newsic - Ramais']) >= 3, 'aba de ramais contém os registros filhos');
    $assert(count($sheets['Newsic - Troncos']) >= 2, 'aba de troncos exporta registros');
    $assert(count($sheets['Newsic - URA']) >= 2, 'aba de URA exporta registros');
    $assert(count($sheets['Newsic - Roteamentos']) >= 2, 'aba de roteamentos exporta registros');
    $assert(count($sheets['Newsic - Redes']) >= 2, 'aba de redes exporta registros');
    $assert(count($sheets['Newbot - Instâncias']) >= 2, 'aba de instâncias Newbot contém o registro pai');
    $assert(count($sheets['Newbot - Canais']) >= 2, 'aba de canais exporta registros');
    $assert(count($sheets['Newbot - Administradores']) >= 2, 'aba de administradores exporta registros');
    $assert(count($sheets['Newbot - Responsáveis']) >= 2, 'aba de responsáveis exporta registros');
    $assert(count($sheets['Newbot - Autenticações']) >= 2, 'aba de autenticações exporta registros');
    $assert(count($sheets['Newbot - Integrações']) >= 2, 'aba de integrações exporta registros');
    $assert(count($sheets['Newbot - Atendentes']) >= 2, 'aba de atendentes exporta registros');
    $assert(count($sheets['Newbot - Supervisores']) >= 2, 'aba de supervisores exporta registros');
    $assert(
        array_slice($sheets['Newbot - Supervisores'][1], 2) === ['Nome do supervisor', 'Login do supervisor', 'E-mail', 'Observação'],
        'exportação Newbot Supervisores usa a ordem canônica de colunas'
    );
    $assert(count($sheets['Newvoz - Linhas']) >= 2, 'aba de linhas Newvoz exporta registros');

    $onlyNewsic = $service->export(1, ['newsic_extensions']);
    $assert(
        array_keys($xlsx->read($onlyNewsic['content'])) === ['Newsic - Ramais'],
        'exportação seletiva cria somente a aba de ramais selecionada'
    );
    $selectedTwo = $service->export(1, ['newbot_administrators', 'newvoz_lines']);
    $assert(
        array_keys($xlsx->read($selectedTwo['content'])) === ['Newbot - Administradores', 'Newvoz - Linhas'],
        'exportação seletiva respeita múltiplas abas e a ordem canônica'
    );

    $template = $xlsx->read($service->template(1));
    $assert(
        array_keys($template) === array_values($labels)
        && (string) ($template['Dados Empresa'][2][1] ?? '') === '1'
        && count($template['Newsic - Ramais']) === 1
        && count($template['Newbot - Supervisores']) === 1,
        'modelo oficial tem as 16 abas, cabeçalhos e ID da empresa, sem linhas de dados pré-preenchidas nos subtipo'
    );

    $rowsFromGrid = static function (array $grid): array {
        $headers = array_values($grid[1] ?? []);
        $rows = [];
        foreach ($grid as $lineNumber => $cells) {
            if ($lineNumber === 1) {
                continue;
            }
            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = (string) ($cells[$index + 1] ?? '');
            }
            if (array_filter($row, static fn (string $value): bool => $value !== '') !== []) {
                $rows[] = $row;
            }
        }

        return [$headers, $rows];
    };
    $makeSheet = static function (string $section, array $rows = []): array {
        return [
            'name' => CompanySpreadsheetSchema::sectionLabels()[$section],
            'headers' => CompanySpreadsheetSchema::headers($section),
            'rows' => $rows,
            'types' => [],
            'validations' => [],
        ];
    };
    $blankRow = static fn (string $section): array => array_fill_keys(CompanySpreadsheetSchema::headers($section), '');

    // Atualiza um ramal existente e cria uma instância + ramal novo em abas separadas.
    [$extensionHeaders, $extensionRows] = $rowsFromGrid($sheets['Newsic - Ramais']);
    $extensionRows[0]['Endereço IP'] = '10.0.0.111';
    $extensionRows[0]['Observações'] = CompanySpreadsheetSchema::CLEAR_VALUE;
    $newInstance = $blankRow('newsic_instances');
    $newInstance['Referência da instância'] = 'novo-pbx-secundario';
    $newInstance['Nome do servidor'] = 'PBX secundário';
    $newInstance['Status'] = 'ativo';
    $newExtension = $blankRow('newsic_extensions');
    $newExtension['Referência da instância'] = 'novo-pbx-secundario';
    $newExtension['Número do ramal'] = '101';
    $newExtension['Endereço IP'] = '10.0.0.201';
    $newExtension['Status'] = 'ativo';
    $newsicImport = $xlsx->create([
        $makeSheet('newsic_instances', [$newInstance]),
        $makeSheet('newsic_extensions', [$extensionRows[0], $newExtension]),
    ]);
    $summary = $service->import(1, $newsicImport, ['newsic_instances', 'newsic_extensions']);
    $assert($summary['created'] === 2 && $summary['updated'] >= 1, 'Newsic cria instância/ramal e atualiza o ramal explicitamente enviado');
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM newsic_instances WHERE company_id = 1')->fetchColumn() === 2,
        'múltiplas instâncias Newsic da empresa são preservadas'
    );
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM newsic_extensions')->fetchColumn() === 3
        && (int) $pdo->query('SELECT COUNT(*) FROM newsic_extensions WHERE id = ' . $secondExtensionId)->fetchColumn() === 1,
        'ramal ausente na planilha permanece no banco'
    );
    $updatedExtension = $pdo->prepare('SELECT ip_address, notes, registration_password_encrypted FROM newsic_extensions WHERE id = :id');
    $updatedExtension->execute(['id' => $firstExtensionId]);
    $updated = $updatedExtension->fetch();
    $assert(
        $updated['ip_address'] === '10.0.0.111'
        && $updated['notes'] === null
        && $updated['registration_password_encrypted'] === $extensionSecret,
        'campos selecionados mudam, marcador limpa campo anulável e senha criptografada permanece intacta'
    );
    $newExtensionRow = $pdo->query(
        "SELECT e.extension_number, n.server_name
         FROM newsic_extensions e JOIN newsic_instances n ON n.id = e.newsic_instance_id
         WHERE e.ip_address = '10.0.0.201'"
    )->fetch();
    $assert(
        is_array($newExtensionRow) && $newExtensionRow['server_name'] === 'PBX secundário',
        'ramal fica associado à nova instância pela referência estável entre abas'
    );

    $pdo->exec("UPDATE newsic_instances SET notes = 'Nota manual da instância' WHERE server_name = 'PBX secundário'");
    $pdo->exec("UPDATE newsic_extensions SET notes = 'Nota manual do ramal' WHERE ip_address = '10.0.0.201'");
    $newsicRepeat = $service->import(1, $newsicImport, ['newsic_instances', 'newsic_extensions']);
    $assert(
        $newsicRepeat['created'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM newsic_instances WHERE company_id = 1')->fetchColumn() === 2
        && (int) $pdo->query('SELECT COUNT(*) FROM newsic_extensions')->fetchColumn() === 3,
        'reimportar a mesma planilha Newsic reconhece instância e ramal criados, sem duplicar'
    );
    $assert(
        (string) $pdo->query("SELECT notes FROM newsic_instances WHERE server_name = 'PBX secundário'")->fetchColumn() === 'Nota manual da instância'
        && (string) $pdo->query("SELECT notes FROM newsic_extensions WHERE ip_address = '10.0.0.201'")->fetchColumn() === 'Nota manual do ramal',
        'células vazias em referências novo-* preservam valores existentes durante reimportação'
    );

    // Atualiza administrador existente, cria uma instância Newbot e canal ligado a ela.
    [$adminHeaders, $adminRows] = $rowsFromGrid($sheets['Newbot - Administradores']);
    $adminRows[0]['Nome do administrador'] = 'Administrador atualizado pelo XLSX';
    $adminRows[0]['Login do supervisor'] = 'supervisor.bot.atualizado';
    $adminRows[0]['E-mail do supervisor'] = 'supervisor.bot.atualizado@example.invalid';
    $newAdminRow = $blankRow('newbot_administrators');
    $newAdminRow['Referência da instância'] = 'id:1';
    $newAdminRow['Login do administrador'] = 'admin-sem-supervisor';
    $newAdminRow['Nome do administrador'] = 'Administrador sem supervisor';
    $newAdminRow['E-mail do administrador'] = 'admin-sem-supervisor@example.invalid';
    $adminRows[] = $newAdminRow;
    $newBotInstance = $blankRow('newbot_instances');
    $newBotInstance['Referência da instância'] = 'novo-bot-secundario';
    $newBotInstance['Nome da instância'] = 'Bot secundário';
    $newBotInstance['Status'] = 'ativo';
    $newChannel = $blankRow('newbot_channels');
    $newChannel['Referência da instância'] = 'novo-bot-secundario';
    $newChannel['ID externo do canal'] = 'channel-201';
    $newChannel['Nome do canal'] = 'WhatsApp secundário';
    $newChannel['Status'] = 'ativo';
    $newbotImport = $xlsx->create([
        $makeSheet('newbot_instances', [$newBotInstance]),
        $makeSheet('newbot_channels', [$newChannel]),
        $makeSheet('newbot_administrators', $adminRows),
    ]);
    $newbotSummary = $service->import(
        1,
        $newbotImport,
        ['newbot_instances', 'newbot_channels', 'newbot_administrators']
    );
    $assert($newbotSummary['created'] === 3 && $newbotSummary['updated'] >= 1, 'Newbot cria instância/canal/administrador sem supervisor e atualiza administrador em abas próprias');
    $adminCheck = $pdo->query(
        "SELECT a.name, a.password_encrypted, a.supervisor_login, a.supervisor_email, i.instance_name
         FROM newbot_administrators a
         JOIN newbot_instances i ON i.id = a.newbot_instance_id
         WHERE a.login = 'admin-bot'"
    )->fetch();
    $assert(
        $adminCheck['name'] === 'Administrador atualizado pelo XLSX'
        && $adminCheck['password_encrypted'] === $newbotSecret
        && $adminCheck['instance_name'] === 'Bot principal'
        && $adminCheck['supervisor_login'] === 'supervisor.bot.atualizado'
        && $adminCheck['supervisor_email'] === 'supervisor.bot.atualizado@example.invalid',
        'aba de administradores mantém importação/exportação dos campos legados e preserva senha/vínculo'
    );
    $newAdminCheck = $pdo->query(
        "SELECT supervisor_login, supervisor_email FROM newbot_administrators WHERE login = 'admin-sem-supervisor'"
    )->fetch();
    $assert(
        is_array($newAdminCheck)
        && $newAdminCheck['supervisor_login'] === null
        && $newAdminCheck['supervisor_email'] === null,
        'importação XLSX de administrador sem dados de supervisor deixa colunas opcionais em NULL'
    );
    $newbotChannelCheck = $pdo->query(
        "SELECT c.channel_name, i.instance_name
         FROM newbot_channels c JOIN newbot_instances i ON i.id = c.newbot_instance_id
         WHERE c.external_id = 'channel-201'"
    )->fetch();
    $assert(
        $newbotChannelCheck['channel_name'] === 'WhatsApp secundário'
        && $newbotChannelCheck['instance_name'] === 'Bot secundário',
        'canal Newbot é associado à instância criada em outra aba'
    );

    $pdo->exec("UPDATE newbot_instances SET notes = 'Nota manual da instância Bot' WHERE instance_name = 'Bot secundário'");
    $pdo->exec("UPDATE newbot_channels SET notes = 'Nota manual do canal' WHERE external_id = 'channel-201'");
    $newbotRepeat = $service->import(
        1,
        $newbotImport,
        ['newbot_instances', 'newbot_channels', 'newbot_administrators']
    );
    $assert(
        $newbotRepeat['created'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM newbot_instances WHERE company_id = 1')->fetchColumn() === 2
        && (int) $pdo->query('SELECT COUNT(*) FROM newbot_channels')->fetchColumn() === 2,
        'reimportar a mesma planilha Newbot reconhece instância e canal criados, sem duplicar'
    );
    $assert(
        (string) $pdo->query("SELECT notes FROM newbot_instances WHERE instance_name = 'Bot secundário'")->fetchColumn() === 'Nota manual da instância Bot'
        && (string) $pdo->query("SELECT notes FROM newbot_channels WHERE external_id = 'channel-201'")->fetchColumn() === 'Nota manual do canal',
        'campos vazios não limpam dados após reimportar instância ou canal Newbot'
    );

    // Uma identidade parcial precisa ser reconhecida, mas nunca pode escolher entre duplicados.
    $partialSupervisor = $blankRow('newbot_supervisors');
    $partialSupervisor['Referência da instância'] = 'id:1';
    $partialSupervisor['Nome do supervisor'] = 'Supervisor Bot';
    $partialSupervisor['Observação'] = 'Atualizado pela identidade parcial';
    $partialWorkbook = $xlsx->create([$makeSheet('newbot_supervisors', [$partialSupervisor])]);
    $partialResult = $service->import(1, $partialWorkbook, ['newbot_supervisors']);
    $assert(
        $partialResult['updated'] === 1
        && (string) $pdo->query('SELECT notes FROM newbot_supervisors WHERE id = 1')->fetchColumn()
            === 'Atualizado pela identidade parcial',
        'identidade parcial única atualiza o registro correto'
    );

    $pdo->prepare(
        'INSERT INTO newbot_supervisors
            (newbot_instance_id, name, login, email, created_at, updated_at)
         VALUES (1, :name, :login, :email, :created_at, :updated_at)'
    )->execute([
        'name' => 'Outro Supervisor',
        'login' => 'outro.supervisor',
        'email' => 'supervisor@example.invalid',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $ambiguousSupervisor = $blankRow('newbot_supervisors');
    $ambiguousSupervisor['Referência da instância'] = 'id:1';
    $ambiguousSupervisor['E-mail'] = 'supervisor@example.invalid';
    $ambiguousSupervisor['Observação'] = 'Não deve atualizar ninguém';
    $ambiguousWorkbook = $xlsx->create([$makeSheet('newbot_supervisors', [$ambiguousSupervisor])]);
    try {
        $service->import(1, $ambiguousWorkbook, ['newbot_supervisors']);
        $assert(false, 'identidade parcial ambígua deveria ser rejeitada');
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), 'corresponde a mais de um registro'),
            'identidade parcial ambígua exige ID explícito'
        );
    }
    $assert(
        (string) $pdo->query('SELECT notes FROM newbot_supervisors WHERE id = 1')->fetchColumn()
            === 'Atualizado pela identidade parcial',
        'ambiguidade não altera o supervisor original'
    );

    // Um ID de ramal existente não pode ser reaproveitado com referência a outra instância.
    $crossInstanceRow = $extensionRows[0];
    $crossInstanceRow['Referência da instância'] = 'id:2';
    $crossInstanceRow['Endereço IP'] = '10.0.0.222';
    $crossInstanceWorkbook = $xlsx->create([
        $makeSheet('newsic_extensions', [$crossInstanceRow]),
    ]);
    try {
        $service->import(1, $crossInstanceWorkbook, ['newsic_extensions']);
        $assert(false, 'um registro não pode ser associado a outra instância por alteração de referência');
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), 'não pertence à empresa ou instância indicada'),
            'o importador rejeita vínculo entre ID de filho e instância pai divergente'
        );
    }
    $assert(
        (string) $pdo->query('SELECT ip_address FROM newsic_extensions WHERE id = ' . $firstExtensionId)->fetchColumn() === '10.0.0.111',
        'tentativa de trocar instância pai não altera o registro original'
    );

    // Importa uma linha de cada subtipo restante, sempre pela aba PT-BR correspondente.
    foreach ([
        'newsic_trunks',
        'newsic_ura',
        'newsic_routings',
        'newsic_networks',
        'newbot_responsibles',
        'newbot_authentications',
        'newbot_integrations',
        'newbot_attendants',
        'newbot_supervisors',
    ] as $childSection) {
        [$childHeaders, $childRows] = $rowsFromGrid($sheets[CompanySpreadsheetSchema::sectionLabels()[$childSection]]);
        $assert(count($childRows) === 1, 'exportação fornece registro para importação: ' . $childSection);
        $notesHeader = CompanySpreadsheetSchema::fieldLabel($childSection, 'notes');
        $childRows[0][$notesHeader] = 'Atualizado pela aba ' . CompanySpreadsheetSchema::sectionLabels()[$childSection];
        $childWorkbook = $xlsx->create([$makeSheet($childSection, [$childRows[0]])]);
        $childResult = $service->import(1, $childWorkbook, [$childSection]);
        $assert($childResult['updated'] === 1, 'importação atualiza o subtipo sem trocar a instância pai: ' . $childSection);
    }

    $orphanCheck = $pdo->query(
        "SELECT COUNT(*) FROM newsic_extensions WHERE newsic_instance_id = 1 AND id = " . $firstExtensionId
    )->fetchColumn();
    $assert((int) $orphanCheck === 1, 'importações em outras abas não movem registros entre instâncias');

    // Atualiza e cria linha Newvoz sem remover linhas omitidas.
    [$newvozHeaders, $newvozRows] = $rowsFromGrid($sheets['Newvoz - Linhas']);
    $newvozRows[0]['Observações'] = 'Observação atualizada pelo XLSX';
    $newvozNewLine = $blankRow('newvoz_lines');
    $newvozNewLine['Número telefônico'] = '+55 21 3000-2000';
    $newvozNewLine['Ramal'] = '2000';
    $newvozNewLine['Operadora'] = 'Operadora Teste';
    $newvozNewLine['Plano'] = 'Corporativo';
    $newvozNewLine['Limite de minutos'] = '700';
    $newvozNewLine['Vencimento'] = '2027-02-10';
    $newvozNewLine['Status'] = 'ativo';
    $newvozWorkbook = $xlsx->create([
        $makeSheet('newvoz_lines', [$newvozRows[0], $newvozNewLine]),
    ]);
    $newvozSummary = $service->import(1, $newvozWorkbook, ['newvoz_lines']);
    $assert($newvozSummary['created'] === 1 && $newvozSummary['updated'] === 1, 'Newvoz atualiza a linha existente e cria nova');
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM newvoz_lines WHERE company_id = 1')->fetchColumn() === 2
        && (string) $pdo->query("SELECT notes FROM newvoz_lines WHERE phone_number = '+55 21 3000-1000'")->fetchColumn() === 'Observação atualizada pelo XLSX',
        'linhas Newvoz continuam vinculadas à empresa e omissões não removem registros'
    );

    $pdo->exec("UPDATE newvoz_lines SET notes = 'Nota manual da linha' WHERE phone_number = '+55 21 3000-2000'");
    $newvozRepeat = $service->import(1, $newvozWorkbook, ['newvoz_lines']);
    $assert(
        $newvozRepeat['created'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM newvoz_lines WHERE company_id = 1')->fetchColumn() === 2
        && (string) $pdo->query("SELECT notes FROM newvoz_lines WHERE phone_number = '+55 21 3000-2000'")->fetchColumn() === 'Nota manual da linha',
        'reimportação Newvoz reconhece a linha pelo telefone e preserva células vazias'
    );

    // Abas presentes, mas não selecionadas, são validadas e não aplicadas.
    [$companyHeaders, $companyRows] = $rowsFromGrid($sheets['Dados Empresa']);
    $companyRows[0]['Razão social / Nome'] = 'Empresa alterada só pela aba cadastral';
    [$newsicInstanceHeaders, $newsicInstanceRows] = $rowsFromGrid($sheets['Newsic - Instâncias']);
    $newsicInstanceRows[0]['Nome do servidor'] = 'ALTERAÇÃO NÃO SELECIONADA';
    $selectedOnlyWorkbook = $xlsx->create([
        $makeSheet('company', $companyRows),
        $makeSheet('newsic_instances', $newsicInstanceRows),
    ]);
    $service->import(1, $selectedOnlyWorkbook, ['company']);
    $assert(
        (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn() === 'Empresa alterada só pela aba cadastral'
        && (string) $pdo->query('SELECT server_name FROM newsic_instances WHERE id = 1')->fetchColumn() === 'PBX principal',
        'somente a aba selecionada é aplicada'
    );

    // Cabeçalho em inglês/chave de banco não é aceito como modelo oficial.
    $invalidHeaders = CompanySpreadsheetSchema::headers('newsic_instances');
    $invalidHeaders[2] = 'server_name';
    $invalidModel = $xlsx->create([[
        'name' => 'Newsic - Instâncias',
        'headers' => $invalidHeaders,
        'rows' => [],
        'types' => [],
        'validations' => [],
    ]]);
    try {
        $service->import(1, $invalidModel, ['newsic_instances']);
        $assert(false, 'modelo com cabeçalho em inglês deveria ser rejeitado');
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), 'Nome do servidor')
            && str_contains($exception->getMessage(), 'PT-BR'),
            'importador rejeita cabeçalho não canônico e identifica o título esperado'
        );
    }

    // Rollback: atualização cadastral não pode sobreviver a erro posterior em aba de ramais.
    $companyRows[0]['Razão social / Nome'] = 'Nome que deve sofrer rollback';
    $badExtension = $blankRow('newsic_extensions');
    $badExtension['Referência da instância'] = 'id:1';
    $badExtension['ID do registro'] = '999999';
    $badExtension['Número do ramal'] = 'ramal-inexistente';
    $rollbackWorkbook = $xlsx->create([
        $makeSheet('company', $companyRows),
        $makeSheet('newsic_extensions', [$badExtension]),
    ]);
    $nameBeforeRollback = (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn();
    try {
        $service->import(1, $rollbackWorkbook, ['company', 'newsic_extensions']);
        $assert(false, 'ID de ramal inexistente deveria abortar a importação');
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), 'Aba "Newsic - Ramais", linha 2:')
            && str_contains($exception->getMessage(), 'não pertence à empresa ou instância'),
            'erro de vínculo inválido identifica aba e linha do modelo PT-BR'
        );
    }
    $assert(
        (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn() === $nameBeforeRollback
        && !$pdo->inTransaction(),
        'falha em aba posterior reverte também a atualização cadastral anterior'
    );

    // A compatibilidade com o contrato antigo em inglês é intencionalmente rejeitada.
    $oldWorkbook = $xlsx->create([[
        'name' => 'Newsic',
        'headers' => ['record_type', 'instance_ref', 'record_id'],
        'rows' => [],
        'types' => [],
        'validations' => [],
    ]]);
    try {
        $service->import(1, $oldWorkbook, ['newsic_instances']);
        $assert(false, 'aba antiga deveria ser rejeitada');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'Aba não reconhecida'), 'nome de aba legado não é aceito');
    }

    try {
        $service->import(1, 'arquivo-nao-xlsx', ['company']);
        $assert(false, 'arquivo inválido deveria ser rejeitado');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'XLSX'), 'arquivo inválido gera erro claro de formato');
    }

    try {
        $service->export(1, []);
        $assert(false, 'exportação sem abas deveria ser rejeitada');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'ao menos uma aba'), 'exportação exige ao menos uma aba');
    }

    try {
        $service->import(1, $allExport['content'], ['secao-inexistente']);
        $assert(false, 'seleção de aba desconhecida deveria ser rejeitada');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'aba desconhecida'), 'seleção desconhecida é rejeitada');
    }

    $pdo = null;
    echo "OK: XLSX PT-BR com 16 abas, seleção individual/Tudo, mapeamento canônico, vínculos entre abas, preservação de omissões, rejeição de modelo inválido, credenciais omitidas, transação e rollback.\n";
} finally {
    $_SESSION = $previousSession;
    if ($previousRemoteAddress === null) {
        unset($_SERVER['REMOTE_ADDR']);
    } else {
        $_SERVER['REMOTE_ADDR'] = $previousRemoteAddress;
    }
}
