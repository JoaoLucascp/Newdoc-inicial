<?php

declare(strict_types=1);

$root = getcwd();
$edits = [];

// ---------- resources/views/newsic/show.php ----------
$f = 'resources/views/newsic/show.php';

$edits[$f][] = [
<<<'OLD'
    'trunks-ura' => ['label' => 'Troncos e URA', 'sections' => ['trunks', 'ura_options']],
    'routes-networks' => ['label' => 'Direcionamentos e redes', 'sections' => ['routings', 'networks']],
OLD,
<<<'NEW'
    'trunks-networks' => ['label' => 'Troncos e Rede', 'sections' => ['trunks', 'networks']],
    'routes-ura' => ['label' => 'Direcionamentos e URA', 'sections' => ['routings', 'ura_options']],
NEW,
];

$edits[$f][] = [
<<<'OLD'
    'trunks' => 'trunks-ura',
    'ura_options' => 'trunks-ura',
    'routings' => 'routes-networks',
    'networks' => 'routes-networks',
];
OLD,
<<<'NEW'
    'trunks' => 'trunks-networks',
    'networks' => 'trunks-networks',
    'routings' => 'routes-ura',
    'ura_options' => 'routes-ura',
];
$sectionsByType = [];
foreach ($sections as $loadedSection) {
    $sectionsByType[$loadedSection['type']] = $loadedSection;
}
NEW,
];

$edits[$f][] = [
<<<'OLD'
            <?php foreach ($sections as $sectionIndex => $section): ?>
                <?php if (!in_array($section['type'], $tab['sections'], true)) { continue; } ?>
OLD,
<<<'NEW'
            <?php foreach ($tab['sections'] as $sectionType): ?>
                <?php $section = $sectionsByType[$sectionType] ?? null; ?>
                <?php if ($section === null) { continue; } ?>
NEW,
];

// ---------- tests/newsic_show_tabs.php ----------
$f = 'tests/newsic_show_tabs.php';

$edits[$f][] = [
<<<'OLD'
    $trunksPanel = strpos($html, 'id="newsic-panel-trunks-ura"');
    $networksPanel = strpos($html, 'id="newsic-panel-routes-networks"');
OLD,
<<<'NEW'
    $trunksPanel = strpos($html, 'id="newsic-panel-trunks-networks"');
    $routesPanel = strpos($html, 'id="newsic-panel-routes-ura"');
NEW,
];

$edits[$f][] = [
<<<'OLD'
    $trunksTitle = $trunksPanel === false ? false : strpos($html, 'Troncos', $trunksPanel);
    $uraTitle = $trunksPanel === false ? false : strpos($html, 'Opções de URA', $trunksPanel);
    $routingsTitle = $networksPanel === false ? false : strpos($html, 'Direcionamentos', $networksPanel);
    $networksTitle = $networksPanel === false ? false : strpos($html, 'Redes', $networksPanel);
OLD,
<<<'NEW'
    $trunksTitle = $trunksPanel === false ? false : strpos($html, 'Troncos', $trunksPanel);
    $networksTitle = $trunksPanel === false ? false : strpos($html, 'Redes', $trunksPanel);
    $routingsTitle = $routesPanel === false ? false : strpos($html, 'Direcionamentos', $routesPanel);
    $uraTitle = $routesPanel === false ? false : strpos($html, 'Opções de URA', $routesPanel);
NEW,
];

$edits[$f][] = [
<<<'OLD'
        $serverPanel !== false && $extensionsPanel !== false && $trunksPanel !== false && $networksPanel !== false
        && $serverTitle !== false && $serverTitle < $extensionsPanel
        && $credentialNotice !== false && $credentialNotice < $extensionsPanel
        && $extensionsTitle !== false && $extensionsTitle < $trunksPanel
        && $trunksTitle !== false && $trunksTitle < $networksPanel
        && $uraTitle !== false && $uraTitle < $networksPanel
        && $routingsTitle !== false && $networksTitle !== false,
OLD,
<<<'NEW'
        $serverPanel !== false && $extensionsPanel !== false && $trunksPanel !== false && $routesPanel !== false
        && $serverTitle !== false && $serverTitle < $extensionsPanel
        && $credentialNotice !== false && $credentialNotice < $extensionsPanel
        && $extensionsTitle !== false && $extensionsTitle < $trunksPanel
        && $trunksTitle !== false && $trunksTitle < $routesPanel
        && $networksTitle !== false && $networksTitle < $routesPanel
        && $routingsTitle !== false && $uraTitle !== false && $routingsTitle < $uraTitle,
NEW,
];

