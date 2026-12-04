<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewsicController;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha nos campos de direcionamento Newsic: ' . $label);
    }
};
$previousSession = $_SESSION ?? [];
$previousPost = $_POST ?? [];
try {
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Técnico fictício', 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $directory = dirname(__DIR__) . '/database/migrations/';
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql'] as $migration) {
        $pdo->exec((string) file_get_contents($directory . $migration));
        $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')->execute([$migration, '2026-01-01']);
    }

    $timestamp = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','teste@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa fictícia','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor fictício','ativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_routings (id,newsic_instance_id,ipo,number,name,forwarding,recording,destination,notes,created_at,updated_at) VALUES (1,1,'IPO legado','1001','Recepção','Sim','Não','Suporte','Nota legada','$timestamp','$timestamp')");

    $applied = MigrationRunner::migrate($pdo);
    $assert(in_array('005_newsic_routing_fields.sql', $applied, true), 'migration para remover IPO aplicada');
    $columnNames = array_column($pdo->query('PRAGMA table_info(newsic_routings)')->fetchAll(), 'name');
    $assert(!in_array('ipo', $columnNames, true), 'coluna IPO removida do schema');
    $row = $pdo->query('SELECT * FROM newsic_routings WHERE id = 1')->fetch();
    $assert(
        $row['number'] === '1001' && $row['name'] === 'Recepção'
        && $row['forwarding'] === 'sim' && $row['recording'] === 'nao'
        && $row['destination'] === 'Suporte' && $row['notes'] === 'Nota legada',
        'dados preservados e escolhas Sim/Não normalizadas'
    );
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'chave estrangeira preservada ao reconstruir tabela');

    $controller = new NewsicController($pdo);
    $html = $controller->show(1)->body;
    $assert(!str_contains($html, 'IPO'), 'formulário não exibe IPO');
    $assert(
        str_contains($html, 'name="forwarding"')
        && str_contains($html, 'option value="sim" selected>Sim</option>')
        && str_contains($html, 'option value="nao"')
        && str_contains($html, 'name="recording"')
        && str_contains($html, 'name="destination"')
        && str_contains($html, 'name="notes"'),
        'campos de edição renderizados como seleção e texto/observações'
    );

    $_POST = [
        'section' => 'routings',
        'record_id' => '',
        'number' => '2002',
        'name' => 'Novo direcionamento',
        'forwarding' => 'sim',
        'recording' => 'nao',
        'destination' => 'Comercial',
        'notes' => 'Criado sem campo IPO',
    ];
    $assert($controller->saveChild(1)->status === 303, 'criação sem IPO aceita');
    $createdQuery = $pdo->prepare('SELECT number, name, forwarding, recording, destination, notes FROM newsic_routings WHERE number = ?');
    $createdQuery->execute(['2002']);
    $created = $createdQuery->fetch();
    $assert(
        $created['number'] === '2002' && $created['forwarding'] === 'sim'
        && $created['recording'] === 'nao' && $created['notes'] === 'Criado sem campo IPO',
        'valores selecionados e campos restantes persistidos'
    );

    $_POST = [
        'section' => 'routings',
        'record_id' => '1',
        'number' => '1001',
        'name' => 'Recepção atualizada',
        'forwarding' => 'nao',
        'recording' => 'sim',
        'destination' => 'Suporte',
        'notes' => 'Editado sem campo IPO',
    ];
    $assert($controller->saveChild(1)->status === 303, 'edição sem IPO aceita');
    $updated = $pdo->query('SELECT name, forwarding, recording, notes FROM newsic_routings WHERE id = 1')->fetch();
    $assert(
        $updated['name'] === 'Recepção atualizada' && $updated['forwarding'] === 'nao'
        && $updated['recording'] === 'sim' && $updated['notes'] === 'Editado sem campo IPO',
        'edição salva seleção e observações'
    );

    echo "OK: remoção de IPO, migração de dados e criação/edição de direcionamentos com seleções Sim/Não.\n";
} finally {
    $_SESSION = $previousSession;
    $_POST = $previousPost;
}
