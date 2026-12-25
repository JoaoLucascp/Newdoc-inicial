<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/tools/inventariar-coordenadas-cabecalhos-xlsx.php';

function expectHeaderCoordinate(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function createHeaderCoordinateXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Não foi possível criar XLSX sintético.');
    }

    $zip->addFromString(
        'xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="ABA SINTETICA" sheetId="1" r:id="rId1"/></sheets></workbook>'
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
        . '<sheetData>'
        . '<row r="1"><c r="A1" t="inlineStr"><is><t>CANARIO_CABECALHO_NAO_EXPORTAR</t></is></c>'
        . '<c r="C1"><v>987654321</v></c></row>'
        . '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="B2"><f>1+1</f><v>2</v></c></row>'
        . '<row r="41"><c r="A41" t="inlineStr"><is><t>CANARIO_FORA_DA_JANELA</t></is></c></row>'
        . '</sheetData></worksheet>'
    );
    $zip->addFromString(
        'xl/sharedStrings.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<si><t>CANARIO_SHARED_NAO_EXPORTAR</t></si></sst>'
    );
    $zip->close();
}

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-header-coordinates-' . bin2hex(random_bytes(6));
if (!mkdir($workspace, 0700, true)) {
    throw new RuntimeException('Não foi possível criar diretório temporário.');
}

$xlsx = $workspace . DIRECTORY_SEPARATOR . 'synthetic.xlsx';

try {
    createHeaderCoordinateXlsx($xlsx);
    $result = headerCandidateInspectWorkbook($xlsx, 'synthetic.xlsx');

    expectHeaderCoordinate(count($result) === 1, 'Deve existir uma aba no resultado.');
    expectHeaderCoordinate($result[0]['status'] === 'OK', 'A aba sintética deve ser inspecionada.');
    expectHeaderCoordinate(count($result[0]['rows']) === 2, 'Somente linhas 1 e 2 devem aparecer na janela estrutural.');

    $rows = [];
    foreach ($result[0]['rows'] as $row) {
        $rows[$row['row']] = $row;
    }

    expectHeaderCoordinate($rows[1]['cells'] === 2, 'A linha 1 deve contar duas células.');
    expectHeaderCoordinate($rows[1]['coordinates'] === ['A1', 'C1'], 'A linha 1 deve registrar somente coordenadas.');
    expectHeaderCoordinate($rows[2]['cells'] === 2, 'A linha 2 deve contar duas células.');
    expectHeaderCoordinate($rows[2]['coordinates'] === ['A2', 'B2'], 'A linha 2 deve registrar as coordenadas esperadas.');

    $serialized = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expectHeaderCoordinate(is_string($serialized), 'O resultado deve ser serializável.');
    foreach (['CANARIO_CABECALHO', 'CANARIO_FORA_DA_JANELA', 'CANARIO_SHARED', '987654321', '1+1'] as $canary) {
        expectHeaderCoordinate(!str_contains($serialized, $canary), 'O relatório não pode conter valores ou texto de células.');
    }

    $source = file_get_contents(dirname(__DIR__) . '/tools/inventariar-coordenadas-cabecalhos-xlsx.php');
    expectHeaderCoordinate(is_string($source), 'O código deve estar disponível para inspeção.');
    foreach (['readString(', 'readOuterXML(', 'textContent', 'nodeValue', 'sharedStrings.xml', 'getAttribute(\'t\''] as $forbidden) {
        expectHeaderCoordinate(!str_contains($source, $forbidden), 'O scanner não pode consultar conteúdo, tipo ou shared strings.');
    }

    fwrite(STDOUT, "OK: coordenadas XLSX nas primeiras linhas sem leitura de conteúdo, tipo ou fórmula.\n");
} finally {
    if (is_file($xlsx)) {
        unlink($xlsx);
    }
    if (is_dir($workspace)) {
        rmdir($workspace);
    }
}