$edits[$f][] = [
    "    \$trunkTabStart = strpos(\$trunkPageHtml, 'id=\"newsic-panel-trunks-ura\"');",
    "    \$trunkTabStart = strpos(\$trunkPageHtml, 'id=\"newsic-panel-trunks-networks\"');",
];

$edits[$f][] = [
    "    \$trunkTabEnd = strpos(\$trunkPageHtml, 'id=\"newsic-panel-routes-networks\"');",
    "    \$trunkTabEnd = strpos(\$trunkPageHtml, 'id=\"newsic-panel-routes-ura\"');",
];

$edits[$f][] = [
    "'data-active-tab=\"trunks-ura\"'",
    "'data-active-tab=\"trunks-networks\"'",
];

$edits[$f][] = [
<<<'OLD'
    $assert(
        str_contains($trunkTab, 'Opções de URA')
        && str_contains($trunkTab, 'aria-controls="newsic-add-1-ura_options"')
        && str_contains($trunkTab, 'Adicionar registro')
        && str_contains($trunkTab, '/assets/newsic-trunks.css?v=1')
        && str_contains($trunkTab, '/assets/newsic-trunks.js?v=1'),
        'seção de URA permanece inalterada e os assets de troncos são carregados'
    );
OLD,
<<<'NEW'
    $routesTabStart = strpos($trunkPageHtml, 'id="newsic-panel-routes-ura"');
    $routesTab = $routesTabStart === false ? '' : substr($trunkPageHtml, $routesTabStart);
    $assert(
        str_contains($trunkPageHtml, 'Troncos e Rede')
        && str_contains($trunkPageHtml, 'Direcionamentos e URA')
        && !str_contains($trunkPageHtml, 'Troncos e URA')
        && !str_contains($trunkPageHtml, 'Direcionamentos e redes')
        && str_contains($trunkTab, 'Redes')
        && !str_contains($trunkTab, 'Opções de URA')
        && !str_contains($trunkTab, 'Direcionamentos')
        && str_contains($trunkTab, '/assets/newsic-trunks.css?v=1')
        && str_contains($trunkTab, '/assets/newsic-trunks.js?v=1')
        && $routesTab !== ''
        && str_contains($routesTab, 'Direcionamentos')
        && str_contains($routesTab, 'Opções de URA')
        && str_contains($routesTab, 'aria-controls="newsic-add-1-ura_options"')
        && str_contains($routesTab, 'Adicionar registro')
        && !str_contains($routesTab, 'data-trunks-panel'),
        'Troncos e Rede juntos e Direcionamentos e URA na outra aba, sem mistura de conteúdo'
    );
NEW,
];

// ---------- validação completa antes de gravar ----------
$fail = static function (string $message): never {
    fwrite(STDERR, "ERRO: {$message}\nNenhum arquivo foi alterado.\n");
    exit(1);
};

$output = [];
foreach ($edits as $path => $pairs) {
    $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    if (!is_file($file)) {
        $fail("arquivo não encontrado: {$path} (rode na raiz do projeto).");
    }
    $raw = (string) file_get_contents($file);
    $crlf = str_contains($raw, "\r\n");
    $text = str_replace("\r\n", "\n", $raw);
    foreach ($pairs as $index => [$old, $new]) {
        $old = str_replace("\r\n", "\n", $old);
        $new = str_replace("\r\n", "\n", $new);
        $count = substr_count($text, $old);
        if ($count !== 1) {
            $fail("{$path}: trecho #" . ($index + 1) . " encontrado {$count} vez(es); esperado 1. O arquivo difere do esperado ou a troca já foi aplicada.");
        }
        $text = str_replace($old, $new, $text);
    }
    $output[$file] = $crlf ? str_replace("\n", "\r\n", $text) : $text;
}

foreach ($output as $file => $content) {
    if (file_put_contents($file, $content) === false) {
        fwrite(STDERR, "ERRO ao gravar {$file}. Use: git checkout -- resources tests\n");
        exit(1);
    }
    echo 'Atualizado: ' . substr($file, strlen($root) + 1) . "\n";
}

foreach (array_keys($output) as $file) {
    passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $status);
    if ($status !== 0) {
        fwrite(STDERR, "Erro de sintaxe em {$file}. Reverta com: git checkout -- resources tests\n");
        exit(1);
    }
}
echo "Concluído. Rode: php tests/run.php\n";