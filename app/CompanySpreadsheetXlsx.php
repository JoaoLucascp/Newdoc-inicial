<?php

declare(strict_types=1);

namespace NewDoc;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

final class CompanySpreadsheetXlsx
{
    private const MAX_ENTRIES = 80;
    private const MAX_UNCOMPRESSED_BYTES = 16777216;
    private const MAX_ROWS_PER_SHEET = 5000;
    private const MAX_SHEETS = 16;

    public function available(): bool
    {
        return class_exists(ZipArchive::class) && class_exists(DOMDocument::class);
    }

    public function create(array $sheets): string
    {
        if (!$this->available()) {
            throw new RuntimeException('A extensão ZipArchive e a extensão XML do PHP são necessárias para XLSX.');
        }
        if ($sheets === [] || count($sheets) > self::MAX_SHEETS) {
            throw new RuntimeException('Selecione ao menos uma aba válida para gerar o XLSX.');
        }

        $names = [];
        foreach ($sheets as $sheet) {
            if (!is_array($sheet) || !is_string($sheet['name'] ?? null)
                || !is_array($sheet['headers'] ?? null) || !is_array($sheet['rows'] ?? null)) {
                throw new RuntimeException('Estrutura interna inválida ao gerar a planilha.');
            }
            $name = $sheet['name'];
            if (strlen($name) > 31 || preg_match('/[\\\\\/\?\*\[\]:]/', $name) === 1 || in_array($name, $names, true)) {
                throw new RuntimeException('Nome de aba inválido ou duplicado.');
            }
            $names[] = $name;
            if (count($sheet['headers']) < 1 || count($sheet['headers']) > 128
                || count($sheet['rows']) > self::MAX_ROWS_PER_SHEET) {
                throw new RuntimeException('A planilha excede os limites de colunas ou linhas.');
            }
        }

        $temporary = tempnam(sys_get_temp_dir(), 'newdoc-xlsx-');
        if ($temporary === false) {
            throw new RuntimeException('Não foi possível preparar o arquivo XLSX.');
        }
        $zip = new ZipArchive();
        $zipOpened = false;
        try {
            if ($zip->open($temporary, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível criar o pacote XLSX.');
            }
            $zipOpened = true;
            $zip->addFromString('[Content_Types].xml', $this->contentTypes(count($sheets)));
            $zip->addFromString('_rels/.rels', $this->rootRelationships());
            $zip->addFromString('xl/workbook.xml', $this->workbook($sheets));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationships(count($sheets)));
            $zip->addFromString('xl/styles.xml', $this->styles());

            foreach ($sheets as $index => $sheet) {
                $zip->addFromString('xl/worksheets/sheet' . ($index + 1) . '.xml', $this->worksheet($sheet));
            }
            $closeSucceeded = $zip->close();
            $zipOpened = false;
            if (!$closeSucceeded) {
                throw new RuntimeException('Não foi possível finalizar o arquivo XLSX.');
            }
            $bytes = file_get_contents($temporary);
            if (!is_string($bytes) || $bytes === '') {
                throw new RuntimeException('O arquivo XLSX gerado está vazio.');
            }

            return $bytes;
        } finally {
            if ($zipOpened) {
                $zip->close();
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function read(string $bytes): array
    {
        if (!$this->available()) {
            throw new RuntimeException('A extensão ZipArchive e a extensão XML do PHP são necessárias para importar XLSX.');
        }
        if ($bytes === '' || strlen($bytes) < 22 || substr($bytes, 0, 2) !== "PK") {
            throw new RuntimeException('O arquivo enviado não é um pacote XLSX válido.');
        }
        $temporary = tempnam(sys_get_temp_dir(), 'newdoc-upload-');
        if ($temporary === false) {
            throw new RuntimeException('Não foi possível preparar a leitura do arquivo enviado.');
        }
        try {
            if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new RuntimeException('Não foi possível gravar temporariamente o arquivo enviado.');
            }
            $zip = new ZipArchive();
            if ($zip->open($temporary, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('O arquivo não é um ZIP/XLSX íntegro.');
            }
            try {
                if ($zip->numFiles < 4 || $zip->numFiles > self::MAX_ENTRIES) {
                    throw new RuntimeException('O pacote XLSX contém uma quantidade inesperada de arquivos.');
                }
                $totalUncompressed = 0;
                $seenEntries = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!is_array($stat) || !isset($stat['name'], $stat['size'])) {
                        throw new RuntimeException('O pacote XLSX contém uma entrada ZIP inválida.');
                    }
                    $name = (string) $stat['name'];
                    if (str_starts_with($name, '/') || str_contains($name, '../') || str_contains($name, '\\')
                        || preg_match('/[\x00-\x1F]/', $name) === 1) {
                        throw new RuntimeException('O pacote XLSX contém um caminho ZIP inseguro.');
                    }
                    $totalUncompressed += (int) $stat['size'];
                    if ($totalUncompressed > self::MAX_UNCOMPRESSED_BYTES) {
                        throw new RuntimeException('O conteúdo descompactado excede o limite de segurança.');
                    }
                }

                foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels'] as $requiredPart) {
                    if ($zip->locateName($requiredPart) === false) {
                        throw new RuntimeException('O arquivo não possui a estrutura obrigatória de um XLSX: ' . $requiredPart . '.');
                    }
                }
                $workbookXml = $this->readXmlEntry($zip, 'xl/workbook.xml', 1048576);
                $relationshipsXml = $this->readXmlEntry($zip, 'xl/_rels/workbook.xml.rels', 1048576);
                $workbook = $this->loadXml($workbookXml, 'workbook.xml');
                $relationships = $this->loadXml($relationshipsXml, 'workbook relationships');
                $relMap = [];
                foreach ((new DOMXPath($relationships))->query('//*[local-name()="Relationship"]') ?: [] as $rel) {
                    if (!$rel instanceof DOMElement) {
                        continue;
                    }
                    if (strtolower($rel->getAttribute('TargetMode')) === 'external') {
                        throw new RuntimeException('Relacionamentos externos não são aceitos no XLSX.');
                    }
                    $id = $rel->getAttribute('Id');
                    $target = $rel->getAttribute('Target');
                    $type = $rel->getAttribute('Type');
                    if ($id === '' || $target === '' || !str_ends_with($type, '/worksheet')) {
                        continue;
                    }
                    $target = ltrim($target, '/');
                    if (!str_starts_with($target, 'xl/')) {
                        $target = 'xl/' . $target;
                    }
                    $normalized = [];
                    foreach (explode('/', $target) as $segment) {
                        if ($segment === '' || $segment === '.') {
                            continue;
                        }
                        if ($segment === '..') {
                            array_pop($normalized);
                            continue;
                        }
                        $normalized[] = $segment;
                    }
                    $path = implode('/', $normalized);
                    if (!str_starts_with($path, 'xl/worksheets/') || !preg_match('/^xl\/worksheets\/[A-Za-z0-9_.-]+\.xml$/D', $path)) {
                        throw new RuntimeException('O XLSX contém um relacionamento de aba inválido.');
                    }
                    $relMap[$id] = $path;
                }

                $sharedStrings = [];
                if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                    $sharedXml = $this->loadXml($this->readXmlEntry($zip, 'xl/sharedStrings.xml', 4194304), 'shared strings');
                    foreach ((new DOMXPath($sharedXml))->query('//*[local-name()="si"]') ?: [] as $item) {
                        $sharedStrings[] = $this->textNodes($item);
                    }
                }

                $sheets = [];
                $xpath = new DOMXPath($workbook);
                foreach ($xpath->query('//*[local-name()="sheet"]') ?: [] as $sheetNode) {
                    if (count($sheets) >= self::MAX_SHEETS) {
                        throw new RuntimeException('O XLSX excede o limite de 16 abas.');
                    }
                    if (!$sheetNode instanceof DOMElement) {
                        continue;
                    }
                    $name = $sheetNode->getAttribute('name');
                    $relationshipId = $sheetNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                    if ($name === '' || !isset($relMap[$relationshipId])) {
                        throw new RuntimeException('O XLSX possui uma aba sem relacionamento válido.');
                    }
                    if (isset($sheets[$name])) {
                        throw new RuntimeException('O XLSX possui nomes de abas duplicados.');
                    }
                    $sheetXml = $this->loadXml($this->readXmlEntry($zip, $relMap[$relationshipId], 8388608), 'aba ' . $name);
                    $sheets[$name] = $this->readWorksheet($sheetXml, $sharedStrings, $name);
                }

                if ($sheets === []) {
                    throw new RuntimeException('O XLSX não contém abas legíveis.');
                }

                return $sheets;
            } finally {
                $zip->close();
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function contentTypes(int $count): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $count; $i++) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return $xml . '</Types>';
    }

