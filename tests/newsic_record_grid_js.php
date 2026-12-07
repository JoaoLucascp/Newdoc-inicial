<?php

declare(strict_types=1);

$assert = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Falha no JS de grade unificado: ' . $label);
    }
};
$root = dirname(__DIR__);
$read = static fn (string $path): string => is_file($root . '/' . $path) ? (string) file_get_contents($root . '/' . $path) : '';

$js = $read('public/assets/newsic-record-grid.js');
$trunkView = $read('resources/views/newsic/_trunks.php') . $read('resources/views/newsic/_record_grid.php');
$gridView = $read('resources/views/newsic/_grid_section.php') . $read('resources/views/newsic/_record_grid.php');
$showView = $read('resources/views/newsic/show.php');

$assert($js !== '' && $trunkView !== '' && $gridView !== '' && $showView !== '', 'arquivos esperados existem');
$assert(
    !is_file($root . '/public/assets/newsic-trunks.js') && !is_file($root . '/public/assets/newsic-grid.js'),
    'cópias antigas do JS de grade removidas'
);
$assert(
    str_contains($trunkView, '/assets/newsic-record-grid.js') && str_contains($gridView, '/assets/newsic-record-grid.js')
    && !str_contains($trunkView, 'newsic-trunks.js') && !str_contains($gridView, 'newsic-grid.js'),
    'as duas views carregam o script unificado'
);
$assert(str_contains($js, "dataset.newsicRecordGrid === 'ready'"), 'guarda contra inicialização dupla');

foreach (['data-trunks-panel', 'data-trunk-row-template', 'data-trunk-toggle', 'data-trunk-save', 'data-trunk-feedback', 'data-trunk-row-form'] as $attribute) {
    $assert(str_contains($trunkView, $attribute) && str_contains($js, '[' . $attribute . ']'), 'contrato Troncos: ' . $attribute);
}
$assert(str_contains($trunkView, "'rows_id' => 'trunk-rows'") && str_contains($js, '#trunk-rows') && str_contains($js, 'trunkDirty'), 'contrato Troncos: linhas e estado alterado');
foreach (['data-grid-panel', 'data-grid-rows', 'data-grid-row-template', 'data-grid-toggle', 'data-grid-save', 'data-grid-feedback', 'data-grid-row-form'] as $attribute) {
    $assert(str_contains($gridView, $attribute) && str_contains($js, '[' . $attribute . ']'), 'contrato grades: ' . $attribute);
}
$assert(str_contains($gridView, 'data-grid-dirty') && str_contains($js, 'gridDirty'), 'contrato grades: estado alterado');
$assert(str_contains($trunkView, 'extension-new-row') && str_contains($gridView, 'extension-new-row') && str_contains($js, '.extension-new-row'), 'linhas novas identificadas pela mesma classe');

$assert(
    str_contains($showView, "'trunks-networks'") && str_contains($showView, "'routes-ura'")
    && str_contains($js, '#newsic-panel-trunks-networks') && str_contains($js, '#newsic-panel-routes-ura'),
    'painéis de abas usados para ler o erro do servidor'
);
$assert(
    str_contains($js, 'Preencha ou remova a linha nova em branco antes de salvar.') && str_contains($js, 'data-record-remove')
    && str_contains($js, 'reportValidity') && str_contains($js, "redirect: 'manual'"),
    'regra de linha nova em branco, remoção de linha nova, validação nativa e fluxo de salvar'
);

echo "OK: JS de grade unificado, contrato de atributos com as views, regra de linha nova em branco e painéis de erro.\n";
