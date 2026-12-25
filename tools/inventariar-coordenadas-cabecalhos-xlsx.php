<?php

declare(strict_types=1);

/**
 * Inventário estrutural de coordenadas candidatas a cabeçalho.
 *
 * Lê somente atributos de metadados do workbook/relationships e os atributos
 * "r" de elementos <row> e <c> nas primeiras linhas de cada worksheet.
 * Nunca consulta tipo, fórmula, valor, texto ou conteúdo de células.
 */

const HEADER_CANDIDATE_MAX_METADATA_BYTES = 8 * 1024 * 1024;
const HEADER_CANDIDATE_MAX_WORKSHEET_BYTES = 128 * 1024 * 1024;
const HEADER_CANDIDATE_MAX_ROWS = 40;
const HEADER_CANDIDATE_MAX_COORDINATES_PER_ROW = 256;

function headerCandidateReadEntry(ZipArchive $zip, string $entry, int $limit): string
{
    $stat = $zip->statName($entry);
    if ($stat === false || (int) ($stat['size'] ?? 0) > $limit) {
        throw new RuntimeException('Entrada ausente ou acima do limite.');
    }

    $stream = $zip->getStream($entry);
    if ($stream === false) {
        throw new RuntimeException('Não foi possível abrir a entrada.');
    }

    try {
        $content = stream_get_contents($stream, $limit + 1);
    } finally {
        fclose($stream);
    }

    if (!is_string($content) || strlen($content) > $limit) {
        throw new RuntimeException('Entrada acima do limite.');
    }

    return $content;
}

function headerCandidateParseMetadata(string $xml): DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;

        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || $dom->doctype !== null) {
            throw new RuntimeException('Metadados XML inválidos ou não permitidos.');
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new RuntimeException('Metadados XML inválidos.');
            }
        }

        return $dom;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function headerCandidateResolvePath(string $target): ?string
{
    $target = str_replace('\\\\', '/', trim($target));
    if ($target === '' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $target) === 1) {
        return null;
    }

    $parts = str_starts_with($target, '/') ? [] : ['xl'];
    foreach (explode('/', ltrim($target, '/')) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($parts === []) {
                return null;
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }

    return $parts === [] ? null : implode('/', $parts);
}

/**
 * @return array<int, array{row:int,cells:int,coordinates:array<int,string>,truncated:bool}>
 */
function headerCandidateScanWorksheet(ZipArchive $zip, string $entry): array
{
    $xml = headerCandidateReadEntry($zip, $entry, HEADER_CANDIDATE_MAX_WORKSHEET_BYTES);
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader();
    $rows = [];
    $currentRow = null;

    try {
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('XML da aba inválido.');
        }

        $reader->setParserProperty(XMLReader::LOADDTD, false);
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        $reader->setParserProperty(XMLReader::VALIDATE, false);

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new RuntimeException('DOCTYPE não permitido.');
            }

            if ($reader->nodeType !== XMLReader::ELEMENT) {
                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                    $currentRow = null;
                }
                continue;
            }

            if ($reader->localName === 'row') {
                $rawRow = $reader->getAttribute('r');
                $currentRow = is_string($rawRow) && ctype_digit($rawRow) ? (int) $rawRow : null;
                if ($currentRow !== null && $currentRow >= 1 && $currentRow <= HEADER_CANDIDATE_MAX_ROWS) {
                    $rows[$currentRow] ??= [
                        'row' => $currentRow,
                        'cells' => 0,
                        'coordinates' => [],
                        'truncated' => false,
                    ];
                }
                if ($reader->isEmptyElement) {
                    $currentRow = null;
                }
                continue;
            }

            if ($reader->localName !== 'c' || $currentRow === null
                || $currentRow < 1 || $currentRow > HEADER_CANDIDATE_MAX_ROWS) {
                continue;
            }

            $rows[$currentRow]['cells']++;
            if (count($rows[$currentRow]['coordinates']) < HEADER_CANDIDATE_MAX_COORDINATES_PER_ROW) {
                $coordinate = $reader->getAttribute('r');
                if (is_string($coordinate) && preg_match('/^[A-Z]{1,3}[1-9][0-9]{0,6}$/', $coordinate) === 1) {
                    $rows[$currentRow]['coordinates'][] = $coordinate;
                }
            } else {
                $rows[$currentRow]['truncated'] = true;
            }
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new RuntimeException('XML da aba inválido.');
            }
        }

        ksort($rows, SORT_NUMERIC);
        return array_values($rows);
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * @return array{file:string,sheet:string,status:string,rows:array<int,array<string,mixed>>}
 */
function headerCandidateInspectSheet(string $xlsxPath, string $relativePath, string $sheetName, string $worksheetPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($xlsxPath) !== true) {
        return ['file' => $relativePath, 'sheet' => $sheetName, 'status' => 'WORKBOOK_UNAVAILABLE', 'rows' => []];
    }

    try {
        try {
            $rows = headerCandidateScanWorksheet($zip, $worksheetPath);
            return ['file' => $relativePath, 'sheet' => $sheetName, 'status' => 'OK', 'rows' => $rows];
        } catch (Throwable) {
            return ['file' => $relativePath, 'sheet' => $sheetName, 'status' => 'WORKSHEET_BLOCKED', 'rows' => []];
        }
    } finally {
        $zip->close();
    }
}