    private function rootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(array $sheets): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach ($sheets as $index => $sheet) {
            $xml .= '<sheet name="' . $this->xml((string) $sheet['name']) . '" sheetId="' . ($index + 1) . '" r:id="rId' . ($index + 1) . '"/>';
        }

        return $xml . '</sheets></workbook>';
    }

    private function workbookRelationships(int $count): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $count; $i++) {
            $xml .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }

        return $xml . '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>'
            . '<fonts count="2"><font><sz val="10"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="10"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF17365D"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD9E2F3"/></left><right style="thin"><color rgb="FFD9E2F3"/></right><top style="thin"><color rgb="FFD9E2F3"/></top><bottom style="thin"><color rgb="FFD9E2F3"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function worksheet(array $sheet): string
    {
        $headers = array_values($sheet['headers']);
        $rows = $sheet['rows'];
        $lastColumn = $this->columnName(count($headers));
        $lastRow = count($rows) + 1;
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane xSplit="0" ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>';
        foreach ($headers as $index => $header) {
            $width = max(12, min(42, mb_strlen((string) $header) + 5));
            $xml .= '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData><row r="1">';
        foreach ($headers as $index => $header) {
            $xml .= $this->cell($this->columnName($index + 1) . '1', (string) $header, 1);
        }
        $xml .= '</row>';
        foreach ($rows as $rowIndex => $row) {
            $excelRow = $rowIndex + 2;
            $xml .= '<row r="' . $excelRow . '">';
            foreach ($headers as $columnIndex => $header) {
                $value = $row[$header] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                $style = 0;
                $type = $sheet['types'][$header] ?? 'text';
                if ($type === 'date') {
                    $serial = $this->excelDate((string) $value);
                    if ($serial !== null) {
                        $value = $serial;
                        $style = 2;
                        $xml .= $this->numericCell($this->columnName($columnIndex + 1) . $excelRow, (string) $value, $style);
                        continue;
                    }
                } elseif (in_array($type, ['integer', 'number', 'boolean', 'port'], true) && is_numeric((string) $value)) {
                    $style = $type === 'integer' || $type === 'boolean' ? 4 : 3;
                    $xml .= $this->numericCell($this->columnName($columnIndex + 1) . $excelRow, (string) $value, $style);
                    continue;
                }
                $xml .= $this->cell($this->columnName($columnIndex + 1) . $excelRow, (string) $value, $style);
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData><autoFilter ref="A1:' . $lastColumn . max(1, $lastRow) . '"/>';
        $validations = [];
        foreach (($sheet['validations'] ?? []) as $field => $options) {
            $columnIndex = array_search($field, $headers, true);
            if ($columnIndex === false || $options === []) {
                continue;
            }
            $column = $this->columnName($columnIndex + 1);
            $escapedOptions = array_map(static fn ($item): string => str_replace('"', '""', (string) $item), $options);
            $list = implode(',', $escapedOptions);
            if (strlen($list) <= 240) {
                $validations[] = '<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="' . $column . '2:' . $column . '1048576"><formula1>"' . $this->xml($list) . '"</formula1></dataValidation>';
            }
        }
        if ($validations !== []) {
            $xml .= '<dataValidations count="' . count($validations) . '">' . implode('', $validations) . '</dataValidations>';
        }
        $xml .= '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/></worksheet>';

        return $xml;
    }

    private function cell(string $reference, string $value, int $style = 0): string
    {
        return '<c r="' . $reference . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">'
            . $this->xml($value) . '</t></is></c>';
    }

    private function numericCell(string $reference, string $value, int $style): string
    {
        return '<c r="' . $reference . '" s="' . $style . '"><v>' . $this->xml($value) . '</v></c>';
    }

    private function readXmlEntry(ZipArchive $zip, string $path, int $maxBytes): string
    {
        $content = $zip->getFromName($path);
        if (!is_string($content) || $content === '' || strlen($content) > $maxBytes) {
            throw new RuntimeException('O XLSX não contém um XML legível em ' . basename($path) . '.');
        }

        return $content;
    }

    private function loadXml(string $source, string $label): DOMDocument
    {
        if (stripos($source, '<!DOCTYPE') !== false || stripos($source, '<!ENTITY') !== false) {
            throw new RuntimeException('O XML de ' . $label . ' contém declarações não permitidas.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            if (!$document->loadXML($source, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw new RuntimeException('O XML de ' . $label . ' está malformado.');
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function readWorksheet(DOMDocument $document, array $sharedStrings, string $sheetName): array
    {
        $xpath = new DOMXPath($document);
        $grid = [];
        $rowCount = 0;
        foreach ($xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $rowNode) {
            if (!$rowNode instanceof DOMElement) {
                continue;
            }
            $rowNumber = (int) $rowNode->getAttribute('r');
            if ($rowNumber < 1 || $rowNumber > self::MAX_ROWS_PER_SHEET + 1) {
                throw new RuntimeException('A aba excede o limite de 5.000 linhas.');
            }
            if (++$rowCount > self::MAX_ROWS_PER_SHEET + 1) {
                throw new RuntimeException('A aba excede o limite de 5.000 linhas.');
            }
            if (isset($grid[$rowNumber])) {
                throw new RuntimeException('A aba contém números de linha duplicados.');
            }
            $cells = [];
            foreach ($xpath->query('./*[local-name()="c"]', $rowNode) ?: [] as $cellNode) {
                if (!$cellNode instanceof DOMElement) {
                    continue;
                }
                $formulaNodes = $xpath->query('./*[local-name()="f"]', $cellNode);
                if ($formulaNodes !== false && $formulaNodes->length > 0) {
                    throw new RuntimeException('Aba "' . $sheetName . '", linha ' . $rowNumber . ': fórmulas não são aceitas na planilha de importação.');
                }
                $reference = $cellNode->getAttribute('r');
                if (preg_match('/^([A-Z]+)[1-9][0-9]*$/D', $reference, $matches) !== 1) {
                    throw new RuntimeException('Referência de célula inválida no XLSX.');
                }
                $columnIndex = $this->columnIndex($matches[1]);
                if (preg_match('/[1-9][0-9]*$/D', $reference, $rowMatch) !== 1 || (int) $rowMatch[0] !== $rowNumber) {
                    throw new RuntimeException('A referência da célula não corresponde ao número da linha.');
                }
                if (isset($cells[$columnIndex])) {
                    throw new RuntimeException('A aba contém uma célula duplicada.');
                }
                if ($columnIndex > 128) {
                    throw new RuntimeException('A aba excede o limite de 128 colunas.');
                }
                $type = $cellNode->getAttribute('t');
                if ($type === 'inlineStr') {
                    $value = $this->textNodes($xpath->query('./*[local-name()="is"]', $cellNode)->item(0));
                } else {
                    $valueNode = $xpath->query('./*[local-name()="v"]', $cellNode)->item(0);
                    $value = $valueNode?->textContent ?? '';
                    if ($type === 's') {
                        $sharedIndex = filter_var($value, FILTER_VALIDATE_INT);
                        if ($sharedIndex === false || !array_key_exists($sharedIndex, $sharedStrings)) {
                            throw new RuntimeException('O XLSX referencia uma string compartilhada inexistente.');
                        }
                        $value = $sharedStrings[$sharedIndex];
                    } elseif ($type === 'b') {
                        $value = $value === '1' ? '1' : '0';
                    }
                }
                $cells[$columnIndex] = (string) $value;
            }
            if ($cells !== []) {
                $grid[$rowNumber] = $cells;
            }
        }
        if (!isset($grid[1])) {
            throw new RuntimeException('A aba não possui cabeçalho na primeira linha.');
        }
        ksort($grid, SORT_NUMERIC);

        return $grid;
    }

    private function textNodes(?\DOMNode $node): string
    {
        if ($node === null) {
            return '';
        }
        $xpath = new DOMXPath($node instanceof DOMDocument ? $node : $node->ownerDocument);
        $parts = [];
        foreach ($xpath->query('.//*[local-name()="t"]', $node) ?: [] as $text) {
            $parts[] = $text->textContent;
        }

        return $parts === [] ? $node->textContent : implode('', $parts);
    }

    private function excelDate(string $value): ?int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
        if ($date === false || $date->format('Y-m-d') !== substr($value, 0, 10)) {
            return null;
        }

        return (int) $date->diff(new \DateTimeImmutable('1899-12-30'))->format('%r%a') * -1;
    }

    private function columnName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + ord($letter) - 64;
        }

        return $index;
    }

    private function xml(string $value): string
    {
        $value = preg_replace('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/', '', $value) ?? '';

        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
