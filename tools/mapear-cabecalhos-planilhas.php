<?php
declare(strict_types=1);

/**
 * Inventário estrutural seguro de abas XLSX.
 *
 * Não extrai textos, sharedStrings, fórmulas ou valores de células.
 * Registra somente metadados estruturais: dimensão declarada, contagens,
 * estilos numéricos e quantidade de células mescladas.
 *
 * Não acessa SQLite e não altera arquivos de origem.
 *
 * Uso:
 * php tools/mapear-cabecalhos-planilhas.php [pasta] [saida.csv]
 */

const MAX_METADATA_XML_BYTES = 8 * 1024 * 1024;
const MAX_WORKSHEET_XML_BYTES = 128 * 1024 * 1024;

function readEntry(ZipArchive $zip, string $name, int $limit): string
{
    $stat = $zip->statName($name);
    if ($stat === false || (int) ($stat['size'] ?? 0) > $limit) {
        throw new RuntimeException('Entrada XML ausente ou acima do limite.');
    }
    $stream = $zip->getStream($name);
    if ($stream === false) {
        throw new RuntimeException('Não foi possível abrir a entrada XML.');
    }
    try {
        $data = stream_get_contents($stream, $limit + 1);
    } finally {
        fclose($stream);
    }
    if ($data === false || strlen($data) > $limit) {
        throw new RuntimeException('Falha ou limite excedido ao ler XML.');
    }
    return $data;
}

function parseMetadataXml(string $xml): DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('XML de metadados inválido.');
        }
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new RuntimeException('XML de metadados inválido.');
            }
        }
        return $dom;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function resolveWorksheetPath(string $target): ?string
{
    $target = str_replace('\\\\', '/', trim($target));
    if ($target === '' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $target)) {
        return null;
    }
    $parts = str_starts_with($target, '/') ? [] : ['xl'];
    foreach (explode('/', ltrim($target, '/')) as $part) {
        if ($part === '' || $part === '.') continue;
        if ($part === '..') {
            if ($parts === []) return null;
            array_pop($parts);
        } else {
            $parts[] = $part;
        }
    }
    return $parts ? implode('/', $parts) : null;
}

/**
 * Percorre apenas a estrutura XML. Não chama readString(), não lê nós de
 * texto e não abre xl/sharedStrings.xml.
 */
function inspectWorksheetStructure(ZipArchive $zip, string $entry): array
{
    $xml = readEntry($zip, $entry, MAX_WORKSHEET_XML_BYTES);
    $reader = new XMLReader();
    if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('Não foi possível iniciar a leitura estrutural.');
    }

    $dimension = '';
    $rows = 0;
    $cells = 0;
    $styledCells = 0;
    $styleCounts = [];
    $mergedRanges = 0;

    try {
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) continue;

            switch ($reader->localName) {
                case 'dimension':
                    $dimension = $reader->getAttribute('ref') ?? '';
                    break;
                case 'row':
                    $rows++;
                    break;
                case 'c':
                    $cells++;
                    $style = $reader->getAttribute('s');
                    if ($style !== null && $style !== '') {
                        $styledCells++;
                        $styleCounts[$style] = ($styleCounts[$style] ?? 0) + 1;
                    }
                    break;
                case 'mergeCell':
                    $mergedRanges++;
                    break;
            }
        }
    } finally {
        $reader->close();
    }

    ksort($styleCounts, SORT_NUMERIC);
    return [
        'dimension' => $dimension,
        'rows' => $rows,
        'cells' => $cells,
        'styled_cells' => $styledCells,
        'style_profile' => json_encode($styleCounts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'merged_ranges' => $mergedRanges,
    ];
}

