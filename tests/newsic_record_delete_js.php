<?php

declare(strict_types=1);

$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Falha no JS de exclusão unificado: ' . $label);
    }
};
$root = dirname(__DIR__);
$read = static fn (string $path): string => is_file($root . '/' . $path) ? (string) file_get_contents($root . '/' . $path) : '';

$js = $read('public/assets/newsic-record-delete.js');
$trunkView = $read('resources/views/newsic/_trunks.php') . $read('resources/views/newsic/_record_grid.php');
$gridView = $read('resources/views/newsic/_grid_section.php') . $read('resources/views/newsic/_record_grid.php');
$routes = $read('app/Application.php');
$service = $read('app/NewsicRecordDelete.php');

$assert($js !== '' && $trunkView !== '' && $gridView !== '' && $routes !== '' && $service !== '', 'arquivos esperados existem');
$assert(
    !is_file($root . '/public/assets/newsic-trunk-delete.js') && !is_file($root . '/public/assets/newsic-grid-delete.js'),
    'cópias antigas do JS de exclusão removidas'
);
$assert(
    str_contains($trunkView, '/assets/newsic-record-delete.js') && str_contains($gridView, '/assets/newsic-record-delete.js')
    && !str_contains($trunkView, 'newsic-trunk-delete.js') && !str_contains($gridView, 'newsic-grid-delete.js'),
    'as duas views carregam o script unificado'
);
$assert(str_contains($js, "dataset.newsicRecordDelete === 'ready'"), 'guarda contra inicialização dupla (o script é carregado por duas views)');

foreach (['data-trunks-panel', 'data-trunk-delete-form', 'data-trunk-select-all', 'data-trunk-select', 'data-trunk-selection-status'] as $attribute) {
    $assert(str_contains($trunkView, $attribute) && str_contains($js, '[' . $attribute . ']'), 'contrato Troncos: ' . $attribute);
}
foreach (['data-grid-panel', 'data-grid-delete-form', 'data-grid-select-all', 'data-grid-select', 'data-grid-selection-status', 'data-grid-plural'] as $attribute) {
    $assert(str_contains($gridView, $attribute), 'view das grades expõe ' . $attribute);
}
foreach (['[data-grid-panel]', '[data-grid-delete-form]', '[data-grid-select-all]', '[data-grid-select]', '[data-grid-selection-status]', 'dataset.gridPlural', 'dataset.gridPanel'] as $needle) {
    $assert(str_contains($js, $needle), 'script lê ' . $needle);
}

$assert(
    str_contains($js, 'troncos\/excluir') && str_contains($js, '(direcionamentos|ura)\/excluir')
    && str_contains($routes, "'troncos' => 'trunks'") && str_contains($routes, "'direcionamentos' => 'routings'") && str_contains($routes, "'ura' => 'ura_options'"),
    'endereços aceitos pelo script coincidem com as rotas'
);
$assert(
    str_contains($js, 'row.pilot_number') && str_contains($js, 'row.label')
    && str_contains($service, "'row_key' => 'pilot_number'") && str_contains($service, "'row_key' => 'label'"),
    'chaves lidas da prévia coincidem com as do serviço'
);

echo "OK: JS de exclusão unificado, contrato de atributos com as views, endereços e chaves da prévia.\n";
