<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\Database;
use NewDoc\RouteGuard;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-test-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário de testes.');
}
$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
putenv('DB_PATH=' . $databasePath);
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
Database::resetConnection();

try {
    $pdo = Database::connection();
    $migrations = NewDoc\MigrationRunner::migrate($pdo);
    expect(in_array('009_newvoz_lines.sql', $migrations, true), 'A migration 009_newvoz_lines.sql deveria ser aplicada.');
    expect(in_array('018_newvoz_sip_fields.sql', $migrations, true), 'A migration 018_newvoz_sip_fields.sql deveria ser aplicada.');
    expect(in_array('019_newvoz_channels.sql', $migrations, true), 'A migration 019_newvoz_channels.sql deveria ser aplicada.');

    $now = date('Y-m-d H:i:s');
    $companyInsert = $pdo->prepare(
        'INSERT INTO companies (name, contract_status, created_at, updated_at) VALUES (:name, :status, :created_at, :updated_at)'
    );
    $companyInsert->execute(['name' => 'Empresa Newvoz', 'status' => 'ativo', 'created_at' => $now, 'updated_at' => $now]);
    $companyId = (int) $pdo->lastInsertId();

    $lineInsert = $pdo->prepare(
        'INSERT INTO newvoz_lines (company_id, phone_number, extension, carrier, plan, minute_limit, due_date, status, notes, created_at, updated_at)
         VALUES (:company_id, :phone_number, :extension, :carrier, :plan, :minute_limit, :due_date, :status, :notes, :created_at, :updated_at)'
    );
    $lineInsert->execute([
        'company_id' => $companyId,
        'phone_number' => '1133334444',
        'extension' => '100',
        'carrier' => 'Vivo',
        'plan' => 'Empresarial',
        'minute_limit' => 500,
        'due_date' => '2026-12-31',
        'status' => 'ativo',
        'notes' => 'Linha principal',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $lineId = (int) $pdo->lastInsertId();
    expect($lineId > 0, 'A linha Newvoz deveria ser criada.');
    $extraFields = $pdo->prepare('SELECT channels, sip_password_encrypted FROM newvoz_lines WHERE id = :id');
    $extraFields->execute(['id' => $lineId]);
    $extraValues = $extraFields->fetch(PDO::FETCH_ASSOC);
    expect($extraValues['channels'] === null, 'O campo Canais deve iniciar vazio, sem valor padrão.');
    expect($extraValues['sip_password_encrypted'] === null, 'A senha SIP deve iniciar vazia.');
    $largeChannels = $pdo->prepare('UPDATE newvoz_lines SET channels = :channels WHERE id = :id');
    $largeChannels->execute(['channels' => PHP_INT_MAX, 'id' => $lineId]);
    $largeChannelsRead = $pdo->prepare('SELECT channels FROM newvoz_lines WHERE id = :id');
    $largeChannelsRead->execute(['id' => $lineId]);
    expect((int) $largeChannelsRead->fetchColumn() === PHP_INT_MAX, 'Canais deve aceitar o maior inteiro suportado pelo PHP e SQLite.');
    $sipSecret = 'Senha SIP de teste @2026';
    $encryptedSip = \NewDoc\CredentialCipher::encrypt($sipSecret);
    $saveSip = $pdo->prepare('UPDATE newvoz_lines SET sip_password_encrypted = :secret WHERE id = :id');
    $saveSip->execute(['secret' => $encryptedSip, 'id' => $lineId]);
    $readSip = $pdo->prepare('SELECT sip_password_encrypted FROM newvoz_lines WHERE id = :id');
    $readSip->execute(['id' => $lineId]);
    $storedSip = $readSip->fetchColumn();
    expect(is_string($storedSip) && $storedSip !== $sipSecret, 'A senha SIP nunca pode ser armazenada em texto puro.');
    expect(\NewDoc\CredentialCipher::decrypt($storedSip) === $sipSecret, 'A senha SIP deve ser recuperável pela chave criptográfica.');

    $emptyPhoneRejected = false;
    try {
        $lineInsert->execute([
            'company_id' => $companyId, 'phone_number' => '', 'extension' => null, 'carrier' => null,
            'plan' => null, 'minute_limit' => null, 'due_date' => null, 'status' => 'ativo',
            'notes' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (PDOException) {
        $emptyPhoneRejected = true;
    }
    expect($emptyPhoneRejected, 'O número telefônico é obrigatório.');

    $invalidStatusRejected = false;
    try {
        $lineInsert->execute([
            'company_id' => $companyId, 'phone_number' => '11999998888', 'extension' => null, 'carrier' => null,
            'plan' => null, 'minute_limit' => null, 'due_date' => null, 'status' => 'qualquer',
            'notes' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (PDOException) {
        $invalidStatusRejected = true;
    }
    expect($invalidStatusRejected, 'O status da linha deve ser validado pelo schema.');

    $negativeMinuteRejected = false;
    try {
        $lineInsert->execute([
            'company_id' => $companyId, 'phone_number' => '11999997777', 'extension' => null, 'carrier' => null,
            'plan' => null, 'minute_limit' => -1, 'due_date' => null, 'status' => 'ativo',
            'notes' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (PDOException) {
        $negativeMinuteRejected = true;
    }
    expect($negativeMinuteRejected, 'O limite de minutos não pode ser negativo.');

    expect(RouteGuard::requirement('GET', '/newvoz') === ['newvoz', ['view']], 'GET /newvoz deve exigir newvoz:view.');
    expect(RouteGuard::requirement('GET', '/empresas/' . $companyId . '/newvoz') === ['newvoz', ['view']], 'GET /empresas/{id}/newvoz deve exigir newvoz:view.');
    expect(RouteGuard::requirement('POST', '/empresas/' . $companyId . '/newvoz') === ['newvoz', ['add']], 'POST /empresas/{id}/newvoz deve exigir newvoz:add.');
    expect(RouteGuard::requirement('POST', '/newvoz/' . $lineId) === ['newvoz', ['edit']], 'POST /newvoz/{id} deve exigir newvoz:edit.');
    expect(RouteGuard::requirement('POST', '/newvoz/' . $lineId . '/excluir') === ['newvoz', ['delete']], 'POST /newvoz/{id}/excluir deve exigir newvoz:delete.');

    Audit::record($pdo, 'criacao', 'newvoz_lines', $lineId, 'record', $companyId);
    Audit::record($pdo, 'alteracao', 'newvoz_lines', $lineId, 'phone_number', $companyId);
    Audit::record($pdo, 'exclusao', 'newvoz_lines', $lineId, 'record', $companyId);
    Audit::record($pdo, 'alteracao', 'newvoz_lines', $lineId, 'sip_password', $companyId, true);

    $auditRead = $pdo->prepare(
        "SELECT action, table_name, record_id, field_name, old_value, new_value, sensitive_field
         FROM audit_logs WHERE table_name = 'newvoz_lines' ORDER BY id"
    );
    $auditRead->execute();
    $auditRows = $auditRead->fetchAll(PDO::FETCH_ASSOC);
    expect(count($auditRows) === 4, 'Devem existir 4 registros de auditoria para newvoz_lines.');
    expect($auditRows[0]['action'] === 'criacao', 'O primeiro registro deve ser criacao.');
    expect($auditRows[1]['action'] === 'alteracao' && $auditRows[1]['field_name'] === 'phone_number', 'O segundo registro deve ser alteracao de phone_number.');
    expect($auditRows[2]['action'] === 'exclusao', 'O terceiro registro deve ser exclusao.');
    foreach (array_slice($auditRows, 0, 3) as $row) {
        expect((int) $row['sensitive_field'] === 0, 'Campos comuns de Newvoz não são sensíveis.');
    }
    expect($auditRows[3]['field_name'] === 'sip_password' && (int) $auditRows[3]['sensitive_field'] === 1, 'A senha SIP deve ser auditada sem valores e marcada como sensível.');
    expect($auditRows[3]['old_value'] === null && $auditRows[3]['new_value'] === null, 'A auditoria SIP não pode armazenar valores da senha.');

    $delete = $pdo->prepare('DELETE FROM newvoz_lines WHERE id = :id');
    $delete->execute(['id' => $lineId]);
    $count = $pdo->prepare('SELECT COUNT(*) FROM newvoz_lines WHERE id = :id');
    $count->execute(['id' => $lineId]);
    expect((int) $count->fetchColumn() === 0, 'A linha deveria ser excluída.');

    $view = file_get_contents(dirname(__DIR__) . '/resources/views/newvoz/company.php');
    expect(is_string($view) && str_contains($view, 'data-newvoz-dialog="create"'), 'A criação Newvoz deve usar modal na própria página.');
    expect(str_contains($view, 'data-newvoz-open="edit-'), 'A edição Newvoz deve abrir modal por linha.');
    expect(str_contains($view, 'data-tooltip="Somente o número telefônico é obrigatório.'), 'A regra de obrigatoriedade deve estar no tooltip informativo.');
    expect(str_contains($view, 'name="channels" type="number"') && !str_contains($view, 'name="number_of_channels"'), 'Deve existir apenas o campo Canais.');
    $pdo = null;
    Database::resetConnection();
    fwrite(STDOUT, "OK: migration 009, CRUD Newvoz, validação, permissões granulares e auditoria sem valores sensíveis.\n");
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        NewDoc\Session::destroy();
    }
    // Encerra os cursores antes de liberar as referências ao PDO.
    // No Windows, statements ainda ativos podem manter SQLite/WAL/SHM bloqueados.
    foreach ([
        $companyInsert ?? null,
        $lineInsert ?? null,
        $extraFields ?? null,
        $largeChannels ?? null,
        $largeChannelsRead ?? null,
        $saveSip ?? null,
        $readSip ?? null,
        $auditRead ?? null,
        $delete ?? null,
        $count ?? null,
    ] as $statement) {
        if ($statement instanceof PDOStatement) {
            $statement->closeCursor();
        }
    }

    unset(
        $companyInsert,
        $lineInsert,
        $extraFields,
        $largeChannels,
        $largeChannelsRead,
        $saveSip,
        $readSip,
        $auditRead,
        $delete,
        $count,
        $statement,
        $extraValues,
        $storedSip,
        $auditRows,
        $view
    );

    // A conexão estática e a variável local precisam ser liberadas.
    Database::resetConnection();
    unset($pdo);
    gc_collect_cycles();
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}
