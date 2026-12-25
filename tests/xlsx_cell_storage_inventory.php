<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/tools/inventariar-tipos-celulas-xlsx.php';

function expectStorageInventory(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function createStorageInventoryXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Não foi possível criar o XLSX sintético.');
    }

    $zip->addFromString(
        'xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="ABA TESTE" sheetId="1" r:id="rId1"/></sheets></workbook>'
    );
    $zip->addFromString(
        'xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
        . 'Target="worksheets/sheet1.xml"/></Relationships>'
    );
    $zip->addFromString(
        'xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData><row r="1">'
        . '<c r="A1" t="s"><v>0</v></c>'
        . '<c r="B1" t="inlineStr"><is><t>CANARIO_INLINE_NAO_EXPORTAR</t></is></c>'
        . '<c r="C1"><v>123456</v></c>'
        . '<c r="D1" t="b"><v>1</v></c>'
        . '<c r="E1" t="e"><v>#N/A</v></c>'
        . '</row></sheetData></worksheet>'
    );
    $zip->addFromString(
        'xl/sharedStrings.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<si><t>CANARIO_SHARED_NAO_EXPORTAR</t></si></sst>'
    );
    $zip->close();
}

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-storage-scan-' . bin2hex(random_bytes(6));
if (!mkdir($workspace, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório temporário.');
}

$xlsx = $workspace . DIRECTORY_SEPARATOR . 'synthetic.xlsx';
$report = $workspace . DIRECTORY_SEPARATOR . 'report.csv';

try {
    createStorageInventoryXlsx($xlsx);

    $rows = storageInspectWorkbook($xlsx, 'synthetic.xlsx');
    expectStorageInventory(count($rows) === 1, 'Deve existir uma linha para a aba sintética.');
    expectStorageInventory($rows[0]['status'] === 'OK', 'A aba sintética deve ser lida estruturalmente.');
    expectStorageInventory($rows[0]['celulas_total'] === 5, 'A contagem total de células deve ser 5.');
    expectStorageInventory($rows[0]['shared_strings'] === 1, 'Deve contar uma célula shared string.');
    expectStorageInventory($rows[0]['inline_strings'] === 1, 'Deve contar uma célula inline string.');
    expectStorageInventory($rows[0]['outros_ou_sem_tipo'] === 3, 'Deve contar três células de outros tipos.');

    $serialized = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expectStorageInventory(is_string($serialized), 'O resultado deve ser serializável.');
    expectStorageInventory(!str_contains($serialized, 'CANARIO_INLINE'), 'O resultado não pode conter texto inline.');
    expectStorageInventory(!str_contains($serialized, 'CANARIO_SHARED'), 'O resultado não pode conter texto shared string.');
    expectStorageInventory(!str_contains($serialized, '123456'), 'O resultado não pode conter valores numéricos.');

    $source = file_get_contents(dirname(__DIR__) . '/tools/inventariar-tipos-celulas-xlsx.php');
    expectStorageInventory(is_string($source), 'O código do scanner deve estar disponível para inspeção.');
    expectStorageInventory(!str_contains($source, 'sharedStrings.xml'), 'O scanner não pode abrir nem referenciar a parte sharedStrings.');
    expectStorageInventory(!str_contains($source, 'readString('), 'O scanner não pode usar leitura de texto de XMLReader.');
    expectStorageInventory(!str_contains($source, 'readOuterXML('), 'O scanner não pode extrair XML de células.');

    $cli = proc_open([
        PHP_BINARY,
        dirname(__DIR__) . '/tools/inventariar-tipos-celulas-xlsx.php',
        $workspace,
        $report,
    ], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    expectStorageInventory(is_resource($cli), 'O CLI deve iniciar.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($cli);

    expectStorageInventory($exitCode === 0, 'O CLI deve concluir o inventário sintético: ' . (string) $stderr);
    expectStorageInventory(is_string($stdout) && str_contains($stdout, 'sharedStrings: 1'), 'O resumo deve informar a contagem shared strings.');
    expectStorageInventory(is_file($report), 'O CSV deve ser criado.');
    $csv = file_get_contents($report);
    expectStorageInventory(is_string($csv), 'O CSV deve ser legível.');
    expectStorageInventory(!str_contains($csv, 'CANARIO_'), 'O CSV não pode conter valores-canário.');
    expectStorageInventory(str_contains($csv, 'ABA TESTE'), 'O CSV deve identificar a aba.');
    expectStorageInventory(str_contains($csv, 'synthetic.xlsx'), 'O CSV deve identificar o arquivo.');

    fwrite(STDOUT, "OK: contagem de tipos XLSX por aba, sem leitura de valores ou sharedStrings.xml.\n");
} finally {
    foreach ([$xlsx, $report] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir($workspace)) {
        rmdir($workspace);
    }
}
