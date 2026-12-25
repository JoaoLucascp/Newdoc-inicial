<?php

declare(strict_types=1);

/**
 * Proposes deterministic human-review samples from structural XLSX metadata.
 * Never opens workbooks and never reads cell values, formulas or shared strings.
 */

const HEADER_PROPOSAL_FAMILIES = [
    'INVENTARIO' => ['names' => ['inventário'], 'rows' => [1]],
    'REDE' => ['names' => ['rede'], 'rows' => [1, 2]],
    'URA' => ['names' => ['ura'], 'rows' => [2, 6]],
    'DIRECIONAMENTO' => ['names' => ['direcionamento'], 'rows' => [1]],
    'NEWBOT' => ['names' => ['informações newbot'], 'rows' => [1, 2, 6, 7]],
];

function proposalNormalize(string $value): string
{
    $value = strtr($value, [
        'Á' => 'á', 'À' => 'à', 'Â' => 'â', 'Ã' => 'ã', 'Ä' => 'ä',
        'É' => 'é', 'È' => 'è', 'Ê' => 'ê', 'Ë' => 'ë',
        'Í' => 'í', 'Ì' => 'ì', 'Î' => 'î', 'Ï' => 'ï',
        'Ó' => 'ó', 'Ò' => 'ò', 'Ô' => 'ô', 'Õ' => 'õ', 'Ö' => 'ö',
        'Ú' => 'ú', 'Ù' => 'ù', 'Û' => 'û', 'Ü' => 'ü', 'Ç' => 'ç',
    ]);
    $value = strtolower(trim($value));
    $normalized = preg_replace('/\s+/u', ' ', $value);
    return is_string($normalized) ? $normalized : $value;
}

function proposalValidateSheet(array $sheet): void
{
    if (!isset($sheet['file'], $sheet['sheet'], $sheet['status'], $sheet['rows'])
        || !is_string($sheet['file']) || $sheet['file'] === ''
        || !is_string($sheet['sheet']) || $sheet['sheet'] === ''
        || !is_string($sheet['status']) || !is_array($sheet['rows'])) {
        throw new RuntimeException('Registro de aba inválido.');
    }

    $path = str_replace('\\', '/', $sheet['file']);
    if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1
        || in_array('..', explode('/', $path), true)) {
        throw new RuntimeException('Caminho relativo inseguro no inventário.');
    }
    if (count($sheet['rows']) > 40) {
        throw new RuntimeException('Limite de linhas estruturais excedido.');
    }

    $seen = [];
    foreach ($sheet['rows'] as $row) {
        if (!is_array($row) || !isset($row['row'], $row['cells'], $row['coordinates'], $row['truncated'])
            || !is_int($row['row']) || $row['row'] < 1 || $row['row'] > 40
            || !is_int($row['cells']) || $row['cells'] < 0
            || !is_array($row['coordinates']) || !is_bool($row['truncated'])
            || isset($seen[$row['row']]) || count($row['coordinates']) > 256
            || count($row['coordinates']) > $row['cells']) {
            throw new RuntimeException('Linha estrutural inválida.');
        }
        $seen[$row['row']] = true;
        foreach ($row['coordinates'] as $coordinate) {
            if (!is_string($coordinate)
                || preg_match('/^[A-Z]{1,3}' . $row['row'] . '$/', $coordinate) !== 1) {
                throw new RuntimeException('Coordenada incompatível com a linha.');
            }
        }
    }
}

