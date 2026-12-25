<?php
declare(strict_types=1);

/**
 * Mapeia candidatos a rótulos nas áreas iniciais das planilhas XLSX.
 *
 * Segurança:
 * - examina somente células textuais das primeiras N linhas (padrão: 15; máximo: 20);
 * - não lê valores numéricos, fórmulas, nem linhas posteriores à faixa;
 * - em sharedStrings, extrai somente índices referenciados pelas células textuais da faixa;
 * - não exporta textos que pareçam valores pessoais, contatos, endereços, IPs ou segredos;
 * - identifica rótulos sensíveis (senha, login, token, IP etc.) para bloqueio de valores
 *   em etapas futuras; o rótulo pode aparecer, mas seu conteúdo nunca deve ser importado;
 * - não acessa SQLite e não modifica arquivos de origem.
 *
 * Uso:
 * php tools/mapear-cabecalhos-planilhas.php [pasta] [saida.csv] [linhas-cabecalho]
 */

const HEADER_ROWS_DEFAULT = 15;
const HEADER_ROWS_MAX = 20;
const MAX_XLSX_XML_BYTES = 134217728;
const MAX_SHARED_STRINGS_BYTES = 67108864;

function readZipEntry(ZipArchive $zip, string $name, int $limit): string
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

function safeDom(string $xml): DOMDocument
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

function worksheetPath(string $target): ?string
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

function sensitiveLabel(string $label): bool
{
    return preg_match('/\\b(senha|password|pass|token|secret|login|usuario|usuário|ip|endereco ip|endereço ip|chave|api key|credencial)\\b/iu', $label) === 1;
}

function safeLabel(string $value): ?string
{
    $value = preg_replace('/[\\x00-\\x1F\\x7F]/u', ' ', $value) ?? '';
    $value = trim(preg_replace('/\\s+/u', ' ', $value) ?? '');
    if ($value === '' || mb_strlen($value, 'UTF-8') > 120) return null;

    // Nunca exportar valores que tenham aparência de dado pessoal, contato ou segredo.
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/iu', $value)) return null;
    if (preg_match('~https?://|www\\.|[a-z0-9_-]+\\.(com|net|org|br)(/|$)~iu', $value)) return null;
    if (preg_match('/\\b(?:\\d{1,3}\\.){3}\\d{1,3}\\b/', $value)) return null;
    if (preg_match('/\\d{7,}/', preg_replace('/\\D/', '', $value) ?? '')) return null;
    if (preg_match('/\\b(senha|password|token|secret)\\s*[:=]\\s*\\S+/iu', $value)) return null;

    // Um rótulo precisa conter letras; valores puramente numéricos/datas não entram.
    if (preg_match('/\\p{L}/u', $value) !== 1) return null;
    return $value;
}

function sharedStringsFor(array $wanted, string $xml): array
{
    if ($wanted === []) return [];
    $reader = new XMLReader();
    if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('Não foi possível ler sharedStrings.xml.');
    }
    $wanted = array_fill_keys(array_map('intval', array_keys($wanted)), true);
    $found = [];
    $index = 0;
    try {
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'si') continue;
            if (isset($wanted[$index])) {
                $found[$index] = $reader->readString();
            } else {
                $reader->next('si');
            }
            $index++;
        }
    } finally {
        $reader->close();
    }
    return $found;
}

function scanHeaderCells(ZipArchive $zip, string $sheetPath, int $maxRows): array
{
    $xml = readZipEntry($zip, $sheetPath, MAX_XLSX_XML_BYTES);
    $reader = new XMLReader();
    if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('Não foi possível iniciar a leitura da aba.');
    }

    $sharedIndexes = [];
    $inline = [];
    $row = 0;
    try {
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) continue;
            if ($reader->localName === 'row') {
                $row = (int) ($reader->getAttribute('r') ?? '0');
                if ($row > $maxRows) break;
                continue;
            }
            if ($reader->localName !== 'c' || $row < 1 || $row > $maxRows) continue;

            $ref = $reader->getAttribute('r') ?? '';
            $type = $reader->getAttribute('t') ?? '';
            if ($ref === '') continue;

            if ($type === 's') {
                $indexText = $reader->readString();
                if (ctype_digit(trim($indexText))) $sharedIndexes[$ref] = (int) trim($indexText);
            } elseif ($type === 'inlineStr') {
                $text = safeLabel($reader->readString());
                if ($text !== null) $inline[$ref] = $text;
            }
            // Tipos numéricos, fórmulas e resultados de fórmula são ignorados.
        }
    } finally {
        $reader->close();
    }

    $sharedXml = '';
    if ($sharedIndexes !== []) {
        $sharedXml = readZipEntry($zip, 'xl/sharedStrings.xml', MAX_SHARED_STRINGS_BYTES);
    }
    $strings = $sharedXml !== '' ? sharedStringsFor(array_values($sharedIndexes), $sharedXml) : [];

    $result = [];
    foreach ($sharedIndexes as $ref => $index) {
        $label = safeLabel((string) ($strings[$index] ?? ''));
        if ($label !== null) $result[$ref] = $label;
    }
    foreach ($inline as $ref => $label) $result[$ref] = $label;
    return $result;
}

