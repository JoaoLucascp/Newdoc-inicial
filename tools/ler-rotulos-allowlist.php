<?php

declare(strict_types=1);

use NewDoc\Import\AllowedXlsxLabels;

require_once __DIR__ . '/AllowedXlsxLabels.php';

function usage(): void
{
    fwrite(
        STDOUT,
        "Uso: php tools/ler-rotulos-allowlist.php <arquivo.xlsx> <allowlist.json> <layout_id> [relatorio.json]\n"
        . "Somente células explicitamente aprovadas são comparadas. O relatório não contém valores de células.\n"
    );
}

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    usage();
    exit(0);
}

if (count($argv) < 4 || count($argv) > 5) {
    usage();
    exit(2);
}

[$script, $xlsxPath, $allowlistPath, $layoutId] = $argv;
$outputPath = $argv[4] ?? null;

try {
    if (!is_file($allowlistPath) || !is_readable($allowlistPath) || filesize($allowlistPath) > 256 * 1024) {
        throw new RuntimeException('Allowlist indisponível ou acima do limite.');
    }

    $json = file_get_contents($allowlistPath);
    if (!is_string($json)) {
        throw new RuntimeException('Allowlist indisponível.');
    }

    $configuration = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    if (
        !is_array($configuration)
        || ($configuration['version'] ?? null) !== 1
        || !isset($configuration['layouts'])
        || !is_array($configuration['layouts'])
        || !isset($configuration['layouts'][$layoutId])
        || !is_array($configuration['layouts'][$layoutId])
    ) {
        throw new RuntimeException('Layout não aprovado.');
    }

    $result = AllowedXlsxLabels::inspect($xlsxPath, $configuration['layouts'][$layoutId]);
    $report = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if ($outputPath !== null) {
        $inputRealPath = realpath($xlsxPath);
        $allowlistRealPath = realpath($allowlistPath);
        $outputRealPath = realpath($outputPath);
        if (
            file_exists($outputPath)
            || ($outputRealPath !== false && in_array($outputRealPath, [$inputRealPath, $allowlistRealPath], true))
        ) {
            throw new RuntimeException('O destino do relatório já existe ou conflita com uma entrada.');
        }
        if (file_put_contents($outputPath, $report . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível gravar o relatório agregado.');
        }
        fwrite(STDOUT, "OK: dry-run concluído; relatório agregado gravado sem valores de células.\n");
    } else {
        fwrite(STDOUT, $report . PHP_EOL);
    }
} catch (Throwable) {
    fwrite(STDERR, "ERRO: execução interrompida; verifique o arquivo, a allowlist e o layout. Nenhum valor de célula foi exibido.\n");
    exit(1);
}
