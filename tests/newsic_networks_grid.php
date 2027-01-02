<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewsicController;
use NewDoc\CredentialCipher;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha nos cards de redes Newsic: ' . $label);
    }
};
$previousKey = getenv('CREDENTIALS_KEY');
$previousSession = $_SESSION ?? [];
$previousPost = $_POST ?? [];
try {
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Técnico fictício', 'role' => 'technician', 'can_reveal_secrets' => true]];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    MigrationRunner::migrate($pdo);

    $timestamp = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','grade@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa fictícia','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor fictício','ativo','$timestamp','$timestamp')");

    $panelOf = static function (string $html): string {
        $start = strpos($html, 'id="redes"');
        $end = strpos($html, 'id="newsic-panel-routes-ura"');

        return $start === false || $end === false ? '' : substr($html, $start, $end - $start);
    };
    $groupMarker = '<section class="network-group network-group-';
    $titles = ['Gateway do dispositivo', 'Informações da rede', 'Informações da rede do PABX', 'Proxy de saída', 'PABX: tráfego de áudio', 'Observações'];
    $fieldNames = [
        'device_ip', 'device_name', 'device_password', 'network_ip', 'subnet_mask', 'dns', 'network_type',
        'interface_ip', 'pabx_subnet_mask', 'gateway', 'proxy_ip', 'proxy_port', 'proxy_type',
        'audio_ip', 'audio_subnet_mask', 'audio_gateway', 'notes',
    ];
    $removedMarkup = ['data-network-toggle', 'data-network-row-template', '>Nova rede</button>', '<table', 'networks-table', '<colgroup', 'Remover a credencial', 'clear_device_password', 'Deixe em branco para manter', 'newsic-add-1-networks', 'network-record-head', 'Registro #', 'Identificação e credenciais do dispositivo.', 'Endereçamento e resolução da rede principal.', 'Endereço da placa e gateway do PABX.', 'Configuração de acesso ao proxy.', 'Endereçamento usado pelo tráfego de áudio.', 'Informações adicionais sobre a rede.'];

    $controller = new NewsicController($pdo);
    $emptyPanel = $panelOf($controller->show(1)->body);
    foreach (['data-networks-panel', 'data-network-save', 'id="network-records"', 'data-network-new', '0 redes', 'name="device_password"'] as $text) {
        $assert(str_contains($emptyPanel, $text), 'estrutura sem registros: ' . $text);
    }
    foreach ($removedMarkup as $text) {
        $assert(!str_contains($emptyPanel, $text), 'sem botão Nova rede nem legado: ' . $text);
    }
    $assert(!str_contains($emptyPanel, 'Nenhuma rede cadastrada.'), 'sem aviso vazio quando o formulário em branco é exibido');
    $assert(substr_count($emptyPanel, $groupMarker) === 6, 'formulário em branco com 6 cards');
    $assert(!str_contains($emptyPanel, 'placeholder="********"'), 'sem máscara de senha antes de existir credencial');
    $assert(substr_count($emptyPanel, '>Salvar</button>') === 1, 'um único botão Salvar na seção');

    $secret = 'senha-ficticia-grade';
    $_POST = ['section' => 'networks', 'record_id' => '', 'device_ip' => '192.0.2.10', 'device_name' => 'GW grade', 'device_password' => $secret, 'network_type' => 'LAN', 'notes' => 'registro dos cards'];
    $assert($controller->saveChild(1)->status === 303, 'criação pelo formulário em branco');
    $row = $pdo->query("SELECT id, device_password_encrypted FROM newsic_networks WHERE device_name = 'GW grade'")->fetch();
    $recordId = (int) $row['id'];
    $cipher = (string) $row['device_password_encrypted'];
    $assert(CredentialCipher::decrypt($cipher) === $secret, 'senha criptografada na criação');

    $panel = $panelOf($controller->show(1)->body);
    $assert(str_contains($panel, '1 rede'), 'contador no singular');
    $assert(substr_count($panel, $groupMarker) === 6, 'registro existente com 6 cards e sem formulário em branco extra');
    $assert(!str_contains($panel, 'data-network-new'), 'sem formulário novo quando já existe rede');
    $lastPosition = -1;
    foreach ($titles as $title) {
        $position = strpos($panel, '>' . $title . '</h3>');
        $assert($position !== false && $position > $lastPosition, 'card na ordem esperada: ' . $title);
        $lastPosition = $position;
    }
    foreach ($fieldNames as $fieldName) {
        $assert(
            str_contains($panel, 'name="' . $fieldName . '" form="network-row-' . $recordId . '"'),
            'campo associado ao formulário do registro: ' . $fieldName
        );
    }
    foreach ([
        'placeholder="********"',
        '/credenciais/newsic_network/' . $recordId . '/revelar',
        '<label class="network-label" for="network-' . $recordId . '-device_password">Senha</label>',
    ] as $text) {
        $assert(str_contains($panel, $text), 'senha com máscara, olho e rótulo: ' . $text);
    }
    foreach ($removedMarkup as $text) {
        $assert(!str_contains($panel, $text), 'legado removido: ' . $text);
    }

    $_POST = ['section' => 'networks', 'record_id' => (string) $recordId, 'device_ip' => '192.0.2.11', 'device_name' => 'GW grade', 'device_password' => '', 'network_type' => 'LAN', 'notes' => 'editada'];
    $assert($controller->saveChild(1)->status === 303, 'edição com senha em branco');
    $after = $pdo->query("SELECT device_ip, device_password_encrypted FROM newsic_networks WHERE id = $recordId")->fetch();
    $assert($after['device_ip'] === '192.0.2.11', 'campo editado persistido');
    $assert($after['device_password_encrypted'] === $cipher, 'senha em branco mantém a credencial');

    $_POST['device_password'] = 'nova-senha-grade';
    $assert($controller->saveChild(1)->status === 303, 'troca de senha');
    $changed = (string) $pdo->query("SELECT device_password_encrypted FROM newsic_networks WHERE id = $recordId")->fetchColumn();
    $assert(CredentialCipher::decrypt($changed) === 'nova-senha-grade', 'senha nova criptografada');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newsic_networks')->fetchColumn() === 1, 'edições não criam registros extras');

    echo "OK: Redes em cards por grupo, formulário em branco sem botão Nova rede, senha mantida quando vazia e sem tabela, checkbox ou ajuda de credencial.\n";
} finally {
    if ($previousKey === false) {
        putenv('CREDENTIALS_KEY');
    } else {
        putenv('CREDENTIALS_KEY=' . $previousKey);
    }
    $_SESSION = $previousSession;
    $_POST = $previousPost;
}
