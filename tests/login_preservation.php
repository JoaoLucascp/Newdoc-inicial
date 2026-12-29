<?php

declare(strict_types=1);

/**
 * Logins e usuários de sistemas de clientes (Newsic e Newbot) são credenciais:
 * devem ser gravados exatamente como digitados, sem aparar espaços nem truncar.
 */

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewbotController;
use NewDoc\Controllers\NewsicController;
use NewDoc\MigrationRunner;

function loginAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Preservação de logins: ' . $message);
    }
}

function loginPost(array $fields): void
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $fields;
}

function loginExpectRedirect(NewDoc\Response $response, string $context): void
{
    loginAssert($response->status === 303, $context . ' deveria concluir com redirecionamento (status ' . $response->status . ').');
}

$previousKey = getenv('CREDENTIALS_KEY');
putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
$previousPost = $_POST;

try {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    MigrationRunner::migrate($pdo);

    $now = date('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role, active, created_at, updated_at)
         VALUES (:name, :email, :hash, :role, 1, :created, :updated)'
    )->execute([
        'name' => 'Administrador de teste',
        'email' => 'admin-logins@example.test',
        'hash' => password_hash('Senha de teste 2026', PASSWORD_DEFAULT),
        'role' => 'admin',
        'created' => $now,
        'updated' => $now,
    ]);
    $adminId = (int) $pdo->lastInsertId();
    $_SESSION = ['_csrf' => bin2hex(random_bytes(32)), 'user' => ['id' => $adminId, 'name' => 'Administrador de teste', 'role' => 'admin']];

    $companies = [];
    foreach (['Empresa Newsic', 'Empresa Newbot'] as $name) {
        $pdo->prepare(
            'INSERT INTO companies (name, contract_status, created_at, updated_at)
             VALUES (:name, :status, :created, :updated)'
        )->execute(['name' => $name, 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
        $companies[$name] = (int) $pdo->lastInsertId();
    }

    // ---- Newsic: criação e edição da instância -------------------------------------------------
    $newsic = new NewsicController($pdo);
    $webLogin = '  Admin Web.01  ';
    $sshLogin = "\troot ssh ";
    loginPost([
        'server_name' => 'IPBX principal',
        'web_username' => $webLogin,
        'ssh_username' => $sshLogin,
        'status' => 'ativo',
    ]);
    loginExpectRedirect($newsic->store($companies['Empresa Newsic']), 'criar instância Newsic');
    $row = $pdo->query('SELECT id, web_username, ssh_username FROM newsic_instances')->fetch();
    loginAssert($row['web_username'] === $webLogin, 'web_username foi alterado na criação.');
    loginAssert($row['ssh_username'] === $sshLogin, 'ssh_username foi alterado na criação.');
    $newsicId = (int) $row['id'];

    $webLoginEdited = ' Outro Login Web ';
    loginPost([
        'server_name' => 'IPBX principal',
        'web_username' => $webLoginEdited,
        'ssh_username' => $sshLogin,
        'status' => 'ativo',
    ]);
    loginExpectRedirect($newsic->update($newsicId), 'editar instância Newsic');
    $row = $pdo->query('SELECT web_username, ssh_username FROM newsic_instances')->fetch();
    loginAssert($row['web_username'] === $webLoginEdited && $row['ssh_username'] === $sshLogin, 'login Newsic foi alterado na edição.');

    // Campos que não são credenciais continuam aparados (nome do servidor).
    loginPost(['server_name' => '  IPBX com espaços  ', 'web_username' => $webLogin, 'ssh_username' => '', 'status' => 'ativo']);
    loginExpectRedirect($newsic->update($newsicId), 'editar nome do servidor Newsic');
    $row = $pdo->query('SELECT server_name, web_username, ssh_username FROM newsic_instances')->fetch();
    loginAssert($row['server_name'] === 'IPBX com espaços', 'campos comuns do Newsic devem continuar aparados.');
    loginAssert($row['web_username'] === $webLogin && $row['ssh_username'] === null, 'login vazio deve ser guardado como nulo e o preenchido sem alteração.');

    // Limite de 160 caracteres: aceita exatamente 160 (com espaços) e recusa 161, sem truncar.
    $validate = new ReflectionMethod(NewsicController::class, 'validatedInstanceInput');
    $boundary = ' ' . str_repeat('a', 158) . ' ';
    loginPost(['server_name' => 'IPBX limite', 'web_username' => $boundary, 'ssh_username' => '', 'status' => 'ativo']);
    [$data, $values, $errors] = $validate->invoke($newsic, $companies['Empresa Newsic'], null);
    loginAssert(!isset($errors['web_username']) && $data['web_username'] === $boundary, 'login de 160 caracteres deve ser aceito exatamente como digitado.');
    loginPost(['server_name' => 'IPBX limite', 'web_username' => $boundary . 'x', 'ssh_username' => '', 'status' => 'ativo']);
    [$data, $values, $errors] = $validate->invoke($newsic, $companies['Empresa Newsic'], null);
    loginAssert(isset($errors['web_username']), 'login de 161 caracteres deve ser recusado, nunca truncado.');
    loginAssert($values['web_username'] === $boundary . 'x', 'o valor recusado deve voltar ao formulário sem alteração.');

    // ---- Newbot: logins e usuários de cada seção -----------------------------------------------
    $pdo->prepare(
        'INSERT INTO newbot_instances (company_id, instance_name, status, created_at, updated_at)
         VALUES (:company_id, :name, :status, :created, :updated)'
    )->execute(['company_id' => $companies['Empresa Newbot'], 'name' => 'Newbot principal', 'status' => 'ativo', 'created' => $now, 'updated' => $now]);
    $newbotId = (int) $pdo->lastInsertId();
    $newbot = new NewbotController($pdo);

    $cases = [
        ['section' => 'administrators', 'table' => 'newbot_administrators', 'fields' => ['login' => '  Admin.Login  ', 'name' => '  Maria  ', 'email' => 'admin@example.invalid']],
        ['section' => 'supervisors', 'table' => 'newbot_supervisors', 'fields' => ['login' => "\tsup2 login", 'name' => 'Supervisor']],
        ['section' => 'integrations', 'table' => 'newbot_integrations', 'fields' => ['name' => 'Integração', 'username' => ' usuario integração ']],
        ['section' => 'attendants', 'table' => 'newbot_attendants', 'fields' => ['name' => 'Atendente', 'username' => '  atendente.01 ']],
    ];
    foreach ($cases as $case) {
        loginPost(['section' => $case['section'], 'record_id' => ''] + $case['fields']);
        loginExpectRedirect($newbot->saveChild($newbotId), 'criar registro Newbot ' . $case['section']);
        $stored = $pdo->query('SELECT * FROM ' . $case['table'] . ' ORDER BY id DESC LIMIT 1')->fetch();
        if ($case['section'] === 'administrators') {
            loginAssert(
                $stored['supervisor_login'] === null && $stored['supervisor_email'] === null,
                'campos opcionais de supervisor ficam NULL na criação pelo formulário de administrador.'
            );
            $pdo->prepare(
                'UPDATE newbot_administrators SET supervisor_login = :login, supervisor_email = :email WHERE id = :id'
            )->execute([
                'login' => 'sup.legado',
                'email' => 'sup.legado@example.invalid',
                'id' => $stored['id'],
            ]);
        }
        foreach ($case['fields'] as $field => $sent) {
            if (in_array($field, ['login', 'supervisor_login', 'username'], true)) {
                loginAssert($stored[$field] === $sent, 'Newbot ' . $case['section'] . '.' . $field . ' foi alterado na criação.');
            }
        }
        loginAssert($case['section'] === 'integrations' || $stored['name'] === trim($case['fields']['name']), 'nomes comuns do Newbot devem continuar aparados.');

        // Edição do mesmo registro mantém o espaçamento exato do novo valor.
        $edited = array_map(static fn (string $value): string => $value, $case['fields']);
        foreach (['login', 'supervisor_login', 'username'] as $loginField) {
            if (isset($edited[$loginField])) {
                $edited[$loginField] = ' ' . trim($edited[$loginField]) . '  editado ';
            }
        }
        loginPost(['section' => $case['section'], 'record_id' => (string) $stored['id']] + $edited);
        loginExpectRedirect($newbot->saveChild($newbotId), 'editar registro Newbot ' . $case['section']);
        $afterEdit = $pdo->prepare('SELECT * FROM ' . $case['table'] . ' WHERE id = :id');
        $afterEdit->execute(['id' => $stored['id']]);
        $afterEdit = $afterEdit->fetch();
        foreach (['login', 'supervisor_login', 'username'] as $loginField) {
            if (isset($edited[$loginField])) {
                loginAssert($afterEdit[$loginField] === $edited[$loginField], 'Newbot ' . $case['section'] . '.' . $loginField . ' foi alterado na edição.');
            }
        }
        if ($case['section'] === 'administrators') {
            loginAssert(
                $afterEdit['supervisor_login'] === 'sup.legado'
                && $afterEdit['supervisor_email'] === 'sup.legado@example.invalid',
                'edição do administrador preserva campos opcionais de supervisor que já existiam.'
            );
        }
    }

    // Limites no Newbot: 160 aceito com espaços nas pontas; 161 recusado e devolvido sem alteração.
    $childValidate = new ReflectionMethod(NewbotController::class, 'validatedChildInput');
    $administrators = (new ReflectionClassConstant(NewbotController::class, 'CHILD_SECTIONS'))->getValue()['administrators'];
    loginAssert(
        !isset($administrators['fields']['supervisor_login'])
        && !isset($administrators['fields']['supervisor_email']),
        'campos de supervisor não pertencem mais ao formulário de administrador.'
    );
    $boundaryLogin = ' ' . str_repeat('b', 158) . ' ';
    loginPost(['login' => $boundaryLogin]);
    [$data, $errors, $values] = $childValidate->invoke($newbot, $administrators, null);
    loginAssert(!isset($errors['login']) && $data['login'] === $boundaryLogin, 'login Newbot de 160 caracteres deve ser aceito exatamente como digitado.');
    loginPost(['login' => $boundaryLogin . 'x']);
    [$data, $errors, $values] = $childValidate->invoke($newbot, $administrators, null);
    loginAssert(isset($errors['login']) && $values['login'] === $boundaryLogin . 'x', 'login Newbot de 161 caracteres deve ser recusado sem truncar.');

    $pdo = null;
    gc_collect_cycles();
    echo "OK: logins e usuários Newsic (web e SSH) e Newbot (administrador, supervisor, integração e atendente) gravados exatamente como digitados na criação e na edição, limite de 160 caracteres sem truncamento e campos comuns ainda aparados.\n";
} finally {
    $_SESSION = $previousSession;
    $_SERVER = $previousServer;
    $_POST = $previousPost;
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
}
