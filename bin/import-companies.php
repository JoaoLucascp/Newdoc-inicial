<?php

declare(strict_types=1);

/**
 * Simulação (dry-run) de importação de empresas a partir de planilhas.
 * NESTA VERSÃO NADA É GRAVADO: o banco é aberto em modo somente consulta.
 *
 * Uso: php bin/import-companies.php <pasta> [--nivel=completo|grupo|ultimo] [--recursivo]
 *                                           [--agrupadores="PASTA A,PASTA B"] [--resumo]
 *                                           [--relatorio=<arquivo.csv>]
 */

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

use NewDoc\CompanyImportPlanner;
use NewDoc\Database;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fail = static function (string $message): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit(2);
};

$missing = array_values(array_filter(['zip', 'simplexml', 'dom', 'xmlreader', 'mbstring', 'pdo_sqlite'], static fn (string $extension): bool => !extension_loaded($extension)));
if ($missing !== []) {
    $fail('Extensões PHP ausentes: ' . implode(', ', $missing) . '. Habilite-as no php.ini e tente novamente.');
}

$directory = null;
$level = 'completo';
$recursive = false;
$summaryOnly = false;
$reportPath = null;
$groupers = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--recursivo') {
        $recursive = true;
    } elseif ($argument === '--resumo') {
        $summaryOnly = true;
    } elseif (str_starts_with($argument, '--nivel=')) {
        $level = substr($argument, 8);
    } elseif (str_starts_with($argument, '--agrupadores=')) {
        $groupers = array_values(array_filter(array_map('trim', explode(',', substr($argument, 14))), static fn (string $value): bool => $value !== ''));
    } elseif (str_starts_with($argument, '--relatorio=')) {
        $reportPath = substr($argument, 12);
    } elseif ($argument === '--apply' || $argument === '--gravar') {
        $fail('A gravação ainda não está habilitada nesta versão. Revise a simulação e peça a liberação do modo de gravação.');
    } elseif (str_starts_with($argument, '--')) {
        $fail('Opção desconhecida: ' . $argument);
    } elseif ($directory === null) {
        $directory = $argument;
    } else {
        $fail('Informe apenas uma pasta.');
    }
}
if ($directory === null || !is_dir($directory)) {
    $fail('Uso: php bin/import-companies.php <pasta> [--nivel=completo|grupo|ultimo] [--recursivo] [--agrupadores="A,B"] [--resumo] [--relatorio=arquivo.csv]');
}
if (!in_array($level, CompanyImportPlanner::LEVELS, true)) {
    $fail('--nivel deve ser: ' . implode(', ', CompanyImportPlanner::LEVELS));
}

$databasePath = Database::path();
$existing = [];
if (is_file($databasePath) && filesize($databasePath) > 0) {
    $pdo = Database::connection();
    $pdo->exec('PRAGMA query_only = ON');
    $existing = $pdo->query('SELECT id, name, cnpj FROM companies')->fetchAll();
    $pdo = null;
    Database::resetConnection();
}

$files = CompanyImportPlanner::scan($directory, $recursive);
$plan = (new CompanyImportPlanner($existing, $level, $groupers))->plan($files);
$summary = $plan['summary'];

$line = static function (string $text = ''): void {
    echo $text . PHP_EOL;
};
$line('=== NewDOC — SIMULAÇÃO de importação de empresas (nada foi gravado) ===');
$line('Pasta: ' . $directory . ($recursive ? ' (com subpastas)' : ''));
$line('Nível do nome da empresa: ' . $level . ' | Empresas já cadastradas no banco: ' . count($existing));
if ($groupers !== []) {
    $line('Pastas de agrupamento removidas do nome: ' . implode('; ', $groupers));
}
$line();
$line('ARQUIVOS: ' . $summary['arquivos'] . ' encontrados -> ' . $summary['usados'] . ' usados, ' . $summary['ignorados'] . ' ignorados, ' . $summary['erros'] . ' com erro');
$line('EMPRESAS CANDIDATAS (após juntar arquivos da mesma empresa): ' . count($plan['candidates']));
$line('  NOVAS (seriam cadastradas): ' . $summary['novas']);
$line('  JÁ EXISTEM no banco (seriam ignoradas): ' . $summary['existentes']);
$line('  PARECIDAS com empresas existentes (revisar antes): ' . $summary['parecidas']);
$line('  INVÁLIDAS (não seriam cadastradas): ' . $summary['invalidas']);
$line('  Novas/parecidas sem CNPJ: ' . $summary['sem_cnpj'] . ' | com CNPJ/CPF de dígitos inválidos: ' . $summary['cnpj_invalido']);

