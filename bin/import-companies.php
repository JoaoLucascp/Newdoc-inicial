<?php

declare(strict_types=1);

/**
 * Simulação (dry-run) de importação de empresas a partir de planilhas.
 * NESTA VERSÃO NADA É GRAVADO: o banco é aberto em modo somente consulta.
 *
 * Regras: o nome da empresa vem do TÍTULO dentro da planilha; títulos exatamente iguais são agrupados;
 * igualdade/semelhança com o banco é só aviso; só .xls é ignorado; contrato padrão "inexistente".
 *
 * Uso: php bin/import-companies.php <pasta> [--agrupadores="PASTA A,PASTA B"] [--relatorio=<arquivo.csv>]
 *                                           [--resumo] [--lista] [--recursivo] [--separar-titulos-iguais]
 *                                           [--manifesto=<arquivo.json>]
 *                                           [--nivel=completo|grupo|ultimo]   (nível só vale para o plano B, pelo nome do arquivo)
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
$fullList = false;
$merge = true;
$reportPath = null;
$manifestPath = null;
$groupers = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--recursivo') {
        $recursive = true;
    } elseif ($argument === '--resumo') {
        $summaryOnly = true;
    } elseif ($argument === '--lista') {
        $fullList = true;
    } elseif ($argument === '--mesclar-mesmo-nome') {
        $merge = true;
    } elseif ($argument === '--separar-titulos-iguais') {
        $merge = false;
    } elseif (str_starts_with($argument, '--nivel=')) {
        $level = substr($argument, 8);
    } elseif (str_starts_with($argument, '--agrupadores=')) {
        $groupers = array_values(array_filter(array_map('trim', explode(',', substr($argument, 14))), static fn (string $value): bool => $value !== ''));
    } elseif (str_starts_with($argument, '--relatorio=')) {
        $reportPath = substr($argument, 12);
    } elseif (str_starts_with($argument, '--manifesto=')) {
        $manifestPath = substr($argument, 12);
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
    $fail('Uso: php bin/import-companies.php <pasta> [--agrupadores="A,B"] [--relatorio=arquivo.csv] [--manifesto=arquivo.json] [--resumo] [--lista] [--recursivo] [--separar-titulos-iguais] [--nivel=completo|grupo|ultimo]');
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
$plan = (new CompanyImportPlanner($existing, $level, $groupers, $merge))->plan($files);
$summary = $plan['summary'];

$line = static function (string $text = ''): void {
    echo $text . PHP_EOL;
};
$describe = static function (array $item): string {
    $text = '  ' . ($item['name'] ?? '(sem nome)') . '  <- ' . ($item['file'] ?? '?');
    $text .= ' [' . ($item['title_source'] ?? '?') . '; confiança ' . $item['confidence'] . ']';

    return $text;
};

$line('=== NewDOC — SIMULAÇÃO de importação de empresas (nada foi gravado) ===');
$line('Pasta: ' . $directory . ($recursive ? ' (com subpastas)' : ''));
$line('Empresas já cadastradas no banco: ' . count($existing) . ' | Títulos internos idênticos ' . ($merge ? 'AGRUPADOS em uma empresa candidata' : 'MANTIDOS separados por opção'));
if ($groupers !== []) {
    $line('Pastas de agrupamento (só para o nome do arquivo): ' . implode('; ', $groupers));
}
$line();
$line('ARQUIVOS: ' . $summary['arquivos'] . ' encontrados -> ' . $summary['usados'] . ' usados, ' . $summary['ignorados'] . ' ignorados, ' . $summary['erros'] . ' com erro');
$line('CADASTROS PLANEJADOS: ' . $summary['planejados'] . ' (status de contrato "' . CompanyImportPlanner::DEFAULT_CONTRACT_STATUS . '")');
$line('  Nome vindo do TÍTULO da planilha: ' . $summary['do_titulo'] . ' | do NOME DO ARQUIVO (plano B, revisar): ' . $summary['do_arquivo']);
$line('  Planilhas vinculadas: ' . $summary['fontes'] . ' | Newsic: ' . $summary['fontes_newsic'] . ' | Newbot: ' . $summary['fontes_newbot'] . ' | Newvoz: ' . $summary['fontes_newvoz'] . ' | serviço não identificado: ' . $summary['fontes_desconhecidas']);
$line('  Sem semelhança com o banco: ' . $summary['novas']);
$line('  IGUAL a empresa já cadastrada (exige decisão de vínculo no manifesto): ' . $summary['duplicadas']);
$line('  PARECIDA com empresa já cadastrada (exige decisão de vínculo no manifesto): ' . $summary['parecidas']);
$line('  Com nome repetido dentro desta importação: ' . $summary['repetidas']);
$line('  INVÁLIDAS (não seriam cadastradas): ' . $summary['invalidas']);
$line('  Sem CNPJ: ' . $summary['sem_cnpj'] . ' | com CNPJ/CPF de dígitos inválidos: ' . $summary['cnpj_invalido']);

if (!$summaryOnly) {
    $sections = [
        'ARQUIVOS IGNORADOS OU COM ERRO' => static fn (): array => array_values(array_filter($plan['files'], static fn (array $f): bool => $f['status'] !== 'ok')),
    ];
    $skipped = $sections['ARQUIVOS IGNORADOS OU COM ERRO']();
    if ($skipped !== []) {
        $line();
        $line('--- ARQUIVOS IGNORADOS OU COM ERRO (' . count($skipped) . ') ---');
        foreach ($skipped as $file) {
            $line('  [' . $file['status'] . '] ' . $file['file'] . ' -> ' . $file['reason']);
        }
    }

    $blocks = [
        'NOME OBTIDO DO NOME DO ARQUIVO (sem título válido; revisar)' => static fn (array $c): bool => ($c['title_source'] ?? '') === 'nome do arquivo (fallback)' && $c['classification'] !== 'invalida',
        'IGUAIS OU PARECIDAS COM O BANCO (exigem decisão de vínculo no manifesto)' => static fn (array $c): bool => in_array($c['classification'], ['duplicada', 'parecida'], true),
        'INVÁLIDAS' => static fn (array $c): bool => $c['classification'] === 'invalida',
        'TÍTULO SEM RELAÇÃO COM O NOME DO ARQUIVO (conferir a célula)' => static fn (array $c): bool => $c['confidence'] === 'média',
    ];
    foreach ($blocks as $title => $filter) {
        $items = array_values(array_filter($plan['candidates'], $filter));
        if ($items === []) {
            continue;
        }
        $line();
        $line('--- ' . $title . ' (' . count($items) . ') ---');
        foreach ($items as $item) {
            $line($describe($item));
            foreach ($item['matches'] as $match) {
                $line('      = id ' . $match['id'] . ' "' . $match['name'] . '" (' . $match['reason'] . ')');
            }
            foreach ($item['warnings'] as $warning) {
                $line('      ! ' . $warning);
            }
        }
    }
    $grouped = array_values(array_filter($plan['candidates'], static fn (array $c): bool => count($c['sources']) > 1));
    if ($grouped !== []) {
        $line();
        $line('--- EMPRESAS COM MAIS DE UMA PLANILHA (título interno idêntico) ---');
        foreach ($grouped as $item) {
            $line($describe($item));
            foreach ($item['sources'] as $source) {
                $line('      + ' . $source['file'] . ' [' . $source['service'] . ']');
            }
        }
    }
    if ($fullList) {
        $line();
        $line('--- TODOS OS CADASTROS PLANEJADOS ---');
        foreach ($plan['candidates'] as $item) {
            $line($describe($item));
        }
    }
}

$groupStats = [];
foreach ($plan['candidates'] as $candidate) {
    if (($candidate['group'] ?? null) !== null && $candidate['classification'] !== 'invalida') {
        $groupStats[$candidate['group']]['names'][(string) $candidate['name']] = true;
        $groupStats[$candidate['group']]['files'] = ($groupStats[$candidate['group']]['files'] ?? 0) + 1;
    }
}
$groupStats = array_filter($groupStats, static fn (array $stats): bool => count($stats['names']) >= 2);
uasort($groupStats, static fn (array $a, array $b): int => $b['files'] <=> $a['files']);
if ($groupStats !== [] && !$summaryOnly) {
    $informed = array_map(static fn (string $value): string => CompanyImportPlanner::normalizeName($value), $groupers);
    $line();
    $line('--- PASTAS (1º nível do nome do arquivo) QUE REÚNEM VÁRIAS PLANILHAS: possíveis agrupadores ---');
    foreach (array_slice($groupStats, 0, 25, true) as $group => $stats) {
        $line('  ' . $group . ' -> ' . $stats['files'] . ' planilha(s), ' . count($stats['names']) . ' nomes distintos' . (in_array(CompanyImportPlanner::normalizeName((string) $group), $informed, true) ? '  [já tratado como agrupador]' : ''));
    }
    $line('  Para tratar outra pasta como agrupador, repita a simulação com --agrupadores="NOME A,NOME B".');
}

if ($reportPath !== null) {
    $handle = fopen($reportPath, 'wb');
    if ($handle === false) {
        $fail('Não foi possível criar o relatório: ' . $reportPath);
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, ['classificacao', 'empresa', 'origem_do_nome', 'celula', 'nome_no_arquivo', 'pasta_agrupadora', 'status_contrato', 'arquivo', 'cnpj', 'confianca', 'existente_id', 'existente_nome', 'avisos'], ';', '"', '');
    foreach ($plan['candidates'] as $item) {
        $match = $item['matches'][0] ?? null;
        fputcsv($handle, [
            $item['classification'],
            $item['name'] ?? '',
            $item['title_source'] ?? '',
            $item['title_cell'] ?? '',
            $item['file_hint'] ?? '',
            $item['group'] ?? '',
            $item['contract_status'],
            implode(' | ', $item['files']),
            $item['cnpj'] ?? '',
            $item['confidence'],
            $match['id'] ?? '',
            $match['name'] ?? '',
            implode(' | ', $item['warnings']),
        ], ';', '"', '');
    }
    fclose($handle);
    $line();
    $line('Relatório gravado em: ' . $reportPath);
}
if ($manifestPath !== null) {
    $manifest = [
        'version' => 1,
        'generated_at' => gmdate('c'),
        'mode' => 'dry-run',
        'rule' => $merge ? 'títulos internos exatamente iguais são agrupados' : 'títulos internos são mantidos separados',
        'companies' => array_map(static function (array $item): array {
            return [
                'name' => $item['name'],
                'classification' => $item['classification'],
                'sources' => $item['sources'],
                'warnings' => $item['warnings'],
                'suggested_action' => $item['classification'] === 'nova' ? 'criar' : 'revisar',
            ];
        }, $plan['candidates']),
    ];
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($manifestPath, $json . PHP_EOL, LOCK_EX) === false) {
        $fail('Não foi possível criar o manifesto: ' . $manifestPath);
    }
    $line('Manifesto de revisão gravado em: ' . $manifestPath);
}
$line();
$line('Nenhuma alteração foi feita no banco, nos documentos ou nas planilhas.');
