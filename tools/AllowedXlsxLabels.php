<?php

declare(strict_types=1);

namespace NewDoc\Import;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;
use XMLReader;
use ZipArchive;

final class AllowedXlsxLabels
{
    private const MAX_METADATA_BYTES = 8 * 1024 * 1024;
    private const MAX_WORKSHEET_BYTES = 128 * 1024 * 1024;

    /**
     * Reads only explicitly allowlisted worksheet coordinates.
     *
     * Only inline strings are eligible for comparison. Shared strings are
     * deliberately not opened because resolving one shared-string index would
     * require traversing the sharedStrings part. Formulas and other cell types
     * fail closed. Raw cell text is never returned or logged.
     *
     * @param array<string, mixed> $layout
     * @return array<string, mixed>
     */
    public static function inspect(string $xlsxPath, array $layout): array
    {
        self::validateLayout($layout);

        if (!is_file($xlsxPath) || !is_readable($xlsxPath)) {
            return self::result($xlsxPath, (string) $layout['id'], self::statuses($layout, 'WORKBOOK_UNAVAILABLE'));
        }

        $zip = new ZipArchive();
        if ($zip->open($xlsxPath) !== true) {
            return self::result($xlsxPath, (string) $layout['id'], self::statuses($layout, 'INVALID_WORKBOOK'));
        }

        try {
            $worksheetPath = self::findWorksheetPath($zip, (string) $layout['sheet']);
            if ($worksheetPath === null) {
                return self::result($xlsxPath, (string) $layout['id'], self::statuses($layout, 'SHEET_NOT_FOUND'));
            }

            try {
                $worksheetXml = self::readEntry($zip, $worksheetPath, self::MAX_WORKSHEET_BYTES);
            } catch (Throwable) {
                return self::result($xlsxPath, (string) $layout['id'], self::statuses($layout, 'WORKSHEET_UNAVAILABLE'));
            }

            $fields = self::readAllowlistedCells($worksheetXml, $layout['cells']);
            return self::result($xlsxPath, (string) $layout['id'], $fields);
        } catch (Throwable) {
            return self::result($xlsxPath, (string) $layout['id'], self::statuses($layout, 'INVALID_WORKBOOK'));
        } finally {
            $zip->close();
        }
    }