if (!$summaryOnly) {
    $groups = [
        'nova' => 'NOVAS',
        'parecida' => 'PARECIDAS COM EXISTENTES',
        'existente' => 'JÁ EXISTEM',
        'invalida' => 'INVÁLIDAS',
    ];
    foreach ($groups as $classification => $title) {
        $items = array_values(array_filter($plan['candidates'], static fn (array $c): bool => $c['classification'] === $classification));
        if ($items === []) {
            continue;
        }
        $line();
        $line('--- ' . $title . ' (' . count($items) . ') ---');
        foreach ($items as $item) {
            $text = '  ' . ($item['name'] ?? '(sem nome)') . '  [' . count($item['files']) . ' arquivo(s); confiança ' . $item['confidence'] . ']';
            if (($item['cnpj'] ?? null) !== null) {
                $text .= ' CNPJ: ' . $item['cnpj'];
            }
            $line($text);
            foreach ($item['matches'] as $match) {
                $line('      = id ' . $match['id'] . ' "' . $match['name'] . '" (' . $match['reason'] . ')');
            }
            foreach ($item['warnings'] as $warning) {
                $line('      ! ' . $warning);
            }
        }
    }
    $skipped = array_values(array_filter($plan['files'], static fn (array $f): bool => $f['status'] !== 'ok'));
    if ($skipped !== []) {
        $line();
        $line('--- ARQUIVOS IGNORADOS OU COM ERRO (' . count($skipped) . ') ---');
        foreach ($skipped as $file) {
            $line('  [' . $file['status'] . '] ' . $file['file'] . ' -> ' . $file['reason']);
        }
    }
}

$groupStats = [];
foreach ($plan['candidates'] as $candidate) {
    if (($candidate['group'] ?? null) !== null && $candidate['name'] !== null) {
        $groupStats[$candidate['group']][$candidate['name']] = true;
    }
}
$groupStats = array_filter($groupStats, static fn (array $names): bool => count($names) >= 2);
uasort($groupStats, static fn (array $a, array $b): int => count($b) <=> count($a));
if ($groupStats !== [] && !$summaryOnly) {
    $line();
    $line('--- PASTAS QUE REÚNEM VÁRIAS EMPRESAS (decida se são empresas ou só pastas de agrupamento) ---');
    foreach (array_slice($groupStats, 0, 20, true) as $group => $names) {
        $line('  ' . $group . ' -> ' . count($names) . ' nomes distintos');
    }
    $line('  Se alguma for apenas uma pasta de agrupamento (não uma empresa), repita a simulação com --agrupadores="NOME A,NOME B".');
}

if ($reportPath !== null) {
    $handle = fopen($reportPath, 'wb');
    if ($handle === false) {
        $fail('Não foi possível criar o relatório: ' . $reportPath);
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, ['classificacao', 'empresa', 'cnpj', 'confianca', 'arquivos', 'existente_id', 'existente_nome', 'avisos'], ';', '"', '');
    foreach ($plan['candidates'] as $item) {
        $match = $item['matches'][0] ?? null;
        fputcsv($handle, [
            $item['classification'],
            $item['name'] ?? '',
            $item['cnpj'] ?? '',
            $item['confidence'],
            implode(' | ', $item['files']),
            $match['id'] ?? '',
            $match['name'] ?? '',
            implode(' | ', $item['warnings']),
        ], ';', '"', '');
    }
    fclose($handle);
    $line();
    $line('Relatório gravado em: ' . $reportPath);
}
$line();
$line('Nenhuma alteração foi feita no banco, nos documentos ou nas planilhas.');
