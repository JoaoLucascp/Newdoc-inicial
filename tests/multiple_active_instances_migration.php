<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Falha migration múltiplas instâncias: ' . $message);
    }
};

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec(
    'CREATE TABLE schema_migrations (
        version TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL
    )'
);

$migrationDirectory = dirname(__DIR__) . '/database/migrations';
$files = glob($migrationDirectory . '/*.sql') ?: [];
sort($files, SORT_STRING);
$markApplied = $pdo->prepare(
    'INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)'
);
$timestamp = '2026-01-01 00:00:00';

foreach ($files as $file) {
    $version = basename($file);
    if ($version === '018_multiple_active_instances.sql') {
        continue;
    }
    $sql = file_get_contents($file);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('Migration anterior ilegível no teste: ' . $version);
    }
    $pdo->exec($sql);
    $markApplied->execute(['version' => $version, 'applied_at' => $timestamp]);
}

$pdo->exec(
    "INSERT INTO companies (id, name, created_at, updated_at)
     VALUES (1, 'Empresa de teste', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newsic_instances
        (id, company_id, server_name, status, created_at, updated_at)
     VALUES (10, 1, 'Newsic existente', 'ativo', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newsic_extensions
        (id, newsic_instance_id, extension_number, created_at, updated_at)
     VALUES (100, 10, '2001', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newbot_instances
        (id, company_id, instance_name, status, created_at, updated_at)
     VALUES (20, 1, 'Newbot existente', 'ativo', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newbot_channels
        (id, newbot_instance_id, channel_name, created_at, updated_at)
     VALUES (200, 20, 'Canal existente', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newvoz_lines
        (id, company_id, phone_number, status, created_at, updated_at)
     VALUES (300, 1, '2730000000', 'ativo', '$timestamp', '$timestamp')"
);

$applied = NewDoc\MigrationRunner::migrate($pdo);
$assert($applied === ['018_multiple_active_instances.sql'], 'aplica somente a nova migration em banco já migrado');

foreach ([
    'newsic_instances' => 'newsic_instances_one_active_per_company_idx',
    'newbot_instances' => 'newbot_instances_one_active_per_company_idx',
] as $table => $obsoleteIndex) {
    $indexes = $pdo->query('PRAGMA index_list("' . $table . '")')->fetchAll();
    $names = array_column($indexes, 'name');
    $assert(!in_array($obsoleteIndex, $names, true), 'índice único removido de ' . $table);
    $companyIndex = $table . '_company_idx';
    $assert(in_array($companyIndex, $names, true), 'índice de consulta preservado em ' . $table);
}

$pdo->exec(
    "INSERT INTO newsic_instances
        (company_id, server_name, status, created_at, updated_at)
     VALUES (1, 'Segundo Newsic', 'ativo', '$timestamp', '$timestamp')"
);
$pdo->exec(
    "INSERT INTO newbot_instances
        (company_id, instance_name, status, created_at, updated_at)
     VALUES (1, 'Segundo Newbot', 'ativo', '$timestamp', '$timestamp')"
);

$assert(
    (int) $pdo->query("SELECT COUNT(*) FROM newsic_instances WHERE company_id = 1 AND status = 'ativo'")->fetchColumn() === 2,
    'duas instâncias Newsic ativas coexistem na mesma empresa'
);
$assert(
    (int) $pdo->query("SELECT COUNT(*) FROM newbot_instances WHERE company_id = 1 AND status = 'ativo'")->fetchColumn() === 2,
    'duas instâncias Newbot ativas coexistem na mesma empresa'
);
$assert(
    (int) $pdo->query('SELECT COUNT(*) FROM newsic_extensions WHERE id = 100 AND newsic_instance_id = 10')->fetchColumn() === 1,
    'ramal existente continua vinculado à instância Newsic original'
);
$assert(
    (int) $pdo->query('SELECT COUNT(*) FROM newbot_channels WHERE id = 200 AND newbot_instance_id = 20')->fetchColumn() === 1,
    'canal existente continua vinculado à instância Newbot original'
);
$assert(
    (int) $pdo->query('SELECT COUNT(*) FROM newvoz_lines WHERE id = 300 AND company_id = 1')->fetchColumn() === 1,
    'linha Newvoz permanece inalterada'
);
$assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'integridade referencial preservada');

echo "OK: migration incremental, múltiplas instâncias ativas, índices comuns, filhos existentes, Newvoz e chaves estrangeiras.\n";
