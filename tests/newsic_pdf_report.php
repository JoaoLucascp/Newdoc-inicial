<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\NewsicExport;
use NewDoc\NewsicPdfReport;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('Falha PDF Newsic: ' . $label);
};
$company = ['id' => 1, 'name' => 'Empresa fictícia'];
$instance = [
    'id' => 1, 'company_id' => 1, 'server_name' => 'Servidor <b>fictício</b>', 'server_type' => 'cloud', 'status' => 'ativo',
    'internal_ip' => '192.0.2.10', 'external_ip' => '198.51.100.10', 'web_port' => 80, 'web_username' => 'admin',
    'ssh_port' => 22, 'ssh_username' => 'tecnico', 'has_web_password' => true, 'has_ssh_password' => false,
    'software_version' => '1.0', 'freemyip_link' => '', 'documentation_path' => null, 'source_document_id' => 1,
    'notes' => "linha 1\nlinha 2", 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 11:00:00',
];
$extension = static fn (int $n): array => [
    'id' => $n, 'extension_number' => (string) (2000 + $n), 'has_registration_password' => true, 'ip_address' => '192.0.2.' . ($n % 200),
    'user_name' => 'usuario' . $n, 'department' => 'Suporte', 'call_recording' => 1, 'permission_lof' => 1, 'permission_loc' => 0,
    'permission_ddf' => 1, 'permission_ddc' => 0, 'permission_ddi' => 0, 'permission_srv' => 1, 'status' => 'ativo', 'notes' => 'Observação fictícia ' . $n,
];
$sections = [
    'ramais' => [$extension(1) + [], array_replace($extension(2), ['department' => str_repeat('X', 120)])],
    'troncos' => [], 'ura' => [], 'roteamentos' => [],
    'redes' => [['id' => 7, 'gateway' => '192.0.2.1', 'network_type' => 'LAN', 'dns' => '192.0.2.53', 'notes' => '']],
];
$report = new NewsicPdfReport();
$html = $report->html($company, $instance, $sections, new DateTimeImmutable('2026-11-24 10:00:00'));
foreach (['NEWSIC', 'NEWTEL', 'FICHA TÉCNICA DO SERVIDOR', 'DADOS DO SERVIDOR', 'RAMAIS', 'TRONCOS', 'OPÇÕES DE URA', 'DIRECIONAMENTOS', 'REDES', '24/11/2026 10:00', 'Nenhum registro cadastrado.', 'Rede #7', '192.0.2.53', 'Observação fictícia 1'] as $text) {
    $assert(str_contains($html, $text), 'conteúdo esperado: ' . $text);
}
$routingHtml = $report->html($company, $instance, [
    'roteamentos' => [['number' => '2001', 'name' => 'Recepção', 'forwarding' => 'sim', 'recording' => 'nao', 'destination' => 'Suporte']],
], new DateTimeImmutable('2026-11-24 10:00:00'));
$assert(
    str_contains($routingHtml, 'TRANSBORDO')
    && !str_contains($routingHtml, 'IPO')
    && str_contains($routingHtml, '2001'),
    'direcionamentos não exibem IPO e preservam os campos padronizados'
);
$networkHtml = $report->html($company, $instance, [
    'redes' => [[
        'id' => 8, 'device_ip' => '192.0.2.20', 'device_name' => 'Gateway fictício',
        'has_device_password' => true, 'network_ip' => '192.0.2.0', 'network_type' => 'LAN',
        'subnet_mask' => '255.255.255.0', 'dns' => '192.0.2.53', 'interface_ip' => '192.0.2.10',
        'pabx_subnet_mask' => '255.255.255.0', 'gateway' => '192.0.2.1',
        'proxy_ip' => '198.51.100.20', 'proxy_port' => '8080', 'proxy_type' => 'HTTPS',
        'audio_ip' => '192.0.2.30', 'audio_subnet_mask' => '255.255.255.0',
        'audio_gateway' => '192.0.2.1', 'notes' => 'Rede fictícia',
    ]],
], new DateTimeImmutable('2026-11-24 10:00:00'));
foreach ([
    'Gateway do dispositivo', 'Informações da rede', 'Informações da rede do PABX',
    'Proxy de saída', 'PABX: tráfego de áudio', 'IP do dispositivo', 'IP da placa',
    '192.0.2.20', '••••••••', 'Rede fictícia',
] as $text) {
    $assert(str_contains($networkHtml, $text), 'grupo de rede no PDF: ' . $text);
}
$assert(substr_count($html, '••••••••') >= 3, 'senhas configuradas mascaradas');
$assert(str_contains($html, 'Não configurada'), 'senha ausente não é inventada');
$assert(str_contains($html, '&lt;b&gt;fictício&lt;/b&gt;') && !str_contains($html, '<b>fictício</b>'), 'HTML escapado');
$assert(!str_contains($html, '_encrypted') && !str_contains($html, 'created_by') && !str_contains($html, 'company_id'), 'campos internos fora do PDF');
$doc = new DOMDocument();
$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($doc);
$longCells = $xpath->query('//td[not(@colspan)][contains(., "XXXXXXXX")]');
$assert($longCells->length === 1, 'texto longo localizado em uma única célula');
$longCell = $longCells->item(0);
$assert($longCell->textContent === str_repeat('X', 120), '120 caracteres preservados na ordem original, sem corte');
$assert($longCell->getElementsByTagName('br')->length > 0, 'texto longo quebrado em linhas sem exigir blocos de 26 caracteres');

