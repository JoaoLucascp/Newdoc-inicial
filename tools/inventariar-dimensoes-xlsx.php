<?php
declare(strict_types=1);

/**
 * Inventário estrutural de arquivos Excel XLSX.
 *
 * Lê somente metadados XML: nomes de abas, dimensões e elementos <row>/<c>.
 * Não lê valores de células e não acessa banco de dados.
 *
 * Uso:
 *   php tools/inventariar-dimensoes-xlsx.php [pasta-entrada] [arquivo-saida.csv]
 */

const MAX_WORKBOOK_XML_BYTES = 8 * 1024 * 1024;
const MAX_RELATIONSHIPS_XML_BYTES = 8 * 1024 * 1024;
const MAX_WORKSHEET_XML_BYTES = 128 * 1024 * 1024;

function readZipEntryLimited(ZipArchive $zip, string $entryName, int $maxBytes): string
{
    $stat = $zip->statName($entryName);
    if ($stat === false) {
        throw new RuntimeException('Entrada XML ausente no arquivo.');
    }

    $size = (int) ($stat['size'] ?? 0);
    if ($size > $maxBytes) {
        throw new RuntimeException('XML acima do limite de tamanho configurado.');
    }

    $stream = $zip->getStream($entryName);
    if ($stream === false) {
        throw new RuntimeException('Não foi possível abrir a entrada XML.');
    }

    try {
        $contents = stream_get_contents($stream, $maxBytes + 1);
    } finally {
        fclose($stream);
    }

    if ($contents === false) {
        throw new RuntimeException('Falha ao ler a entrada XML.');
    }
    if (strlen($contents) > $maxBytes) {
        throw new RuntimeException('XML acima do limite de tamanho configurado.');
    }

    return $contents;
}

function loadDomSafely(string $xml): DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;

        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        $errors = libxml_get_errors();

        if (!$loaded || hasLibxmlErrors($errors)) {
            throw new RuntimeException('XML de metadados inválido.');
        }

        return $document;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function hasLibxmlErrors(array $errors): bool
{
    foreach ($errors as $error) {
        if ($error->level >= LIBXML_ERR_ERROR) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve o Target de uma Relationship em relação a xl/workbook.xml.
 * Impede caminhos que tentem sair da raiz do pacote ZIP.
 */
function normalizeWorksheetTarget(string $target): ?string
{
    $target = str_replace('\\', '/', trim($target));

    if ($target === '' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $target) === 1) {
        return null;
    }

    $absolute = str_starts_with($target, '/');
    $segments = $absolute ? [] : ['xl'];

    foreach (explode('/', ltrim($target, '/')) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }

        if ($segment === '..') {
            if ($segments === []) {
                return null;
            }
            array_pop($segments);
            continue;
        }

        $segments[] = $segment;
    }

    if ($segments === []) {
        return null;
    }

    return implode('/', $segments);
}

function columnLettersToNumber(string $letters): int
{
    $number = 0;
    $letters = strtoupper($letters);

    for ($index = 0, $length = strlen($letters); $index < $length; $index++) {
        $ord = ord($letters[$index]);
        if ($ord < 65 || $ord > 90) {
            return 0;
        }
        $number = ($number * 26) + ($ord - 64);
    }

    return $number;
}

/**
 * Varre a estrutura da planilha sem consultar nodeValue/textContent.
 */
