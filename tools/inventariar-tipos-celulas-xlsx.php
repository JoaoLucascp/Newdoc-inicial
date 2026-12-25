<?php

declare(strict_types=1);

/**
 * Inventário estrutural dos tipos de armazenamento de células XLSX.
 *
 * Consulta somente o atributo "t" de cada elemento <c>. Não lê texto,
 * fórmulas, valores, índices de shared strings ou xl/sharedStrings.xml.
 *
 * Uso:
 *   php tools/inventariar-tipos-celulas-xlsx.php [pasta-entrada] [relatorio.csv]
 */

const STORAGE_MAX_METADATA_BYTES = 8 * 1024 * 1024;
const STORAGE_MAX_WORKSHEET_BYTES = 128 * 1024 * 1024;

function storageReadZipEntry(ZipArchive $zip, string $name, int $limit): string
{
    $stat = $zip->statName($name);
    if ($stat === false || (int) ($stat['size'] ?? 0) > $limit) {
        throw new RuntimeException('Entrada ausente ou acima do limite.');
    }

    $stream = $zip->getStream($name);
    if ($stream === false) {
        throw new RuntimeException('Não foi possível abrir a entrada.');
    }

    try {
        $contents = stream_get_contents($stream, $limit + 1);
    } finally {
        fclose($stream);
    }

    if (!is_string($contents) || strlen($contents) > $limit) {
        throw new RuntimeException('Entrada acima do limite.');
    }

    return $contents;
}

function storageParseMetadata(string $xml): DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;

        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('Metadados XML inválidos.');
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new RuntimeException('Metadados XML inválidos.');
            }
        }

        if ($dom->doctype !== null) {
            throw new RuntimeException('DOCTYPE não permitido.');
        }

        return $dom;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * Resolve um Target interno em relação a xl/workbook.xml, sem permitir
 * caminhos que escapem da raiz do pacote ZIP.
 */
function storageResolveWorksheetTarget(string $target): ?string
{
    $target = str_replace('\\', '/', trim($target));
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
 * Varre a worksheet sem acessar nodeValue, textContent, readString(),
 * readInnerXML() ou readOuterXML(). Para cada <c>, consulta exclusivamente
 * o atributo "t" e atualiza contadores.
 *
 * @return array{total:int,shared_string:int,inline_string:int,other_or_untyped:int}
 */
function storageScanWorksheet(ZipArchive $zip, string $entry): array
{
    $xml = storageReadZipEntry($zip, $entry, STORAGE_MAX_WORKSHEET_BYTES);

    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader();

    $counts = [
        'total' => 0,
        'shared_string' => 0,
        'inline_string' => 0,
        'other_or_untyped' => 0,
    ];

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

            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') {
                continue;
            }

            // Único atributo consultado em células: o tipo de armazenamento.
            $type = $reader->getAttribute('t');
            $counts['total']++;

            if ($type === 's') {
                $counts['shared_string']++;
            } elseif ($type === 'inlineStr') {
                $counts['inline_string']++;
            } else {
                // Inclui células numéricas, booleanas, erros, datas e sem atributo t.
                $counts['other_or_untyped']++;
            }
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new RuntimeException('XML da aba inválido.');
            }
        }

        return $counts;
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * @return array<int, array<string, int|string>>
 */
function storageInspectWorkbook(string $path, string $relativePath): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return [[
            'arquivo' => $relativePath,
            'aba' => '',
            'celulas_total' => 0,
            'shared_strings' => 0,
            'inline_strings' => 0,
            'outros_ou_sem_tipo' => 0,
            'status' => 'ERRO_AO_ABRIR',
        ]];
    }

    $rows = [];
    try {
        try {
            $workbook = storageParseMetadata(
                storageReadZipEntry($zip, 'xl/workbook.xml', STORAGE_MAX_METADATA_BYTES)
            );
            $relationships = storageParseMetadata(
                storageReadZipEntry($zip, 'xl/_rels/workbook.xml.rels', STORAGE_MAX_METADATA_BYTES)
            );
        } catch (Throwable) {
            return [[
                'arquivo' => $relativePath,
                'aba' => '',
                'celulas_total' => 0,
                'shared_strings' => 0,
                'inline_strings' => 0,
                'outros_ou_sem_tipo' => 0,
                'status' => 'METADADOS_INDISPONIVEIS',
            ]];
        }

        $workbookXPath = new DOMXPath($workbook);
        $relationshipsXPath = new DOMXPath($relationships);
        $sheets = $workbookXPath->query('//*[local-name()="sheet"]');
        $relationshipNodes = $relationshipsXPath->query('//*[local-name()="Relationship"]');

        if ($sheets === false || $relationshipNodes === false || $sheets->length === 0) {
            return [[
                'arquivo' => $relativePath,
                'aba' => '',
                'celulas_total' => 0,
                'shared_strings' => 0,
                'inline_strings' => 0,
                'outros_ou_sem_tipo' => 0,
                'status' => 'SEM_ABAS_OU_METADADOS_INVALIDOS',
            ]];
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

        foreach ($sheets as $sheet) {
            $sheetName = $sheet->getAttribute('name');
            $relationshipId = $sheet->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id'
            );
            $target = $targets[$relationshipId] ?? null;
            $worksheetPath = is_string($target) ? storageResolveWorksheetTarget($target) : null;

            if ($worksheetPath === null) {
                $rows[] = [
                    'arquivo' => $relativePath,
                    'aba' => $sheetName,
                    'celulas_total' => 0,
                    'shared_strings' => 0,
                    'inline_strings' => 0,
                    'outros_ou_sem_tipo' => 0,
                    'status' => 'RELACIONAMENTO_INVALIDO',
                ];
                continue;
            }

            try {
                $counts = storageScanWorksheet($zip, $worksheetPath);
                $rows[] = [
                    'arquivo' => $relativePath,
                    'aba' => $sheetName,
                    'celulas_total' => $counts['total'],
                    'shared_strings' => $counts['shared_string'],
                    'inline_strings' => $counts['inline_string'],
                    'outros_ou_sem_tipo' => $counts['other_or_untyped'],
                    'status' => 'OK',
                ];
            } catch (Throwable) {
                $rows[] = [
                    'arquivo' => $relativePath,
                    'aba' => $sheetName,
                    'celulas_total' => 0,
                    'shared_strings' => 0,
                    'inline_strings' => 0,
                    'outros_ou_sem_tipo' => 0,
                    'status' => 'ERRO_XML_ABA',
                ];
            }
        }
    } finally {
        $zip->close();
    }

    return $rows;
}