/**
 * @return array<int, array{file:string,sheet:string,status:string,rows:array<int,array<string,mixed>>}>
 */
function headerCandidateInspectWorkbook(string $xlsxPath, string $relativePath): array
{
    $zip = new ZipArchive();
    if ($zip->open($xlsxPath) !== true) {
        return [['file' => $relativePath, 'sheet' => '', 'status' => 'WORKBOOK_UNAVAILABLE', 'rows' => []]];
    }

    try {
        try {
            $workbook = headerCandidateParseMetadata(
                headerCandidateReadEntry($zip, 'xl/workbook.xml', HEADER_CANDIDATE_MAX_METADATA_BYTES)
            );
            $relationships = headerCandidateParseMetadata(
                headerCandidateReadEntry($zip, 'xl/_rels/workbook.xml.rels', HEADER_CANDIDATE_MAX_METADATA_BYTES)
            );
        } catch (Throwable) {
            return [['file' => $relativePath, 'sheet' => '', 'status' => 'METADATA_BLOCKED', 'rows' => []]];
        }

        $workbookXPath = new DOMXPath($workbook);
        $relationshipsXPath = new DOMXPath($relationships);
        $sheets = $workbookXPath->query('//*[local-name()="sheet"]');
        $relationshipNodes = $relationshipsXPath->query('//*[local-name()="Relationship"]');
        if ($sheets === false || $relationshipNodes === false || $sheets->length === 0) {
            return [['file' => $relativePath, 'sheet' => '', 'status' => 'NO_SHEETS', 'rows' => []]];
        }

        $targets = [];
        foreach ($relationshipNodes as $relationship) {
            if (strtolower($relationship->getAttribute('TargetMode')) === 'external') {
                continue;
            }
            $id = $relationship->getAttribute('Id');
            $target = $relationship->getAttribute('Target');
            if ($id !== '' && $target !== '') {
                $targets[$id] = $target;
            }
        }

        $result = [];
        foreach ($sheets as $sheet) {
            $name = $sheet->getAttribute('name');
            $relationshipId = $sheet->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id'
            );
            $target = $targets[$relationshipId] ?? '';
            $worksheetPath = headerCandidateResolvePath($target);
            if ($worksheetPath === null) {
                $result[] = ['file' => $relativePath, 'sheet' => $name, 'status' => 'RELATIONSHIP_BLOCKED', 'rows' => []];
                continue;
            }
            $result[] = headerCandidateInspectSheet($xlsxPath, $relativePath, $name, $worksheetPath);
        }

        return $result;
    } finally {
        $zip->close();
    }
}

function headerCandidateMain(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        fwrite(STDOUT, "Uso: php tools/inventariar-coordenadas-cabecalhos-xlsx.php [pasta-entrada] [relatorio.json]\n");
        return 0;
    }

    $input = $argv[1] ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'planilhas-excel');
    $output = $argv[2] ?? (getcwd() . DIRECTORY_SEPARATOR . 'inventario-coordenadas-cabecalhos.json');
    $inputReal = realpath($input);
    if ($inputReal === false || !is_dir($inputReal) || !is_writable(dirname($output))) {
        fwrite(STDERR, "ERRO: pasta de entrada ou destino inválido.\n");
        return 1;
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($inputReal, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $item) {
        if ($item->isFile() && !$item->isLink() && strtolower($item->getExtension()) === 'xlsx') {
            $files[] = $item->getPathname();
        }
    }
    usort($files, 'strnatcasecmp');

    $outputReal = realpath($output);
    if ($outputReal !== false) {
        foreach ($files as $file) {
            if (realpath($file) === $outputReal) {
                fwrite(STDERR, "ERRO: o relatório não pode sobrescrever uma planilha de entrada.\\n");
                return 1;
            }
        }
    }

    $results = [];
    foreach ($files as $file) {
        $relative = substr($file, strlen(rtrim($inputReal, DIRECTORY_SEPARATOR)) + 1);
        foreach (headerCandidateInspectWorkbook($file, $relative) as $sheet) {
            $results[] = $sheet;
        }
    }

    $json = json_encode(
        ['mode' => 'structural_metadata_only', 'max_rows' => HEADER_CANDIDATE_MAX_ROWS, 'sheets' => $results],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    $temporary = $output . '.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false || !rename($temporary, $output)) {
        if (is_file($temporary)) {
            unlink($temporary);
        }
        fwrite(STDERR, "ERRO: não foi possível publicar o relatório.\n");
        return 1;
    }

    fwrite(STDOUT, "Inventário estrutural de coordenadas concluído.\n");
    fwrite(STDOUT, 'Arquivos XLSX: ' . count($files) . "\n");
    fwrite(STDOUT, 'Abas: ' . count($results) . "\n");
    fwrite(STDOUT, "O relatório contém somente nomes de arquivo/aba, números de linha, contagens e coordenadas.\n");
    fwrite(STDOUT, "Nenhum valor, fórmula, tipo ou texto de célula foi consultado.\n");
    fwrite(STDOUT, "Relatório: {$output}\n");
    return 0;
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(headerCandidateMain($argv));
}