function scanWorksheet(ZipArchive $zip, string $entryName): array
{
    $xml = readZipEntryLimited($zip, $entryName, MAX_WORKSHEET_XML_BYTES);

    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    $reader = new XMLReader();
    try {
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('Não foi possível iniciar a leitura do XML da aba.');
        }

        $declaredDimension = '';
        $rowElements = 0;
        $cellElements = 0;
        $maxRow = 0;
        $maxColumn = 0;

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($reader->localName === 'dimension') {
                $declaredDimension = $reader->getAttribute('ref') ?? '';
                continue;
            }

            if ($reader->localName === 'row') {
                $rowElements++;
                $rowReference = $reader->getAttribute('r');
                if ($rowReference !== null && ctype_digit($rowReference)) {
                    $maxRow = max($maxRow, (int) $rowReference);
                }
                continue;
            }

            if ($reader->localName === 'c') {
                $cellElements++;
                $cellReference = $reader->getAttribute('r');

                if ($cellReference !== null &&
                    preg_match('/^([A-Z]+)([1-9][0-9]*)$/i', $cellReference, $matches) === 1) {
                    $maxColumn = max($maxColumn, columnLettersToNumber($matches[1]));
                    $maxRow = max($maxRow, (int) $matches[2]);
                }
            }
        }

        $errors = libxml_get_errors();
        if (hasLibxmlErrors($errors)) {
            throw new RuntimeException('XML da planilha inválido.');
        }

        return [
            'dimension' => $declaredDimension,
            'rows' => $rowElements,
            'cells' => $cellElements,
            'max_row' => $maxRow,
            'max_column' => $maxColumn,
        ];
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function relativePath(string $path, string $baseDirectory): string
{
    $prefix = rtrim($baseDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (str_starts_with($path, $prefix)) {
        return substr($path, strlen($prefix));
    }

    return $path;
}

function makeResultRow(
    string $file,
    string $sheet = '',
    string $worksheetXml = '',
    string $dimension = '',
    int $rows = 0,
    int $cells = 0,
    int $maxRow = 0,
    int $maxColumn = 0,
    string $status = '',
    string $error = ''
): array {
    return [
        $file,
        $sheet,
        $worksheetXml,
        $dimension,
        $rows,
        $cells,
        $maxRow,
        $maxColumn,
        $status,
        $error,
    ];
}

function inspectXlsx(string $absolutePath, string $relativeFile): array
{
    $zip = new ZipArchive();
    $openResult = $zip->open($absolutePath);

    if ($openResult !== true) {
        return [makeResultRow($relativeFile, status: 'ERRO_AO_ABRIR', error: 'Não foi possível abrir o pacote XLSX.')];
    }

    $rows = [];

    try {
        try {
            $workbookXml = readZipEntryLimited($zip, 'xl/workbook.xml', MAX_WORKBOOK_XML_BYTES);
        } catch (Throwable $exception) {
            return [makeResultRow($relativeFile, status: 'WORKBOOK_INDISPONIVEL', error: $exception->getMessage())];
        }

        try {
            $relationshipsXml = readZipEntryLimited($zip, 'xl/_rels/workbook.xml.rels', MAX_RELATIONSHIPS_XML_BYTES);
        } catch (Throwable $exception) {
            return [makeResultRow($relativeFile, status: 'RELACIONAMENTOS_INDISPONIVEIS', error: $exception->getMessage())];
        }

        try {
            $workbook = loadDomSafely($workbookXml);
            $relationships = loadDomSafely($relationshipsXml);
        } catch (Throwable $exception) {
            return [makeResultRow($relativeFile, status: 'ERRO_XML_METADADOS', error: $exception->getMessage())];
        }

        $workbookXPath = new DOMXPath($workbook);
        $relationshipsXPath = new DOMXPath($relationships);

        $sheetNodes = $workbookXPath->query('//*[local-name()="sheet"]');
        $relationshipNodes = $relationshipsXPath->query('//*[local-name()="Relationship"]');

        if ($sheetNodes === false || $relationshipNodes === false) {
            return [makeResultRow($relativeFile, status: 'ERRO_XML_METADADOS', error: 'Falha ao consultar metadados XML.')];
        }

        if ($sheetNodes->length === 0) {
            return [makeResultRow($relativeFile, status: 'SEM_ABAS', error: 'Nenhuma aba declarada no workbook.')];
        }

        $relationshipMap = [];
        foreach ($relationshipNodes as $relationship) {
            $id = $relationship->getAttribute('Id');
            $target = $relationship->getAttribute('Target');
            $targetMode = strtolower($relationship->getAttribute('TargetMode'));

            if ($id !== '' && $target !== '' && $targetMode !== 'external') {
                $relationshipMap[$id] = $target;
            }
        }

        foreach ($sheetNodes as $sheetNode) {
            $sheetName = $sheetNode->getAttribute('name');
            $relationshipId = $sheetNode->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id'
            );

            $target = $relationshipMap[$relationshipId] ?? null;
            if ($target === null) {
                $rows[] = makeResultRow(
                    $relativeFile,
                    $sheetName,
                    status: 'RELACIONAMENTO_NAO_ENCONTRADO',
                    error: 'A aba não possui Relationship interno correspondente.'
                );
                continue;
            }

            $worksheetEntry = normalizeWorksheetTarget($target);
            if ($worksheetEntry === null) {
                $rows[] = makeResultRow(
                    $relativeFile,
                    $sheetName,
                    status: 'CAMINHO_XML_INVALIDO',
                    error: 'O destino XML da aba é inválido ou externo ao pacote.'
                );
                continue;
            }

            try {
                $metadata = scanWorksheet($zip, $worksheetEntry);
                $rows[] = makeResultRow(
                    $relativeFile,
                    $sheetName,
                    $worksheetEntry,
                    $metadata['dimension'],
                    $metadata['rows'],
                    $metadata['cells'],
                    $metadata['max_row'],
                    $metadata['max_column'],
                    'OK'
                );
            } catch (Throwable $exception) {
                $status = str_contains($exception->getMessage(), 'limite de tamanho')
                    ? 'XML_PLANILHA_ACIMA_LIMITE'
                    : 'ERRO_XML_PLANILHA';

                $rows[] = makeResultRow(
                    $relativeFile,
                    $sheetName,
                    $worksheetEntry,
                    status: $status,
                    error: $exception->getMessage()
                );
            }
        }
    } finally {
        $zip->close();
    }

    return $rows;
}