function proposalSignature(array $rows): string
{
    usort($rows, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);
    $signature = [];
    foreach ($rows as $row) {
        $columns = [];
        foreach ($row['coordinates'] as $coordinate) {
            if (preg_match('/^([A-Z]{1,3})[1-9][0-9]{0,6}$/', $coordinate, $matches) !== 1) {
                throw new RuntimeException('Coordenada inválida.');
            }
            $columns[] = $matches[1];
        }
        $signature[] = [$row['row'], $row['cells'], $columns, $row['truncated']];
    }
    return hash('sha256', json_encode($signature, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function proposalCandidateRows(array $sheet, array $wantedRows): array
{
    $byNumber = [];
    foreach ($sheet['rows'] as $row) {
        $byNumber[$row['row']] = $row;
    }

    $result = [];
    foreach ($wantedRows as $number) {
        if (!isset($byNumber[$number])) {
            continue;
        }
        $row = $byNumber[$number];
        $result[] = [
            'row' => $number,
            'coordinates' => $row['coordinates'],
            'truncated' => $row['truncated'],
            'review_reason' => 'candidate_by_layout_pattern_only',
        ];
    }
    return $result;
}

function proposalCompareSheets(array $a, array $b): int
{
    $file = strnatcasecmp($a['file'], $b['file']);
    return $file !== 0 ? $file : strcasecmp($a['sheet'], $b['sheet']);
}

function proposalBuild(array $inventory): array
{
    if (($inventory['mode'] ?? null) !== 'structural_metadata_only'
        || ($inventory['max_rows'] ?? null) !== 40
        || !isset($inventory['sheets']) || !is_array($inventory['sheets'])
        || count($inventory['sheets']) > 5000) {
        throw new RuntimeException('Inventário estrutural não reconhecido.');
    }

    $families = [];
    foreach ($inventory['sheets'] as $sheet) {
        if (!is_array($sheet)) {
            throw new RuntimeException('Aba inválida.');
        }
        proposalValidateSheet($sheet);
        if ($sheet['status'] !== 'OK') {
            continue;
        }
        $name = proposalNormalize($sheet['sheet']);
        foreach (HEADER_PROPOSAL_FAMILIES as $family => $config) {
            if (in_array($name, $config['names'], true)) {
                $sheet['_signature'] = proposalSignature($sheet['rows']);
                $families[$family][] = $sheet;
                break;
            }
        }
    }

    $summary = [];
    $samples = [];
    foreach (HEADER_PROPOSAL_FAMILIES as $family => $config) {
        $sheets = $families[$family] ?? [];
        $groups = [];
        foreach ($sheets as $sheet) {
            $groups[$sheet['_signature']][] = $sheet;
        }
        uasort($groups, static function (array $a, array $b): int {
            $count = count($b) <=> count($a);
            return $count !== 0 ? $count : strcmp($a[0]['_signature'], $b[0]['_signature']);
        });

        $summary[$family] = [
            'tabs_found' => count($sheets),
            'distinct_signatures' => count($groups),
            'modal_signature_frequency' => $groups === [] ? 0 : count(reset($groups)),
        ];

        $selected = [];
        $usedFiles = [];
        $rank = 0;
        foreach ($groups as $signature => $group) {
            $rank++;
            usort($group, 'proposalCompareSheets');
            $targetForRank = $rank === 1 ? 2 : 1;
            $addedForRank = 0;
            foreach ($group as $sheet) {
                $fileKey = proposalNormalize(str_replace('\\', '/', $sheet['file']));
                if (isset($usedFiles[$fileKey])) {
                    continue;
                }
                $usedFiles[$fileKey] = true;
                $selected[] = [
                    'sheet' => $sheet,
                    'signature_rank' => $rank,
                    'signature_frequency' => count($group),
                    'signature_id' => substr($signature, 0, 12),
                ];
                $addedForRank++;
                if ($addedForRank >= $targetForRank || count($selected) >= 3) {
                    break;
                }
            }
            if (count($selected) >= 3) {
                break;
            }
        }

        foreach ($selected as $index => $selection) {
            $sheet = $selection['sheet'];
            $samples[] = [
                'sample_id' => strtolower($family) . '-' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'family' => $family,
                'file' => str_replace('\\', '/', $sheet['file']),
                'sheet' => $sheet['sheet'],
                'signature_id' => $selection['signature_id'],
                'signature_rank' => $selection['signature_rank'],
                'signature_frequency' => $selection['signature_frequency'],
                'candidate_rows' => proposalCandidateRows($sheet, $config['rows']),
                'approval_status' => 'PENDING_HUMAN_REVIEW',
                'text_extraction_authorized' => false,
            ];
        }
    }

    return [
        'mode' => 'structural_candidate_proposal_only',
        'source_mode' => 'structural_metadata_only',
        'text_extraction_performed' => false,
        'cell_values_read' => false,
        'shared_strings_opened' => false,
        'automatic_approval' => false,
        'summary' => $summary,
        'samples' => $samples,
    ];
}

function proposalMain(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        fwrite(STDOUT, "Uso: php tools/propor-allowlists-cabecalhos-xlsx.php [inventario.json] [proposta.json]\n");
        return 0;
    }

    $input = $argv[1] ?? (getcwd() . DIRECTORY_SEPARATOR . 'inventario-coordenadas-cabecalhos.json');
    $output = $argv[2] ?? (getcwd() . DIRECTORY_SEPARATOR . 'proposta-allowlists-cabecalhos.json');
    if (!is_file($input) || !is_readable($input) || filesize($input) > 16 * 1024 * 1024) {
        fwrite(STDERR, "ERRO: inventário indisponível ou acima do limite.\n");
        return 1;
    }
    $inputReal = realpath($input);
    $outputReal = realpath($output);
    if ($inputReal !== false && $outputReal !== false && $inputReal === $outputReal) {
        fwrite(STDERR, "ERRO: o relatório não pode sobrescrever o inventário.\n");
        return 1;
    }
    if (file_exists($output) || !is_writable(dirname($output))) {
        fwrite(STDERR, "ERRO: destino já existe ou diretório não permite gravação.\n");
        return 1;
    }

    try {
        $raw = file_get_contents($input);
        if (!is_string($raw)) {
            throw new RuntimeException('Falha ao ler inventário.');
        }
        $inventory = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($inventory)) {
            throw new RuntimeException('JSON inválido.');
        }
        $proposal = proposalBuild($inventory);
        $json = json_encode(
            $proposal,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
        $temporary = $output . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false || !rename($temporary, $output)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Falha ao publicar proposta.');
        }

        fwrite(STDOUT, "Proposta estrutural de allowlists concluída.\n");
        fwrite(STDOUT, 'Famílias analisadas: ' . count($proposal['summary']) . "\n");
        fwrite(STDOUT, 'Amostras selecionadas: ' . count($proposal['samples']) . "\n");
        fwrite(STDOUT, "Nenhum XLSX, texto, valor, fórmula ou shared string foi lido.\n");
        fwrite(STDOUT, "Nenhuma allowlist foi aprovada automaticamente.\n");
        fwrite(STDOUT, "Relatório: {$output}\n");
        return 0;
    } catch (Throwable) {
        fwrite(STDERR, "ERRO: proposta interrompida; inventário inválido ou estrutura não permitida.\n");
        return 1;
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(proposalMain($argv));
}
