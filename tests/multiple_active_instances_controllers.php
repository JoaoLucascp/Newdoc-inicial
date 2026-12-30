<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewbotController;
use NewDoc\Controllers\NewsicController;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Falha múltiplas instâncias nos controladores: ' . $message);
    }
};

$sessionBefore = $_SESSION ?? [];
$postBefore = $_POST ?? [];
$getBefore = $_GET ?? [];
$keyBefore = getenv('CREDENTIALS_KEY');

try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $_SESSION = ['user' => [
        'id' => 1,
        'name' => 'Técnico de teste',
        'role' => 'technician',
        'permissions' => [
            'newsic' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true],
            'newbot' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true],
            'companies' => ['view' => true],
        ],
    ]];
    $_POST = [];
    $_GET = [];

    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $applied = MigrationRunner::migrate($pdo);
    $assert(
        in_array('018_multiple_active_instances.sql', $applied, true),
        'o teste utiliza o schema atualizado pela migration 018'
    );

    $timestamp = '2026-12-28 00:00:00';
    $pdo->prepare(
        'INSERT INTO companies (id, name, created_at, updated_at) VALUES (1, :name, :created_at, :updated_at)'
    )->execute([
        'name' => 'Empresa de múltiplas instâncias',
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
    ]);
    $pdo->prepare(
        'INSERT INTO users (id, name, email, password_hash, role, created_at, updated_at)
         VALUES (1, :name, :email, :password_hash, :role, :created_at, :updated_at)'
    )->execute([
        'name' => 'Técnico de teste',
        'email' => 'multiplas-instancias@example.invalid',
        'password_hash' => 'hash-ficticio-de-teste',
        'role' => 'technician',
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
    ]);

    $newsic = new NewsicController($pdo);
    $createNewsic = static function (string $serverName) use ($newsic, $pdo, $assert): int {
        $_POST = [
            'server_name' => $serverName,
            'web_username' => '',
            'ssh_username' => '',
            'freemyip_link' => '',
            'software_version' => '',
            'documentation_path' => '',
            'notes' => '',
            'internal_ip' => '',
            'external_ip' => '',
            'web_port' => '',
            'ssh_port' => '',
            'server_type' => 'cloud',
            'status' => 'ativo',
            'source_document_id' => '',
            'web_password' => '',
            'ssh_password' => '',
        ];

        $response = $newsic->store(1);
        $assert($response->status === 303, 'o controlador Newsic cria a instância ativa ' . $serverName);

        $query = $pdo->prepare(
            'SELECT id FROM newsic_instances WHERE company_id = 1 AND server_name = :server_name'
        );
        $query->execute(['server_name' => $serverName]);
        $id = $query->fetchColumn();
        $assert($id !== false, 'a instância Newsic criada pode ser localizada pelo seu identificador');
        return (int) $id;
    };

    $newsicOne = $createNewsic('Newsic matriz');
    $newsicTwo = $createNewsic('Newsic filial');

    $newbot = new NewbotController($pdo);
    $createNewbot = static function (string $instanceName) use ($newbot, $pdo, $assert): int {
        $_POST = [
            'instance_name' => $instanceName,
            'instance_code' => '',
            'access_link' => '',
            'status' => 'ativo',
            'notes' => '',
            'source_document_id' => '',
            'children' => [],
        ];

        $response = $newbot->store(1);
        $assert($response->status === 303, 'o controlador Newbot cria a instância ativa ' . $instanceName);

        $query = $pdo->prepare(
            'SELECT id FROM newbot_instances WHERE company_id = 1 AND instance_name = :instance_name'
        );
        $query->execute(['instance_name' => $instanceName]);
        $id = $query->fetchColumn();
        $assert($id !== false, 'a instância Newbot criada pode ser localizada pelo seu identificador');
        return (int) $id;
    };

    $newbotOne = $createNewbot('Newbot matriz');
    $newbotTwo = $createNewbot('Newbot filial');

    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM newsic_instances WHERE company_id = 1 AND status = 'ativo'")->fetchColumn() === 2,
        'Newsic aceita duas instâncias ativas da mesma empresa através do controlador'
    );
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM newbot_instances WHERE company_id = 1 AND status = 'ativo'")->fetchColumn() === 2,
        'Newbot aceita duas instâncias ativas da mesma empresa através do controlador'
    );

    $newsicCompany = $newsic->company(1);
    $newbotCompany = $newbot->company(1);
    $assert(
        str_contains($newsicCompany->body, 'Newsic matriz')
        && str_contains($newsicCompany->body, 'Newsic filial')
        && str_contains($newsicCompany->body, '/newsic/' . $newsicOne)
        && str_contains($newsicCompany->body, '/newsic/' . $newsicTwo),
        'a página da empresa lista e direciona para as duas instâncias Newsic'
    );
    $assert(
        str_contains($newbotCompany->body, 'Newbot matriz')
        && str_contains($newbotCompany->body, 'Newbot filial')
        && str_contains($newbotCompany->body, '/newbot/' . $newbotOne)
        && str_contains($newbotCompany->body, '/newbot/' . $newbotTwo),
        'a página da empresa lista e direciona para as duas instâncias Newbot'
    );

    $insertExtension = $pdo->prepare(
        'INSERT INTO newsic_extensions (newsic_instance_id, extension_number, status, created_at, updated_at)
         VALUES (:instance_id, :extension_number, :status, :created_at, :updated_at)'
    );
    foreach ([[$newsicOne, '2101'], [$newsicTwo, '2201']] as [$instanceId, $extension]) {
        $insertExtension->execute([
            'instance_id' => $instanceId,
            'extension_number' => $extension,
            'status' => 'ativo',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }
    $newsicOnePage = $newsic->show($newsicOne);
    $newsicTwoPage = $newsic->show($newsicTwo);
    $assert(
        str_contains($newsicOnePage->body, '2101') && !str_contains($newsicOnePage->body, '2201')
        && str_contains($newsicTwoPage->body, '2201') && !str_contains($newsicTwoPage->body, '2101'),
        'os ramais permanecem isolados pelo ID da instância Newsic'
    );

    $insertChannel = $pdo->prepare(
        'INSERT INTO newbot_channels (newbot_instance_id, channel_name, created_at, updated_at)
         VALUES (:instance_id, :channel_name, :created_at, :updated_at)'
    );
    foreach ([[$newbotOne, 'Canal matriz'], [$newbotTwo, 'Canal filial']] as [$instanceId, $channelName]) {
        $insertChannel->execute([
            'instance_id' => $instanceId,
            'channel_name' => $channelName,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }
    $newbotOnePage = $newbot->show($newbotOne);
    $newbotTwoPage = $newbot->show($newbotTwo);
    $assert(
        str_contains($newbotOnePage->body, 'Canal matriz') && !str_contains($newbotOnePage->body, 'Canal filial')
        && str_contains($newbotTwoPage->body, 'Canal filial') && !str_contains($newbotTwoPage->body, 'Canal matriz'),
        'os canais permanecem isolados pelo ID da instância Newbot'
    );

    echo "OK: controladores criam múltiplas instâncias ativas, listagens exibem todas e registros filhos permanecem isolados por instância.\n";
} finally {
    $_SESSION = $sessionBefore;
    $_POST = $postBefore;
    $_GET = $getBefore;
    if ($keyBefore === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $keyBefore);
    }
}