function inspectWorkbook(string $path, string $relative): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return [[
            'arquivo' => $relative, 'aba' => '', 'dimensao' => '',
            'linhas' => 0, 'celulas' => 0, 'celulas_com_estilo' => 0,
            'perfil_estilos' => '{}', 'intervalos_mesclados' => 0,
            'status' => 'ERRO_AO_ABRIR',
        ]];
    }

    $out = [];
    try {
        $workbook = parseMetadataXml(readEntry($zip, 'xl/workbook.xml', MAX_METADATA_XML_BYTES));
        $rels = parseMetadataXml(readEntry($zip, 'xl/_rels/workbook.xml.rels', MAX_METADATA_XML_BYTES));
        $wx = new DOMXPath($workbook);
        $rx = new DOMXPath($rels);
        $sheets = $wx->query('//*[local-name()="sheet"]');
        $relationships = $rx->query('//*[local-name()="Relationship"]');
        if (!$sheets || !$relationships) {
            throw new RuntimeException('Metadados de abas indisponíveis.');
        }

        $targets = [];
        foreach ($relationships as $rel) {
            if (strtolower($rel->getAttribute('TargetMode')) === 'external') continue;
            $targets[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }

        foreach ($sheets as $sheet) {
            $name = $sheet->getAttribute('name');
            $rid = $sheet->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id'
            );
            $entry = resolveWorksheetPath($targets[$rid] ?? '');
            if ($entry === null) {
                $out[] = [
                    'arquivo' => $relative, 'aba' => $name, 'dimensao' => '',
                    'linhas' => 0, 'celulas' => 0, 'celulas_com_estilo' => 0,
                    'perfil_estilos' => '{}', 'intervalos_mesclados' => 0,
                    'status' => 'CAMINHO_INVALIDO',
                ];
                continue;
            }

            try {
                $data = inspectWorksheetStructure($zip, $entry);
                $out[] = [
                    'arquivo' => $relative,
                    'aba' => $name,
                    'dimensao' => $data['dimension'],
                    'linhas' => $data['rows'],
                    'celulas' => $data['cells'],
                    'celulas_com_estilo' => $data['styled_cells'],
                    'perfil_estilos' => $data['style_profile'] ?: '{}',
                    'intervalos_mesclados' => $data['merged_ranges'],
                    'status' => 'OK_ESTRUTURAL',
                ];
            } catch (Throwable) {
                $out[] = [
                    'arquivo' => $relative, 'aba' => $name, 'dimensao' => '',
                    'linhas' => 0, 'celulas' => 0, 'celulas_com_estilo' => 0,
                    'perfil_estilos' => '{}', 'intervalos_mesclados' => 0,
                    'status' => 'ERRO_LEITURA_ESTRUTURAL',
                ];
            }
        }
    } catch (Throwable) {
        $out[] = [
            'arquivo' => $relative, 'aba' => '', 'dimensao' => '',
            'linhas' => 0, 'celulas' => 0, 'celulas_com_estilo' => 0,
            'perfil_estilos' => '{}', 'intervalos_mesclados' => 0,
            'status' => 'ERRO_METADADOS',
        ];
    } finally {
        $zip->close();
    }
    return $out;
}

function main(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        echo "Uso: php tools/mapear-cabecalhos-planilhas.php [pasta] [saida.csv]" . PHP_EOL;
        return 0;
    }

    $input = $argv[1] ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'planilhas-excel';
    $output = $argv[2] ?? getcwd() . DIRECTORY_SEPARATOR . 'inventario-estrutural-abas.csv';
    $directory = realpath($input);
    if ($directory === false || !is_dir($directory)) {
        fwrite(STDERR, 'ERRO: pasta de entrada não encontrada.' . PHP_EOL);
        return 1;
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'xlsx') {
            $files[] = $file->getPathname();
        }
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    $handle = fopen($output, 'wb');
    if ($handle === false) {
        fwrite(STDERR, 'ERRO: não foi possível criar o CSV.' . PHP_EOL);
        return 1;
    }

    $counts = [];
    $sheetCount = 0;
    try {
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [
            'arquivo', 'aba', 'dimensao', 'linhas', 'celulas',
            'celulas_com_estilo', 'perfil_estilos', 'intervalos_mesclados', 'status'
        ], ';', '"', '');

        foreach ($files as $file) {
            $relative = ltrim(substr($file, strlen($directory)), DIRECTORY_SEPARATOR);
            foreach (inspectWorkbook($file, $relative) as $row) {
                fputcsv($handle, array_values($row), ';', '"', '');
                $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
                if ($row['aba'] !== '') $sheetCount++;
            }
        }
    } finally {
        fclose($handle);
    }

    echo 'Arquivos XLSX: ' . count($files) . PHP_EOL;
    echo 'Abas registradas: ' . $sheetCount . PHP_EOL;
    echo 'CSV estrutural: ' . $output . PHP_EOL;
    foreach ($counts as $status => $count) {
        echo $status . ': ' . $count . PHP_EOL;
    }
    return 0;
}

exit(main($argv));
