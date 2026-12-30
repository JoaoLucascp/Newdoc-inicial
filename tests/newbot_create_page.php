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
        throw new RuntimeException('Falha página de criação Newbot: ' . $label);
    }
};
$at = '2026-01-01 00:00:00';
$secret = 'Segredo-123';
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
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql', '003_newbot_schema.sql', '004_newbot_management.sql', '018_multiple_active_instances.sql', '019_newbot_attendant_password.sql'] as $migration) {
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/' . $migration));
        $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')->execute([$migration, $at]);
    }
    $pdo->exec("INSERT INTO companies (id, name, created_at, updated_at) VALUES (1, 'Empresa', '$at', '$at')");
    $pdo->exec("INSERT INTO users (id, name, email, password_hash, role, created_at, updated_at) VALUES (1, 'Teste', 'teste@example.invalid', 'hash-ficticio', 'technician', '$at', '$at')");
    $controller = new NewbotController($pdo);
    $count = static fn (string $table): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    $post = static fn (array $extra): array => $extra + [
        'instance_name' => 'Nova', 'status' => 'inativo', 'source_document_id' => '',
        'notes' => '', 'instance_code' => '', 'access_link' => '',
    ];

    $page = $controller->create(1);
    $html = $page->body;
    $assert($page->status === 200, 'página de criação abre');
    $assert(substr_count($html, 'data-nbc-section="') === 7, 'sete seções de registros');
    $assert(substr_count($html, 'id="nbc-dialog-') === 7, 'um pop-up por seção');
    $assert(str_contains($html, 'Gerado ao salvar') && str_contains($html, 'action="/empresas/1/newbot"'), 'formulário de criação');
    $assert(str_contains($html, 'nbi-title-icon') && str_contains($html, '/assets/newbot-instance.css'), 'mesmo visual da página da instância');
    $assert(!str_contains($html, 'audit-company-panel'), 'sem painel de histórico na criação');
    $_SESSION['user']['role'] = 'viewer';
    $assert($controller->create(1)->status === 403, 'viewer não abre a criação');
    $_SESSION['user']['role'] = 'technician';

    $before = [$count('newbot_instances'), $count('newbot_channels'), $count('newbot_integrations'), $count('audit_logs')];
    $_POST = $post(['access_link' => 'abc', 'children' => [
        'channels' => [
            ['channel_name' => 'Canal 1', 'plan' => 'QR', 'status' => 'ativo'],
            ['channel_name' => '"><script>alert(1)</script>'],
        ],
        'integrations' => [['name' => 'Integracao A', 'password' => $secret, 'status' => 'ativo']],
    ]]);
    $bad = $controller->store(1);
    $body = $bad->body;
    $assert($bad->status === 422, 'erro de validação devolve 422');
    $assert(str_contains($body, 'Informe um link iniciado'), 'erro do link exibido');
    $assert(str_contains($body, 'name="children[channels][0][channel_name]" value="Canal 1"'), 'primeira linha de canal preservada');
    $assert(str_contains($body, 'name="children[channels][1][channel_name]"'), 'segunda linha de canal preservada');
    $assert(str_contains($body, 'name="children[integrations][0][name]" value="Integracao A"'), 'integração preservada');
    $assert(!str_contains($body, $secret) && !str_contains($body, 'children[integrations][0][password]'), 'senha não volta ao HTML');
    $assert(str_contains($body, 'preservadas quando a valida'), 'aviso de senha não preservada');
    $assert(!str_contains($body, '<script>alert(1)</script>') && str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'texto digitado escapado');
    $assert($before === [$count('newbot_instances'), $count('newbot_channels'), $count('newbot_integrations'), $count('audit_logs')], 'nada gravado com erro');

    $_POST = $post(['children' => ['channels' => array_map(
        static fn (int $index): array => ['channel_name' => 'C' . $index],
        range(1, 60)
    )]]);
    $limit = $controller->store(1);
    $assert($limit->status === 422, 'limite de 50 bloqueia');
    $assert(substr_count($limit->body, '<tr data-nbc-row>') === 50, 'tela repete no máximo 50 linhas');

    $pdo->exec("INSERT INTO newbot_instances (id, company_id, instance_name, status, created_at, updated_at) VALUES (1, 1, 'Ativa', 'ativo', '$at', '$at'), (2, 1, 'Historica', 'inativo', '$at', '$at')");
    $before = [$count('newbot_instances'), $count('newbot_channels'), $count('audit_logs')];
    $_POST = $post([
        'instance_name' => 'Segunda ativa',
        'source_document_id' => '',
        'status' => 'ativo',
        'children' => ['channels' => [['channel_name' => 'Canal segunda ativa']]],
    ]);
    $created = $controller->store(1);
    $assert($created->status === 303, 'segunda instância ativa é criada');
    $thirdId = (int) $pdo->query("SELECT id FROM newbot_instances WHERE instance_name = 'Segunda ativa'")->fetchColumn();
    $assert($thirdId > 0, 'segunda instância ativa foi gravada');
    $assert($count('newbot_instances') === $before[0] + 1, 'criação adiciona uma instância');
    $assert($count('newbot_channels') === $before[1] + 1, 'canal da segunda instância é gravado');
    $childOwner = $pdo->query("SELECT newbot_instance_id FROM newbot_channels WHERE channel_name = 'Canal segunda ativa'")->fetchColumn();
    $assert((int) $childOwner === $thirdId, 'filho permanece vinculado à nova instância');

    $_POST = $post(['instance_name' => 'Historica', 'status' => 'ativo']);
    $updated = $controller->update(2);
    $assert($updated->status === 303, 'instância histórica pode ser ativada mesmo com outra ativa');
    $assert($pdo->query('SELECT status FROM newbot_instances WHERE id = 2')->fetchColumn() === 'ativo', 'atualização grava o status ativo');

    $assert(!str_contains($controller->show(1)->body, 'audit-company-panel'), 'página da instância sem painel de histórico');
    echo "OK: página de criação Newbot no padrão da instância, filhos preservados após erro, senhas fora do HTML, escape, limite de 50 e múltiplas instâncias ativas.\n";
} finally {
    $_SESSION = $previousSession;
    $_POST = $previousPost;
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
}