function storageMain(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        fwrite(STDOUT, "Uso: php tools/inventariar-tipos-celulas-xlsx.php [pasta-entrada] [relatorio.csv]\n");
        return 0;
    }

    $inputArgument = $argv[1] ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'planilhas-excel');
    $outputArgument = $argv[2] ?? (getcwd() . DIRECTORY_SEPARATOR . 'inventario-tipos-celulas-xlsx.csv');

    $inputDirectory = realpath($inputArgument);
    if ($inputDirectory === false || !is_dir($inputDirectory)) {
        fwrite(STDERR, "ERRO: pasta de entrada inválida.\n");
        return 1;
    }

    $outputDirectory = dirname($outputArgument);
    if (!is_dir($outputDirectory) || !is_writable($outputDirectory)) {
        fwrite(STDERR, "ERRO: pasta de saída inexistente ou sem permissão.\n");
        return 1;
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($inputDirectory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile() || $fileInfo->isLink()) {
            continue;
        }
        if (strtolower($fileInfo->getExtension()) === 'xlsx') {
            $files[] = $fileInfo->getPathname();
        }
    }
    usort($files, 'strnatcasecmp');

    $outputReal = realpath($outputArgument);
    if ($outputReal !== false) {
        foreach ($files as $file) {
            if (realpath($file) === $outputReal) {
                fwrite(STDERR, "ERRO: o relatório não pode sobrescrever um arquivo de entrada.\n");
                return 1;
            }
        }
    }

    $temporaryOutput = $outputArgument . '.tmp-' . bin2hex(random_bytes(6));
    $handle = fopen($temporaryOutput, 'xb');
    if ($handle === false) {
        fwrite(STDERR, "ERRO: não foi possível criar o relatório temporário.\n");
        return 1;
    }

    $headers = [
        'arquivo',
        'aba',
        'celulas_total',
        'shared_strings',
        'inline_strings',
        'outros_ou_sem_tipo',
        'status',
    ];

    $totals = [
        'arquivos' => count($files),
        'abas' => 0,
        'shared_strings' => 0,
        'inline_strings' => 0,
        'outros_ou_sem_tipo' => 0,
        'status_ok' => 0,
    ];

    try {
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $headers, ';', '"', '\\');

        foreach ($files as $file) {
            $relative = substr($file, strlen(rtrim($inputDirectory, DIRECTORY_SEPARATOR)) + 1);
            foreach (storageInspectWorkbook($file, $relative) as $row) {
                fputcsv($handle, array_values($row), ';', '"', '\\');
                if ($row['aba'] !== '') {
                    $totals['abas']++;
                }
                if ($row['status'] === 'OK') {
                    $totals['status_ok']++;
                    $totals['shared_strings'] += $row['shared_strings'];
                    $totals['inline_strings'] += $row['inline_strings'];
                    $totals['outros_ou_sem_tipo'] += $row['outros_ou_sem_tipo'];
                }
            }
        }

        if (!fflush($handle)) {
            throw new RuntimeException('Falha ao finalizar o relatório.');
        }
        fclose($handle);
        $handle = null;

        if (!rename($temporaryOutput, $outputArgument)) {
            throw new RuntimeException('Não foi possível publicar o relatório.');
        }
    } catch (Throwable) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (is_file($temporaryOutput)) {
            unlink($temporaryOutput);
        }
        fwrite(STDERR, "ERRO: inventário interrompido; relatório final não foi publicado.\n");
        return 1;
    }

    fwrite(STDOUT, "Inventário de tipos de células concluído.\n");
    fwrite(STDOUT, "Arquivos XLSX: {$totals['arquivos']}\n");
    fwrite(STDOUT, "Abas: {$totals['abas']} (OK: {$totals['status_ok']})\n");
    fwrite(STDOUT, "Células sharedStrings: {$totals['shared_strings']}\n");
    fwrite(STDOUT, "Células inlineStr: {$totals['inline_strings']}\n");
    fwrite(STDOUT, "Outras/sem tipo: {$totals['outros_ou_sem_tipo']}\n");
    fwrite(STDOUT, "Relatório: {$outputArgument}\n");

    return 0;
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(storageMain($argv));
}
