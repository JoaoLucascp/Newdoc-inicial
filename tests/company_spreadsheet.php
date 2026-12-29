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
    $user = $pdo->prepare(
        'INSERT INTO users (id, name, email, password_hash, role, active, created_at, updated_at)
         VALUES (1, :name, :email, :password_hash, :role, 1, :created_at, :updated_at)'
    );
    $user->execute([
        'name' => 'Administrador XLSX',
        'email' => 'xlsx@example.invalid',
        'password_hash' => 'hash-de-teste',
        'role' => 'admin',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $company = $pdo->prepare(
        "INSERT INTO companies (id, name, cnpj, contract_status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 'Empresa XLSX', '12345678000199', 'ativo', :created_at, :updated_at, 1, 1)"
    );
    $company->execute(['created_at' => $now, 'updated_at' => $now]);

    $newsicSecret = 'NEWSIC_SECRET_MUST_NOT_EXPORT';
    $extensionSecret = 'EXTENSION_SECRET_MUST_NOT_EXPORT';
    $newbotSecret = 'NEWBOT_SECRET_MUST_NOT_EXPORT';

    $newsic = $pdo->prepare(
        'INSERT INTO newsic_instances
            (id, company_id, server_name, web_username, web_password_encrypted, ssh_password_encrypted,
             status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 1, :server_name, :web_username, :web_password, :ssh_password,
                 :status, :created_at, :updated_at, 1, 1)'
    );
    $newsic->execute([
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

    $newbot = $pdo->prepare(
        'INSERT INTO newbot_instances (id, company_id, instance_name, status, created_at, updated_at, created_by, updated_by)
         VALUES (1, 1, :instance_name, :status, :created_at, :updated_at, 1, 1)'
    );
    $newbot->execute([
        'instance_name' => 'Bot principal',
        'status' => 'ativo',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $admin = $pdo->prepare(
        'INSERT INTO newbot_administrators
            (newbot_instance_id, login, password_encrypted, name, created_at, updated_at)
         VALUES (1, :login, :password, :name, :created_at, :updated_at)'
    );
    $admin->execute([
        'login' => 'admin-bot',
        'password' => $newbotSecret,
        'name' => 'Administrador Bot',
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

    $allExport = $service->export(1, ['company', 'newsic', 'newbot', 'newvoz']);
    $assert(str_starts_with($allExport['content'], "PK"), 'exportação gera um pacote ZIP/XLSX');
    $assert(
        !str_contains($allExport['content'], $newsicSecret)
        && !str_contains($allExport['content'], $extensionSecret)
        && !str_contains($allExport['content'], $newbotSecret)
        && !str_contains($allExport['content'], 'SSH_SECRET_MUST_NOT_EXPORT')
        && !str_contains($allExport['content'], 'SECOND_EXTENSION_SECRET'),
        'nenhuma credencial aparece no XLSX'
    );
    $sheets = $xlsx->read($allExport['content']);
    $assert(
        array_keys($sheets) === ['Informações cadastrais', 'Newsic', 'Newbot', 'Newvoz'],
        'exportação completa contém exatamente as quatro abas oficiais na ordem prevista'
    );
    $assert(count($sheets['Informações cadastrais']) >= 2, 'aba cadastral contém o cabeçalho e uma linha de dados');
    $assert(count($sheets['Newsic']) >= 4, 'aba Newsic mantém instância e ramais vinculados');
    $assert(count($sheets['Newbot']) >= 3, 'aba Newbot mantém instância e administrador sem senha');
    $assert(count($sheets['Newvoz']) >= 2, 'aba Newvoz contém a linha vinculada à empresa');

    $onlyNewsic = $service->export(1, ['newsic']);
    $onlyNewsicSheets = $xlsx->read($onlyNewsic['content']);
    $assert(array_keys($onlyNewsicSheets) === ['Newsic'], 'exportação seletiva gera somente a aba selecionada');

    $template = $xlsx->read($service->template(1));
    $assert(
        array_keys($template) === ['Informações cadastrais', 'Newsic', 'Newbot', 'Newvoz']
        && (string) ($template['Informações cadastrais'][2][1] ?? '') === '1'
        && count($template['Newsic']) === 1,
        'modelo oficial tem quatro abas vazias e identifica a empresa selecionada'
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
    $newsicGrid = $sheets['Newsic'];
    [$newsicHeaders, $newsicRows] = $rowsFromGrid($newsicGrid);
    $parentRows = array_values(array_filter($newsicRows, static fn (array $row): bool => $row['record_type'] === 'instance'));
    $extensionRows = array_values(array_filter($newsicRows, static fn (array $row): bool => $row['record_type'] === 'extensions'));
    $assert(count($parentRows) === 1 && count($extensionRows) === 2, 'exportação representa a instância e os dois ramais como linhas relacionais');

    $extensionRows[0]['ip_address'] = '10.0.0.111';
    $extensionRows[0]['notes'] = CompanySpreadsheetSchema::CLEAR_VALUE;

    $newInstance = array_fill_keys($newsicHeaders, '');
    $newInstance['record_type'] = 'instance';
    $newInstance['instance_ref'] = 'novo-pbx-secundario';
    $newInstance['server_name'] = 'PBX secundário';
    $newInstance['status'] = 'ativo';

    $newExtension = array_fill_keys($newsicHeaders, '');
    $newExtension['record_type'] = 'extensions';
    $newExtension['instance_ref'] = 'novo-pbx-secundario';
    $newExtension['extension_number'] = '201';
    $newExtension['ip_address'] = '10.0.0.201';
    $newExtension['status'] = 'ativo';

    $importWorkbook = $xlsx->create([[
        'name' => 'Newsic',
        'headers' => $newsicHeaders,
        'rows' => [$parentRows[0], $extensionRows[0], $newInstance, $newExtension],
        'types' => [],
        'validations' => [],
    ]]);
    $summary = $service->import(1, $importWorkbook, ['newsic']);
    $assert($summary['created'] === 2 && $summary['updated'] >= 1, 'importação cria instância/ramal e atualiza somente a linha enviada');
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM newsic_instances WHERE company_id = 1')->fetchColumn() === 2,
        'múltiplas instâncias ativas da mesma empresa são preservadas'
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
         WHERE e.extension_number = '201'"
    )->fetch();
    $assert(
        is_array($newExtensionRow)
        && $newExtensionRow['server_name'] === 'PBX secundário',
        'novo ramal fica associado à nova instância indicada pela referência estável'
    );
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM newsic_instances WHERE status = 'ativo'")->fetchColumn() === 2,
        'duas instâncias Newsic podem permanecer ativas'
    );

    [$newbotHeaders, $newbotRows] = $rowsFromGrid($sheets['Newbot']);
    $newbotParentRows = array_values(array_filter($newbotRows, static fn (array $row): bool => $row['record_type'] === 'instance'));
    $newbotAdminRows = array_values(array_filter($newbotRows, static fn (array $row): bool => $row['record_type'] === 'administrators'));
    $newbotAdminRows[0]['name'] = 'Administrador atualizado pelo XLSX';

    $newbotParent = array_fill_keys($newbotHeaders, '');
    $newbotParent['record_type'] = 'instance';
    $newbotParent['instance_ref'] = 'novo-bot-secundario';
    $newbotParent['instance_name'] = 'Bot secundário';
    $newbotParent['status'] = 'ativo';

    $newbotChannel = array_fill_keys($newbotHeaders, '');
    $newbotChannel['record_type'] = 'channels';
    $newbotChannel['instance_ref'] = 'novo-bot-secundario';
    $newbotChannel['channel_name'] = 'WhatsApp';
    $newbotChannel['external_id'] = 'channel-201';
    $newbotChannel['status'] = 'ativo';

    $newbotWorkbook = $xlsx->create([[
        'name' => 'Newbot',
        'headers' => $newbotHeaders,
        'rows' => [$newbotParentRows[0], $newbotAdminRows[0], $newbotParent, $newbotChannel],
        'types' => [],
        'validations' => [],
    ]]);
    $newbotSummary = $service->import(1, $newbotWorkbook, ['newbot']);
    $assert($newbotSummary['created'] === 2 && $newbotSummary['updated'] >= 1, 'Newbot importa nova instância/canal e atualiza administrador existente');
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM newbot_instances WHERE company_id = 1 AND status = 'ativo'")->fetchColumn() === 2,
        'Newbot mantém múltiplas instâncias ativas para a mesma empresa'
    );
    $adminCheck = $pdo->query(
        "SELECT a.name, a.password_encrypted, i.instance_name
         FROM newbot_administrators a
         JOIN newbot_instances i ON i.id = a.newbot_instance_id
         WHERE a.login = 'admin-bot'"
    )->fetch();
    $assert(
        $adminCheck['name'] === 'Administrador atualizado pelo XLSX'
        && $adminCheck['password_encrypted'] === $newbotSecret
        && $adminCheck['instance_name'] === 'Bot principal',
        'Newbot atualiza campos comuns sem tocar na senha criptografada'
    );
    $newbotChannelCheck = $pdo->query(
        "SELECT c.channel_name, i.instance_name
         FROM newbot_channels c JOIN newbot_instances i ON i.id = c.newbot_instance_id
         WHERE c.external_id = 'channel-201'"
    )->fetch();
    $assert(
        $newbotChannelCheck['channel_name'] === 'WhatsApp'
        && $newbotChannelCheck['instance_name'] === 'Bot secundário',
        'canal Newbot é associado à instância indicada'
    );

    [$newvozHeaders, $newvozRows] = $rowsFromGrid($sheets['Newvoz']);
    $newvozRows[0]['notes'] = 'Observação atualizada pelo XLSX';
    $newvozNewLine = array_fill_keys($newvozHeaders, '');
    $newvozNewLine['phone_number'] = '+55 21 3000-2000';
    $newvozNewLine['extension'] = '2000';
    $newvozNewLine['carrier'] = 'Operadora Teste';
    $newvozNewLine['plan'] = 'Corporativo';
    $newvozNewLine['minute_limit'] = '700';
    $newvozNewLine['due_date'] = '2027-02-10';
    $newvozNewLine['status'] = 'ativo';
    $newvozWorkbook = $xlsx->create([[
        'name' => 'Newvoz',
        'headers' => $newvozHeaders,
        'rows' => [$newvozRows[0], $newvozNewLine],
        'types' => [],
        'validations' => [],
    ]]);
    $newvozSummary = $service->import(1, $newvozWorkbook, ['newvoz']);
    $assert($newvozSummary['created'] === 1 && $newvozSummary['updated'] === 1, 'Newvoz atualiza linha existente e cria nova');
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM newvoz_lines WHERE company_id = 1')->fetchColumn() === 2
        && (string) $pdo->query("SELECT notes FROM newvoz_lines WHERE phone_number = '+55 21 3000-1000'")->fetchColumn() === 'Observação atualizada pelo XLSX',
        'linhas Newvoz permanecem vinculadas à empresa e omissões não removem registros'
    );

    // Apenas as abas selecionadas podem alterar dados; as demais continuam validadas, mas não aplicadas.
    [$companyHeadersForSelection, $companyRowsForSelection] = $rowsFromGrid($sheets['Informações cadastrais']);
    $companyRowsForSelection[0]['name'] = 'Empresa atualizada somente pela aba cadastral';

    [$newsicHeadersForSelection, $newsicRowsForSelection] = $rowsFromGrid($sheets['Newsic']);
    $newsicParentForSelection = array_values(array_filter(
        $newsicRowsForSelection,
        static fn (array $row): bool => $row['record_type'] === 'instance'
    ))[0];
    $newsicParentForSelection['server_name'] = 'NOME QUE NAO DEVE SER APLICADO';

    $selectedOnlyWorkbook = $xlsx->create([
        [
            'name' => 'Informações cadastrais',
            'headers' => $companyHeadersForSelection,
            'rows' => $companyRowsForSelection,
            'types' => [],
            'validations' => [],
        ],
        [
            'name' => 'Newsic',
            'headers' => $newsicHeadersForSelection,
            'rows' => [$newsicParentForSelection],
            'types' => [],
            'validations' => [],
        ],
    ]);
    $service->import(1, $selectedOnlyWorkbook, ['company']);
    $assert(
        (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn()
            === 'Empresa atualizada somente pela aba cadastral'
        && (string) $pdo->query('SELECT server_name FROM newsic_instances WHERE id = 1')->fetchColumn()
            === 'PBX principal',
        'aba presente mas não selecionada é validada e não altera registros'
    );

    $companyGrid = $sheets['Informações cadastrais'];
    [$companyHeaders, $companyRows] = $rowsFromGrid($companyGrid);
    $companyRows[0]['name'] = 'Nome que deve sofrer rollback';
    $badNewsicRow = array_fill_keys($newsicHeaders, '');
    $badNewsicRow['record_type'] = 'extensions';
    $badNewsicRow['instance_ref'] = 'id:1';
    $badNewsicRow['record_id'] = '999999';
    $badNewsicRow['extension_number'] = 'ramal-inexistente';
    $rollbackWorkbook = $xlsx->create([
        [
            'name' => 'Informações cadastrais',
            'headers' => $companyHeaders,
            'rows' => $companyRows,
            'types' => [],
            'validations' => [],
        ],
        [
            'name' => 'Newsic',
            'headers' => $newsicHeaders,
            'rows' => [$badNewsicRow],
            'types' => [],
            'validations' => [],
        ],
    ]);
    $nameBeforeRollback = (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn();
    try {
        $service->import(1, $rollbackWorkbook, ['company', 'newsic']);
        $assert(false, 'ID de ramal inexistente deveria abortar a importação');
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), 'Aba "Newsic", linha 2:')
            && str_contains($exception->getMessage(), 'não pertence à empresa'),
            'erro de vínculo inválido identifica aba e linha da planilha'
        );
    }
    $assert(
        (string) $pdo->query('SELECT name FROM companies WHERE id = 1')->fetchColumn() === $nameBeforeRollback
        && !$pdo->inTransaction(),
        'falha em aba posterior reverte também a atualização cadastral anterior'
    );

    try {
        $service->import(1, 'arquivo-nao-xlsx', ['company']);
        $assert(false, 'arquivo inválido deveria ser rejeitado');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'XLSX'), 'arquivo inválido gera erro claro de formato');
    }

    try {
        $service->export(1, []);
        $assert(false, 'exportação sem seções deveria ser rejeitada');
    } catch (RuntimeException $exception) {
        $assert(str_contains($exception->getMessage(), 'ao menos uma seção'), 'exportação exige ao menos uma seção');
    }

    $pdo = null;
    echo "OK: XLSX nativo, quatro abas, exportação seletiva, segredos omitidos, instâncias/filhos associados, preservação de omissões, transação e rollback.\n";
} finally {
    $_SESSION = $previousSession;
    if ($previousRemoteAddress === null) {
        unset($_SERVER['REMOTE_ADDR']);
    } else {
        $_SERVER['REMOTE_ADDR'] = $previousRemoteAddress;
    }
}