function inspectWorkbook(string $path, string $relative, int $maxRows): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return [['arquivo' => $relative, 'aba' => '', 'celula' => '', 'rotulo' => '', 'sensivel' => '', 'status' => 'ERRO_AO_ABRIR']];
    }

    $out = [];
    try {
        $workbook = safeDom(readZipEntry($zip, 'xl/workbook.xml', 8388608));
        $rels = safeDom(readZipEntry($zip, 'xl/_rels/workbook.xml.rels', 8388608));
        $wx = new DOMXPath($workbook);
        $rx = new DOMXPath($rels);
        $sheets = $wx->query('//*[local-name()="sheet"]');
        $relationships = $rx->query('//*[local-name()="Relationship"]');
        if (!$sheets || !$relationships) throw new RuntimeException('Metadados de abas indisponíveis.');

        $map = [];
        foreach ($relationships as $rel) {
            if (strtolower($rel->getAttribute('TargetMode')) === 'external') continue;
            $map[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }

        foreach ($sheets as $sheet) {
            $name = $sheet->getAttribute('name');
            $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $target = $map[$rid] ?? '';
            $entry = worksheetPath($target);
            if ($entry === null) {
                $out[] = ['arquivo' => $relative, 'aba' => $name, 'celula' => '', 'rotulo' => '', 'sensivel' => '', 'status' => 'CAMINHO_INVALIDO'];
                continue;
            }
            try {
                $labels = scanHeaderCells($zip, $entry, $maxRows);
                if ($labels === []) {
                    $out[] = ['arquivo' => $relative, 'aba' => $name, 'celula' => '', 'rotulo' => '', 'sensivel' => '', 'status' => 'SEM_ROTULOS_CANDIDATOS'];
                    continue;
                }
                foreach ($labels as $cell => $label) {
                    $out[] = [
                        'arquivo' => $relative,
                        'aba' => $name,
                        'celula' => $cell,
                        'rotulo' => $label,
                        'sensivel' => sensitiveLabel($label) ? 'SIM' : 'NAO',
                        'status' => 'CANDIDATO',
                    ];
                }
            } catch (Throwable) {
                $out[] = ['arquivo' => $relative, 'aba' => $name, 'celula' => '', 'rotulo' => '', 'sensivel' => '', 'status' => 'ERRO_LEITURA_CABECALHO'];
            }
        }
    } catch (Throwable) {
        $out[] = ['arquivo' => $relative, 'aba' => '', 'celula' => '', 'rotulo' => '', 'sensivel' => '', 'status' => 'ERRO_METADADOS'];
    } finally {
        $zip->close();
    }
    return $out;
}

function main(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        echo "Uso: php tools/mapear-cabecalhos-planilhas.php [pasta] [saida.csv] [linhas 1-20]" . PHP_EOL;
        return 0;
    }
    $input = $argv[1] ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'planilhas-excel';
    $output = $argv[2] ?? getcwd() . DIRECTORY_SEPARATOR . 'mapeamento-cabecalhos.csv';
    $maxRows = isset($argv[3]) ? (int) $argv[3] : HEADER_ROWS_DEFAULT;
    if ($maxRows < 1 || $maxRows > HEADER_ROWS_MAX) {
        fwrite(STDERR, 'ERRO: a faixa de leitura deve ficar entre 1 e ' . HEADER_ROWS_MAX . ' linhas.' . PHP_EOL);
        return 1;
    }
    $directory = realpath($input);
    if ($directory === false || !is_dir($directory)) {
        fwrite(STDERR, 'ERRO: pasta de entrada não encontrada.' . PHP_EOL);
        return 1;
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'xlsx') $files[] = $file->getPathname();
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    $handle = fopen($output, 'wb');
    if ($handle === false) {
        fwrite(STDERR, 'ERRO: não foi possível criar o CSV.' . PHP_EOL);
        return 1;
    }
    try {
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['arquivo', 'aba', 'celula', 'rotulo', 'sensivel', 'status'], ';', '"', '');
        $counts = [];
        foreach ($files as $file) {
            $relative = ltrim(substr($file, strlen($directory)), DIRECTORY_SEPARATOR);
            foreach (inspectWorkbook($file, $relative, $maxRows) as $row) {
                fputcsv($handle, array_values($row), ';', '"', '');
                $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
            }
        }
    } finally {
        fclose($handle);
    }
    echo 'Arquivos XLSX: ' . count($files) . PHP_EOL;
    echo 'Faixa lida: linhas 1 a ' . $maxRows . PHP_EOL;
    echo 'CSV gerado: ' . $output . PHP_EOL;
    foreach ($counts ?? [] as $status => $count) echo $status . ': ' . $count . PHP_EOL;
    return 0;
}

exit(main($argv));
