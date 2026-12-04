<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CredentialCipher;
use NewDoc\Controllers\NewsicController;
use NewDoc\MigrationRunner;
use NewDoc\NewsicExport;
use NewDoc\NewsicPdfReport;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha nos campos de redes Newsic: ' . $label);
    }
};
$previousKey = getenv('CREDENTIALS_KEY');
$previousSession = $_SESSION ?? [];
$previousPost = $_POST ?? [];
try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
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
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','redes@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa fictícia','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor fictício','ativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_networks (id,newsic_instance_id,gateway,network_type,interface_ip,subnet_mask,dns,proxy_ip,proxy_port,proxy_type,audio_ip,audio_subnet_mask,audio_gateway,notes,created_at,updated_at) VALUES (1,1,'192.0.2.1','LAN','192.0.2.10','255.255.255.0','192.0.2.53','198.51.100.20','8080','HTTPS','192.0.2.30','255.255.255.0','192.0.2.1','Nota legada','$timestamp','$timestamp')");

    $applied = MigrationRunner::migrate($pdo);
    $assert(in_array('006_newsic_network_details.sql', $applied, true), 'migration para os campos de rede aplicada');
    $columnNames = array_column($pdo->query('PRAGMA table_info(newsic_networks)')->fetchAll(), 'name');
    $assert(
        array_diff(['device_ip', 'device_name', 'device_password_encrypted', 'network_ip', 'pabx_subnet_mask'], $columnNames) === [],
        'colunas novas de rede presentes'
    );
    $legacy = $pdo->query('SELECT * FROM newsic_networks WHERE id = 1')->fetch();
    $assert(
        $legacy['gateway'] === '192.0.2.1' && $legacy['interface_ip'] === '192.0.2.10'
        && $legacy['subnet_mask'] === '255.255.255.0' && $legacy['network_type'] === 'LAN'
        && $legacy['notes'] === 'Nota legada' && $legacy['device_ip'] === null,
        'colunas legadas preservadas sem inventar novos valores'
    );

    $controller = new NewsicController($pdo);
    $html = $controller->show(1)->body;
    foreach ([
        'Gateway do dispositivo', 'Informações da rede', 'Informações da rede do PABX',
        'Proxy de saída', 'PABX: tráfego de áudio', 'Tipo de rede',
        'name="device_ip"', 'name="device_name"', 'name="device_password"',
        'name="network_ip"', 'name="subnet_mask"', 'name="dns"',
        'name="interface_ip"', 'name="pabx_subnet_mask"', 'name="gateway"',
        'name="proxy_ip"', 'name="proxy_port"', 'name="proxy_type"',
        'name="audio_ip"', 'name="audio_subnet_mask"', 'name="audio_gateway"', 'name="notes"',
    ] as $text) {
        $assert(str_contains($html, $text), 'campo ou grupo no formulário: ' . $text);
    }

    $secret = 'senha-ficticia-dispositivo';
    $_POST = [
        'section' => 'networks',
        'record_id' => '',
        'device_ip' => '192.0.2.20',
        'device_name' => 'Gateway de testes',
        'device_password' => $secret,
        'network_ip' => '192.0.2.0',
        'network_type' => 'LAN',
        'subnet_mask' => '255.255.255.0',
        'dns' => '192.0.2.53',
        'interface_ip' => '192.0.2.10',
        'pabx_subnet_mask' => '255.255.255.0',
        'gateway' => '192.0.2.1',
        'proxy_ip' => '198.51.100.20',
        'proxy_port' => '8080',
        'proxy_type' => 'HTTPS',
        'audio_ip' => '192.0.2.30',
        'audio_subnet_mask' => '255.255.255.0',
        'audio_gateway' => '192.0.2.1',
        'notes' => 'Dados de rede fictícios',
    ];
    $assert($controller->saveChild(1)->status === 303, 'criação dos dados de rede');
    $createdQuery = $pdo->prepare('SELECT * FROM newsic_networks WHERE device_name = ?');
    $createdQuery->execute(['Gateway de testes']);
    $created = $createdQuery->fetch();
    $assert(
        $created['device_ip'] === '192.0.2.20' && $created['network_ip'] === '192.0.2.0'
        && $created['interface_ip'] === '192.0.2.10' && $created['pabx_subnet_mask'] === '255.255.255.0'
        && $created['gateway'] === '192.0.2.1' && $created['notes'] === 'Dados de rede fictícios',
        'campos novos e legados persistidos na coluna correta'
    );
    $assert(
        is_string($created['device_password_encrypted'])
        && $created['device_password_encrypted'] !== $secret
        && CredentialCipher::decrypt($created['device_password_encrypted']) === $secret,
        'senha do dispositivo criptografada e recuperável'
    );
    $sensitiveAudit = $pdo->query("SELECT sensitive_field, old_value, new_value FROM audit_logs WHERE table_name = 'newsic_networks' AND field_name = 'device_password'")->fetch();
    $assert(
        is_array($sensitiveAudit) && (int) $sensitiveAudit['sensitive_field'] === 1
        && $sensitiveAudit['old_value'] === null && $sensitiveAudit['new_value'] === null,
        'auditoria da senha sensível sem valores'
    );

    $export = (new NewsicExport($pdo))->generate(1, 'csv', true);
    $assert(
        str_contains($export['content'], 'device_password')
        && str_contains($export['content'], $secret)
        && !str_contains($export['content'], $created['device_password_encrypted']),
        'CSV autorizado exporta o valor legível e não o ciphertext'
    );
    $safeRecord = NewsicExport::redact($created);
    $pdfHtml = (new NewsicPdfReport())->html(
        ['name' => 'Empresa fictícia'],
        ['id' => 1, 'server_name' => 'Servidor fictício', 'status' => 'ativo'],
        ['redes' => [$safeRecord]],
        new DateTimeImmutable('2026-01-01 00:00:00')
    );
    $assert(
        str_contains($pdfHtml, 'Gateway do dispositivo')
        && str_contains($pdfHtml, 'Informações da rede do PABX')
        && str_contains($pdfHtml, 'Senha')
        && str_contains($pdfHtml, '••••••••')
        && !str_contains($pdfHtml, $secret),
        'PDF agrupa os campos e mascara a senha'
    );

    echo "OK: blocos de Redes, migração sem perda, credencial criptografada e exportação CSV/PDF.\n";
} finally {
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
    $_SESSION = $previousSession;
    $_POST = $previousPost;
}
