<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CredentialCipher;
use NewDoc\MigrationRunner;
use NewDoc\NewsicRecordDelete;

$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Falha exclusão de Direcionamentos e URA: ' . $label);
    }
};
$reject = static function (callable $action) use ($assert): void {
    $failed = false;
    try {
        $action();
    } catch (RuntimeException) {
        $failed = true;
    }
    $assert($failed, 'operação inválida recusada');
};
$previousKey = getenv('CREDENTIALS_KEY');
$previousSession = $_SESSION ?? [];
try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $_SESSION = ['user' => ['id' => 1, 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    MigrationRunner::migrate($pdo);
    $ts = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Teste','exclusao-grade@example.invalid','hash-ficticio','technician','$ts','$ts')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa teste','$ts','$ts')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor A','ativo','$ts','$ts'),(2,1,'Servidor B','inativo','$ts','$ts')");
    $pdo->exec("INSERT INTO newsic_routings (id,newsic_instance_id,number,name,forwarding,recording,destination,notes,created_at,updated_at) VALUES
        (1,1,'2001','A','nao','nao','','','$ts','$ts'),(2,1,'2002','B','nao','nao','','','$ts','$ts'),(3,2,'2001','C','nao','nao','','','$ts','$ts')");
    $pdo->exec("INSERT INTO newsic_ura_options (id,newsic_instance_id,ura_type,option,schedule,recording,destination,notes,created_at,updated_at) VALUES
        (1,1,'Principal','1 - Vendas','','','','','$ts','$ts'),(2,1,'Principal','2 - Suporte','','','','','$ts','$ts'),(3,2,'Principal','1 - Vendas','','','','','$ts','$ts')");
    $count = static fn (string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();

    $reject(static fn () => new NewsicRecordDelete($pdo, 'extensions'));
    $routings = new NewsicRecordDelete($pdo, 'routings');
    $ura = new NewsicRecordDelete($pdo, 'ura_options');

    $draft = $routings->preview(1, ['1', '2']);
    $assert(count($draft['rows']) === 2 && array_keys($draft['rows'][0]) === ['id', 'label'] && $draft['rows'][0]['label'] === '2001', 'prévia de direcionamentos só com id e rótulo');
    $assert($count('newsic_routings') === 3, 'prévia não exclui');
    $reject(static fn () => $routings->commit(1, $draft['sealed']));
    $reject(static fn () => $routings->preview(1, [1, 3]));
    $reject(static fn () => $routings->preview(1, []));
    $reject(static fn () => $routings->preview(1, [1, 1]));
    $reject(static fn () => $routings->preview(1, [true]));
    $reject(static fn () => $routings->commit(2, $draft['sealed'], true));
    $reject(static fn () => $ura->commit(1, $draft['sealed'], true));
    $_SESSION['user']['id'] = 2;
    $reject(static fn () => $routings->commit(1, $draft['sealed'], true));
    $_SESSION['user'] = ['id' => 1, 'role' => 'viewer'];
    $reject(static fn () => $routings->preview(1, [1]));
    $_SESSION['user']['role'] = 'technician';
    $expired = json_decode(CredentialCipher::decrypt($draft['sealed']), true, 16, JSON_THROW_ON_ERROR);
    $expired['expires'] = time() - 1;
    $reject(static fn () => $routings->commit(1, CredentialCipher::encrypt(json_encode($expired, JSON_THROW_ON_ERROR)), true));
    $pdo->exec("UPDATE newsic_routings SET notes = 'alterado' WHERE id = 1");
    $reject(static fn () => $routings->commit(1, $draft['sealed'], true));
    $assert($count('newsic_routings') === 3, 'alteração após a prévia bloqueia a exclusão');

    $draft = $routings->preview(1, [1, 2]);
    $pdo->exec("CREATE TRIGGER fail_grid_delete_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'exclusao' AND NEW.record_id = 2 BEGIN SELECT RAISE(ABORT, 'teste'); END");
    $reject(static fn () => $routings->commit(1, $draft['sealed'], true));
    $assert($count('newsic_routings') === 3 && $count('audit_logs') === 0, 'rollback dos registros e da auditoria');
    $pdo->exec('DROP TRIGGER fail_grid_delete_audit');
    $assert($routings->commit(1, $draft['sealed'], true) === 2, 'exclusão de direcionamentos confirmada');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newsic_routings WHERE id = 3')->fetchColumn() === 1, 'direcionamento de outro servidor preservado');
    $assert($count('newsic_ura_options') === 3, 'excluir direcionamentos não toca em URA');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'exclusao' AND table_name = 'newsic_routings' AND sensitive_field = 1")->fetchColumn() === 2, 'auditoria da exclusão de direcionamentos');
    $reject(static fn () => $routings->commit(1, $draft['sealed'], true));

    $uraDraft = $ura->preview(1, ['1', '2']);
    $assert($uraDraft['rows'][0]['label'] === '1 - Vendas', 'prévia de URA com o rótulo da opção');
    $reject(static fn () => $routings->commit(1, $uraDraft['sealed'], true));
    $assert($count('newsic_ura_options') === 3, 'confirmação de outra seção não exclui');
    $assert($ura->commit(1, $uraDraft['sealed'], true) === 2, 'exclusão de opções de URA confirmada');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newsic_ura_options WHERE id = 3')->fetchColumn() === 1, 'opção de outro servidor preservada');
    $assert($count('newsic_routings') === 1, 'excluir URA não toca em direcionamentos');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'exclusao' AND table_name = 'newsic_ura_options' AND sensitive_field = 1")->fetchColumn() === 2, 'auditoria da exclusão de URA');
    $pdo->exec("INSERT INTO newsic_trunks (id, newsic_instance_id, pilot_number, created_at, updated_at) VALUES (91, 1, 'T-91', '$ts', '$ts')");
    $trunks = new NewsicRecordDelete($pdo, 'trunks');
    $trunkDraft = $trunks->preview(1, [91]);
    $assert(array_keys($trunkDraft['rows'][0]) === ['id', 'pilot_number'] && $trunkDraft['rows'][0]['pilot_number'] === 'T-91', 'prévia de troncos mantém a chave pilot_number');
    $trunkPayload = json_decode(CredentialCipher::decrypt($trunkDraft['sealed']), true, 16, JSON_THROW_ON_ERROR);
    $assert(
        array_keys($trunkPayload) === ['version', 'purpose', 'user_id', 'instance_id', 'ids', 'expires', 'fingerprint']
        && $trunkPayload['purpose'] === 'delete_newsic_trunks',
        'confirmação selada de troncos mantém o formato original'
    );
    $reject(static fn () => $routings->commit(1, $trunkDraft['sealed'], true));
    $reject(static fn () => $ura->commit(1, $trunkDraft['sealed'], true));
    $assert($count('newsic_trunks') === 1, 'confirmação de troncos recusada em outras seções não exclui');
    $assert($trunks->commit(1, $trunkDraft['sealed'], true) === 1 && $count('newsic_trunks') === 0, 'troncos continuam sendo excluídos pelo serviço unificado');
    echo "OK: exclusão confirmada de direcionamentos e opções de URA, isolamento por servidor e por seção, expiração, alteração após a prévia e rollback auditado.\n";
} finally {
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
    $_SESSION = $previousSession;
}