function main(array $arguments): int
{
    if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
        echo "Uso: php tools/inventariar-dimensoes-xlsx.php [pasta-entrada] [arquivo-saida.csv]" . PHP_EOL;
        return 0;
    }

    $defaultInput = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'planilhas-excel';
    $inputArgument = $arguments[1] ?? $defaultInput;
    $outputArgument = $arguments[2] ?? (getcwd() . DIRECTORY_SEPARATOR . 'inventario-dimensoes.csv');

    $inputDirectory = realpath($inputArgument);
    if ($inputDirectory === false || !is_dir($inputDirectory)) {
        fwrite(STDERR, "ERRO: pasta de entrada não encontrada: {$inputArgument}" . PHP_EOL);
        return 1;
    }

    $outputDirectory = dirname($outputArgument);
    if (!is_dir($outputDirectory) || !is_writable($outputDirectory)) {
        fwrite(STDERR, "ERRO: pasta de saída inexistente ou sem permissão de escrita." . PHP_EOL);
        return 1;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($inputDirectory, FilesystemIterator::SKIP_DOTS)
    );

    $files = [];
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }

        $extension = strtolower($fileInfo->getExtension());
        if ($extension === 'xlsx' || $extension === 'xls') {
            $files[] = [
                'path' => $fileInfo->getPathname(),
                'extension' => $extension,
            ];
        }
    }

    usort($files, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));

    $csvHandle = fopen($outputArgument, 'wb');
    if ($csvHandle === false) {
        fwrite(STDERR, "ERRO: não foi possível criar o CSV de saída." . PHP_EOL);
        return 1;
    }

    $headers = [
        'arquivo',
        'aba',
        'xml_aba',
        'dimensao_declarada',
        'elementos_linha',
        'elementos_celula',
        'ultima_linha_detectada',
        'ultima_coluna_detectada',
        'status',
        'erro',
    ];

    try {
        fwrite($csvHandle, "\xEF\xBB\xBF");
        fputcsv($csvHandle, $headers, ';', '"', '\\');

        $totalSheets = 0;
        $successfulSheets = 0;
        $statusCounts = [];

        foreach ($files as $file) {
            $relativeFile = relativePath($file['path'], $inputDirectory);

            if ($file['extension'] === 'xls') {
                $resultRows = [
                    makeResultRow(
                        $relativeFile,
                        status: 'FORMATO_XLS_LEGADO',
                        error: 'Formato XLS legado não é inspecionado por este scanner XLSX.'
                    ),
                ];
            } else {
                $resultRows = inspectXlsx($file['path'], $relativeFile);
            }

            foreach ($resultRows as $resultRow) {
                fputcsv($csvHandle, $resultRow, ';', '"', '\\');

                $status = $resultRow[8];
                $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;

                if ($resultRow[1] !== '') {
                    $totalSheets++;
                }
                if ($status === 'OK') {
                    $successfulSheets++;
                }
            }
        }

        echo "Inventário concluído." . PHP_EOL;
        echo "Arquivos encontrados: " . count($files) . PHP_EOL;
        echo "Abas registradas: {$totalSheets}" . PHP_EOL;
        echo "Abas lidas com sucesso: {$successfulSheets}" . PHP_EOL;
        echo "CSV: " . $outputArgument . PHP_EOL;
        echo PHP_EOL . "Status:" . PHP_EOL;

        ksort($statusCounts);
        foreach ($statusCounts as $status => $count) {
            echo "  {$status}: {$count}" . PHP_EOL;
        }
    } finally {
        fclose($csvHandle);
    }

    return 0;
}

exit(main($argv));