    /**
     * @param array<string, mixed> $layout
     */
    private static function validateLayout(array $layout): void
    {
        if (
            !isset($layout['id'], $layout['sheet'], $layout['cells'])
            || !is_string($layout['id'])
            || !preg_match('/^[a-z0-9][a-z0-9_.-]{1,79}$/', $layout['id'])
            || !is_string($layout['sheet'])
            || trim($layout['sheet']) === ''
            || !is_array($layout['cells'])
            || $layout['cells'] === []
            || count($layout['cells']) > 200
        ) {
            throw new RuntimeException('Invalid allowlist layout.');
        }

        foreach ($layout['cells'] as $coordinate => $definition) {
            if (
                !is_string($coordinate)
                || !preg_match('/^[A-Z]{1,3}[1-9][0-9]{0,6}$/', $coordinate)
                || !is_array($definition)
                || !isset($definition['field'], $definition['expected_labels'])
                || !is_string($definition['field'])
                || !preg_match('/^[a-z][a-z0-9_.]{1,79}$/', $definition['field'])
                || self::isForbiddenField($definition['field'])
                || !is_array($definition['expected_labels'])
                || $definition['expected_labels'] === []
                || count($definition['expected_labels']) > 12
            ) {
                throw new RuntimeException('Invalid allowlist cell definition.');
            }

            foreach ($definition['expected_labels'] as $label) {
                if (
                    !is_string($label)
                    || trim($label) === ''
                    || strlen($label) > 120
                    || self::isForbiddenLabel($label)
                ) {
                    throw new RuntimeException('Invalid expected label.');
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $cells
     * @return array<int, array<string, string>>
     */
    private static function statuses(array $cells, string $status): array
    {
        $result = [];
        foreach ($cells as $coordinate => $definition) {
            $result[] = [
                'cell' => (string) $coordinate,
                'field' => (string) ($definition['field'] ?? 'unmapped'),
                'status' => $status,
            ];
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $cells
     * @return array<int, array<string, string>>
     */
    private static function readAllowlistedCells(string $worksheetXml, array $cells): array
    {
        $statuses = [];
        foreach ($cells as $coordinate => $definition) {
            $statuses[$coordinate] = [
                'cell' => $coordinate,
                'field' => $definition['field'],
                'status' => 'MISSING',
            ];
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();
        if (!$reader->XML($worksheetXml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            throw new RuntimeException('Invalid worksheet XML.');
        }
        $reader->setParserProperty(XMLReader::LOADDTD, false);
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);

        $allowed = array_fill_keys(array_keys($cells), true);
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new RuntimeException('DOCTYPE is not allowed.');
                }
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') {
                    continue;
                }

                $coordinate = $reader->getAttribute('r');
                if ($coordinate === null || !isset($allowed[$coordinate])) {
                    // Do not inspect attributes or text of non-allowlisted cells.
                    continue;
                }

                $cellType = $reader->getAttribute('t');
                $cellXml = $reader->readOuterXML();
                if ($cellXml === '') {
                    $statuses[$coordinate]['status'] = 'CELL_UNREADABLE';
                    continue;
                }

                $statuses[$coordinate]['status'] = self::evaluateAllowlistedCell(
                    $cellXml,
                    $cellType,
                    $cells[$coordinate]['expected_labels']
                );
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level >= LIBXML_ERR_ERROR) {
                    throw new RuntimeException('Invalid worksheet XML.');
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        ksort($statuses, SORT_NATURAL);
        return array_values($statuses);
    }

    /**
     * The actual cell text is held only in this local scope and is never
     * returned, logged, or interpolated into an exception.
     *
     * @param array<int, string> $expectedLabels
     */
    private static function evaluateAllowlistedCell(string $cellXml, ?string $cellType, array $expectedLabels): string
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($cellXml, LIBXML_NONET | LIBXML_COMPACT)) {
                return 'CELL_XML_INVALID';
            }

            $xpath = new DOMXPath($dom);
            if ($xpath->query('//*[local-name()="f"]')->length > 0) {
                return 'FORMULA_BLOCKED';
            }
            if ($cellType === 's') {
                return 'SHARED_STRING_BLOCKED';
            }
            if ($cellType !== 'inlineStr') {
                return 'UNSUPPORTED_CELL_TYPE';
            }

            $textNodes = $xpath->query('//*[local-name()="is"]//*[local-name()="t"]');
            if ($textNodes === false || $textNodes->length === 0) {
                return 'EMPTY_INLINE_STRING';
            }

            $actual = '';
            foreach ($textNodes as $node) {
                $actual .= $node->textContent;
                if (strlen($actual) > 512) {
                    unset($actual);
                    return 'LABEL_TOO_LONG';
                }
            }

            $actual = self::normalizeLabel($actual);
            foreach ($expectedLabels as $expected) {
                if (hash_equals(self::normalizeLabel($expected), $actual)) {
                    unset($actual);
                    return 'MATCH';
                }
            }

            unset($actual);
            return 'LABEL_MISMATCH';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }


    private static function isForbiddenField(string $field): bool
    {
        $parts = explode('.', strtolower($field));
        $forbidden = [
            'password', 'senha', 'token', 'secret', 'credential', 'credentials',
            'login', 'username', 'api_key', 'private_key', 'access_token',
            'ip', 'internal_ip', 'external_ip', 'gateway', 'dns', 'proxy',
            'port', 'web_port', 'ssh_port', 'proxy_port', 'access_link',
            'link', 'url', 'subnet_mask', 'pabx_subnet_mask',
            'external_id', 'newbot_administrators', 'authentication', 'auth',
        ];

        foreach ($parts as $part) {
            if (in_array($part, $forbidden, true)) {
                return true;
            }
            if (preg_match('/(?:^|_)(?:password|senha|token|secret|credential|login|username|api_key|private_key|access_token|ip|port|gateway|dns|proxy|link|url|subnet_mask)(?:_|$)/', $part)) {
                return true;
            }
        }

        return false;
    }

    private static function isForbiddenLabel(string $label): bool
    {
        $normalized = self::normalizeLabel($label);
        return preg_match(
            '/(?:^|[^a-z0-9])(?:senha|password|passphrase|token|chave|secret|login|username|usuário|usuario|credencial|acesso|autenticação|autenticacao|ip|gateway|dns|proxy|porta|ssh|api|api key|link|url)(?:$|[^a-z0-9])/iu',
            $normalized
        ) === 1;
    }

    private static function normalizeLabel(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        $value = strtr($value, [
            'Á' => 'á', 'À' => 'à', 'Â' => 'â', 'Ã' => 'ã',
            'É' => 'é', 'Ê' => 'ê', 'Í' => 'í',
            'Ó' => 'ó', 'Ô' => 'ô', 'Õ' => 'õ',
            'Ú' => 'ú', 'Ü' => 'ü', 'Ç' => 'ç',
        ]);
        return strtolower($value);
    }

    private static function findWorksheetPath(ZipArchive $zip, string $sheetName): ?string
    {
        $workbook = self::parseXml(self::readEntry($zip, 'xl/workbook.xml', self::MAX_METADATA_BYTES));
        $relationships = self::parseXml(self::readEntry($zip, 'xl/_rels/workbook.xml.rels', self::MAX_METADATA_BYTES));

        $workbookXPath = new DOMXPath($workbook);
        $relationshipXPath = new DOMXPath($relationships);
        $sheets = $workbookXPath->query('//*[local-name()="sheet"]');
        $rels = $relationshipXPath->query('//*[local-name()="Relationship"]');
        if ($sheets === false || $rels === false) {
            return null;
        }

        $relationshipTargets = [];
        foreach ($rels as $relationship) {
            if (strtolower($relationship->getAttribute('TargetMode')) === 'external') {
                continue;
            }
            $relationshipTargets[$relationship->getAttribute('Id')] = $relationship->getAttribute('Target');
        }

        foreach ($sheets as $sheet) {
            if ($sheet->getAttribute('name') !== $sheetName) {
                continue;
            }

            $relationshipId = $sheet->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id'
            );
            return self::resolveWorksheetPath($relationshipTargets[$relationshipId] ?? '');
        }

        return null;
    }

    private static function resolveWorksheetPath(string $target): ?string
    {
        $target = str_replace('\\', '/', trim($target));
        if ($target === '' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $target)) {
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

    private static function parseXml(string $xml): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('Invalid workbook metadata.');
            }
            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function readEntry(ZipArchive $zip, string $entry, int $limit): string
    {
        $stat = $zip->statName($entry);
        if ($stat === false || (int) ($stat['size'] ?? 0) > $limit) {
            throw new RuntimeException('Missing or oversized XLSX entry.');
        }

        $stream = $zip->getStream($entry);
        if ($stream === false) {
            throw new RuntimeException('Unable to open XLSX entry.');
        }

        try {
            $contents = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }

        if ($contents === false || strlen($contents) > $limit) {
            throw new RuntimeException('XLSX entry exceeds configured limit.');
        }

        return $contents;
    }

    /**
     * @param array<int, array<string, string>> $fields
     * @return array<string, mixed>
     */
    private static function result(string $path, string $layoutId, array $fields): array
    {
        $hash = is_file($path) ? hash_file('sha256', $path) : false;
        return [
            'layout_id' => $layoutId,
            'file_sha256' => is_string($hash) ? $hash : null,
            'fields' => $fields,
        ];
    }
}
