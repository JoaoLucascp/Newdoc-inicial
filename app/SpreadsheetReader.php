<?php

declare(strict_types=1);

namespace NewDoc;

use DOMDocument;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Leitor mínimo e somente leitura de planilhas CSV e XLSX (primeira aba).
 * Não interpreta fórmulas nem macros e limita tamanho e quantidade de linhas lidas.
 */
final class SpreadsheetReader
{
    public const MAX_COLUMNS = 40;
    private const MAX_FILE_BYTES = 30 * 1024 * 1024;
    private const MAX_ENTRY_BYTES = 40 * 1024 * 1024;
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @return array{sheet:string,rows:array<int,list<string>>} linhas não vazias, indexadas pelo número original
     */
    public static function read(string $path, int $maxRows = 80): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('arquivo ilegível');
        }
        if ((int) filesize($path) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('arquivo maior que 30 MB');
        }

        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'csv', 'txt' => self::readCsv($path, $maxRows),
            'xlsx', 'xlsm' => self::readXlsx($path, $maxRows),
            default => throw new RuntimeException('formato não suportado (use .xlsx ou .csv)'),
        };
    }

    private static function readCsv(string $path, int $maxRows): array
    {
        $content = (string) file_get_contents($path);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstLine = (string) strtok($content, "\n");
        $delimiter = ';';
        $best = -1;
        foreach ([';', ',', "\t", '|'] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        $number = 0;
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $number++;
            $cells = array_map(static fn ($value): string => trim((string) $value), array_slice($record, 0, self::MAX_COLUMNS));
            while ($cells !== [] && end($cells) === '') {
                array_pop($cells);
            }
            if ($cells === []) {
                continue;
            }
            $rows[$number] = $cells;
            if (count($rows) >= $maxRows) {
                break;
            }
        }
        fclose($stream);

        return ['sheet' => 'CSV', 'rows' => $rows];
    }

    private static function readXlsx(string $path, int $maxRows): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('XLSX inválido, corrompido ou protegido por senha');
        }
        try {
            $sheetName = 'Planilha1';
            $sheetPath = 'xl/worksheets/sheet1.xml';
            $workbook = self::entry($zip, 'xl/workbook.xml');
            if ($workbook !== null) {
                $xml = @simplexml_load_string($workbook);
                $sheets = $xml === false ? [] : $xml->xpath("//*[local-name()='sheets']/*[local-name()='sheet']");
                if (is_array($sheets) && $sheets !== []) {
                    $sheetName = (string) $sheets[0]['name'];
                    $relationshipId = (string) $sheets[0]->attributes(self::NS_REL)['id'];
                    $relations = self::entry($zip, 'xl/_rels/workbook.xml.rels');
                    $relationsXml = $relations === null ? false : @simplexml_load_string($relations);
                    if ($relationsXml !== false) {
                        foreach ($relationsXml->xpath("//*[local-name()='Relationship']") ?: [] as $relationship) {
                            if ((string) $relationship['Id'] === $relationshipId) {
                                $target = (string) $relationship['Target'];
                                $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
                            }
                        }
                    }
                }
            }
            $sheetXml = self::entry($zip, $sheetPath);
            if ($sheetXml === null) {
                throw new RuntimeException('primeira aba não encontrada');
            }
            $strings = self::sharedStrings($zip);

            return ['sheet' => $sheetName, 'rows' => self::sheetRows($sheetXml, $strings, $maxRows)];
        } finally {
            $zip->close();
        }
    }

    private static function entry(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ((int) $stat['size'] > self::MAX_ENTRY_BYTES) {
            throw new RuntimeException('conteúdo interno grande demais');
        }
        $content = $zip->getFromName($name);

        return $content === false ? null : $content;
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $content = self::entry($zip, 'xl/sharedStrings.xml');
        if ($content === null) {
            return [];
        }
        $xml = @simplexml_load_string($content);
        if ($xml === false) {
            return [];
        }
        $strings = [];
        foreach ($xml->children(self::NS_MAIN)->si as $item) {
            $text = '';
            $children = $item->children(self::NS_MAIN);
            if (isset($children->t)) {
                $text .= (string) $children->t;
            }
            foreach ($children->r as $run) {
                $text .= (string) $run->children(self::NS_MAIN)->t;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    private static function columnIndex(string $reference): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($reference)) ?? '';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    /** @return array<int,list<string>> */
    private static function sheetRows(string $sheetXml, array $strings, int $maxRows): array
    {
        $reader = new XMLReader();
        $reader->XML($sheetXml, null, LIBXML_NONET | LIBXML_COMPACT);
        $rows = [];
        $fallbackNumber = 0;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }
            $fallbackNumber++;
            $number = (int) ($reader->getAttribute('r') ?? $fallbackNumber);
            $document = new DOMDocument();
            $node = $reader->expand($document);
            $row = $node === false ? null : simplexml_import_dom($node);
            $cells = [];
            if ($row !== null) {
                $position = 0;
                foreach ($row->children(self::NS_MAIN)->c as $cell) {
                    $attributes = $cell->attributes();
                    $reference = (string) $attributes['r'];
                    $index = $reference !== '' ? self::columnIndex($reference) : $position;
                    $position = $index + 1;
                    if ($index >= self::MAX_COLUMNS) {
                        continue;
                    }
                    $type = (string) $attributes['t'];
                    $children = $cell->children(self::NS_MAIN);
                    if ($type === 'inlineStr') {
                        $value = (string) ($children->is->children(self::NS_MAIN)->t ?? '');
                    } elseif ($type === 's') {
                        $value = $strings[(int) $children->v] ?? '';
                    } else {
                        $value = (string) $children->v;
                    }
                    $cells[$index] = trim($value);
                }
            }
            if ($cells === []) {
                continue;
            }
            $list = [];
            $limit = max(array_keys($cells));
            for ($i = 0; $i <= $limit; $i++) {
                $list[] = $cells[$i] ?? '';
            }
            while ($list !== [] && end($list) === '') {
                array_pop($list);
            }
            if ($list === []) {
                continue;
            }
            $rows[$number] = $list;
            if (count($rows) >= $maxRows) {
                break;
            }
        }
        $reader->close();

        return $rows;
    }
}