$redacted = NewsicExport::redact(['id' => 1, 'web_password_encrypted' => 'TEXTO-CIFRADO', 'ssh_password_encrypted' => '']);
$assert(!str_contains(json_encode($redacted, JSON_THROW_ON_ERROR), 'TEXTO-CIFRADO'), 'texto cifrado removido');
$assert($redacted['has_web_password'] === true && $redacted['has_ssh_password'] === false, 'indicadores de senha');

$many = [];
for ($n = 1; $n <= 140; $n++) $many[] = $extension($n);
$pdf = $report->render($company, $instance, ['ramais' => $many] + $sections, new DateTimeImmutable('2026-11-24 10:00:00'));
$assert(str_starts_with($pdf, '%PDF-'), 'PDF renderizado');
$assert((int) preg_match_all('/\/Type\s*\/Page(?![a-z])/', $pdf) > 1, 'paginação automática');

$labels = ['ramais' => 'RAMAIS', 'troncos' => 'TRONCOS', 'ura' => 'OPÇÕES DE URA', 'roteamentos' => 'DIRECIONAMENTOS', 'redes' => 'REDES'];
$at = new DateTimeImmutable('2026-11-24 10:00:00');
foreach (array_keys($labels) as $key) {
    $single = $report->html($company, $instance, [$key => $sections[$key]], $at);
    $assert(str_contains($single, 'DADOS DO SERVIDOR'), 'identificação mantida: ' . $key);
    foreach ($labels as $other => $label) {
        $assert(str_contains($single, $label) === ($other === $key), 'seleção única ' . $key . ': ' . $label);
    }
}
$multiple = $report->html($company, $instance, ['ramais' => $sections['ramais'], 'troncos' => []], $at);
foreach ($labels as $key => $label) {
    $assert(str_contains($multiple, $label) === in_array($key, ['ramais', 'troncos'], true), 'seleção múltipla: ' . $label);
}
$assert(substr_count($multiple, 'Nenhum registro cadastrado.') === 1, 'somente troncos selecionados vazios exibem mensagem');
$emptySelected = $report->html($company, $instance, ['ramais' => []], $at);
$assert(str_contains($emptySelected, 'RAMAIS') && substr_count($emptySelected, 'Nenhum registro cadastrado.') === 1, 'seção selecionada vazia preservada');
foreach (['TRONCOS', 'OPÇÕES DE URA', 'DIRECIONAMENTOS', 'REDES'] as $label) {
    $assert(!str_contains($emptySelected, $label), 'seção não selecionada omitida: ' . $label);
}
$legacy = $report->html($company, $instance, [], $at);
$assert(substr_count($legacy, 'Nenhum registro cadastrado.') === 5, 'chamada legada vazia mantém documento completo');
$assert(!str_contains($emptySelected, 'Documento de origem'), 'documento de origem removido');
$assert(str_contains($emptySelected, '<td class="l">Status</td>'), 'Status nos dados do servidor');
$selectionPdf = $report->render($company, $instance, ['ramais' => [$extension(1)]], $at);
$assert(str_starts_with($selectionPdf, '%PDF-'), 'PDF de seleção única renderizado');
echo "OK: ficha técnica PDF A4, seleção única e múltipla de seções, senhas mascaradas, escape, quebra de texto e paginação.\n";
