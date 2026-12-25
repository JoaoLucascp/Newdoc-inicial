<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/tools/AllowedXlsxLabels.php';

use NewDoc\Import\AllowedXlsxLabels;

function expectLabelTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function createSyntheticXlsx(string $path): void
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
        . '<sheets><sheet name="DOCUMENTAÇÃO CENTRAL" sheetId="1" r:id="rId1"/></sheets></workbook>'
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
        . '<dimension ref="A1:G1"/><sheetData><row r="1">'
        . '<c r="A1" t="inlineStr"><is><t>Nome da empresa</t></is></c>'
        . '<c r="B1" t="inlineStr"><is><t>SEGREDO_CANARIO_FORA_ALLOWLIST</t></is></c>'
        . '<c r="C1" t="inlineStr"><is><t>SEGREDO_CANARIO_LABEL_DIVERGENTE</t></is></c>'
        . '<c r="D1"><f>1+1</f><v>2</v></c>'
        . '<c r="E1" t="s"><v>0</v></c>'
        . '<c r="G1" t="inlineStr"><is><t>NÚMERO DO RAMAL</t></is></c>'
        . '</row></sheetData></worksheet>'
    );
    $zip->addFromString(
        'xl/sharedStrings.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1">'
        . '<si><t>SEGREDO_CANARIO_SHARED_STRING</t></si></sst>'
    );
    $zip->close();
}

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-allowlist-' . bin2hex(random_bytes(6));
if (!mkdir($workspace, 0700, true)) {
    throw new RuntimeException('Não foi possível criar workspace temporário.');
}

$xlsxPath = $workspace . DIRECTORY_SEPARATOR . 'synthetic.xlsx';
$allowlistPath = null;

try {
    createSyntheticXlsx($xlsxPath);

    $layout = [
        'id' => 'synthetic_layout_v1',
        'sheet' => 'DOCUMENTAÇÃO CENTRAL',
        'cells' => [
            'A1' => [
                'field' => 'company.name',
                'expected_labels' => ['Nome da empresa', 'Empresa'],
            ],
            'C1' => [
                'field' => 'newsic.extension_number',
                'expected_labels' => ['Número do ramal'],
            ],
            'D1' => [
                'field' => 'newsic.server_name',
                'expected_labels' => ['Servidor'],
            ],
            'E1' => [
                'field' => 'newsic.extension_number',
                'expected_labels' => ['Ramal'],
            ],
            'F1' => [
                'field' => 'newvoz.phone_number',
                'expected_labels' => ['Telefone'],
            ],
            'G1' => [
                'field' => 'newsic.extension_number',
                'expected_labels' => ['Número do ramal'],
            ],
        ],
    ];

    $result = AllowedXlsxLabels::inspect($xlsxPath, $layout);
    $byCell = [];
    foreach ($result['fields'] as $field) {
        $byCell[$field['cell']] = $field;
    }

    expectLabelTest($byCell['A1']['status'] === 'MATCH', 'Rótulo inline aprovado deveria corresponder.');
    expectLabelTest($byCell['C1']['status'] === 'LABEL_MISMATCH', 'Rótulo divergente deveria ser rejeitado sem expor o texto.');
    expectLabelTest($byCell['D1']['status'] === 'FORMULA_BLOCKED', 'Fórmula deve ser bloqueada antes de qualquer comparação.');
    expectLabelTest($byCell['E1']['status'] === 'SHARED_STRING_BLOCKED', 'Shared string deve ser bloqueada sem abrir sharedStrings.xml.');
    expectLabelTest($byCell['F1']['status'] === 'MISSING', 'Célula ausente deve ser reportada sem buscar conteúdo.');
    expectLabelTest($byCell['G1']['status'] === 'MATCH', 'Comparação deve normalizar caixa e acentos em português.');
    expectLabelTest(!isset($byCell['B1']), 'Célula fora da allowlist não deve aparecer no resultado.');

    $serialized = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expectLabelTest(is_string($serialized), 'Resultado deve ser serializável como JSON.');
    foreach ([
        'SEGREDO_CANARIO_FORA_ALLOWLIST',
        'SEGREDO_CANARIO_LABEL_DIVERGENTE',
        'SEGREDO_CANARIO_SHARED_STRING',
        '1+1',
    ] as $canary) {
        expectLabelTest(!str_contains($serialized, $canary), 'O relatório não pode conter valores de células ou canários.');
    }

    expectLabelTest(
        is_string($result['file_sha256']) && preg_match('/^[a-f0-9]{64}$/', $result['file_sha256']) === 1,
        'O resultado deve identificar o arquivo somente por hash.'
    );

    $allowlistPath = $workspace . DIRECTORY_SEPARATOR . 'allowlist.json';
    $allowlistJson = json_encode([
        'version' => 1,
        'layouts' => ['synthetic_layout_v1' => $layout],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    file_put_contents($allowlistPath, $allowlistJson);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([
        PHP_BINARY,
        dirname(__DIR__) . '/tools/ler-rotulos-allowlist.php',
        $xlsxPath,
        $allowlistPath,
        'synthetic_layout_v1',
    ], $descriptors, $pipes);
    expectLabelTest(is_resource($process), 'CLI do leitor deve iniciar.');
    fclose($pipes[0]);
    $cliOutput = stream_get_contents($pipes[1]);
    $cliError = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $cliExit = proc_close($process);
    expectLabelTest($cliExit === 0 && is_string($cliOutput), 'CLI deve concluir dry-run com allowlist válida.');
    expectLabelTest(!str_contains($cliOutput, 'SEGREDO_CANARIO'), 'CLI não pode imprimir valores-canário.');
    expectLabelTest($cliError === '', 'CLI não deve emitir erro para o caso sintético válido.');

    $sourceHashBefore = hash_file('sha256', $xlsxPath);
    $collisionProcess = proc_open([
        PHP_BINARY,
        dirname(__DIR__) . '/tools/ler-rotulos-allowlist.php',
        $xlsxPath,
        $allowlistPath,
        'synthetic_layout_v1',
        $xlsxPath,
    ], $descriptors, $collisionPipes);
    expectLabelTest(is_resource($collisionProcess), 'CLI de colisão deve iniciar.');
    fclose($collisionPipes[0]);
    stream_get_contents($collisionPipes[1]);
    stream_get_contents($collisionPipes[2]);
    fclose($collisionPipes[1]);
    fclose($collisionPipes[2]);
    $collisionExit = proc_close($collisionProcess);
    expectLabelTest($collisionExit !== 0, 'CLI deve recusar destino igual ao XLSX de entrada.');
    expectLabelTest(hash_file('sha256', $xlsxPath) === $sourceHashBefore, 'CLI não pode sobrescrever a planilha de entrada.');

    $invalidLayoutRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'invalid_layout',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A0' => ['field' => 'company.name', 'expected_labels' => ['Empresa']],
            ],
        ]);
    } catch (RuntimeException) {
        $invalidLayoutRejected = true;
    }
    expectLabelTest($invalidLayoutRejected, 'Coordenadas inválidas devem ser rejeitadas antes da leitura.');

    $sensitiveFieldRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'sensitive_field_test',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A1' => ['field' => 'newsic.web_password_encrypted', 'expected_labels' => ['Servidor']],
            ],
        ]);
    } catch (RuntimeException) {
        $sensitiveFieldRejected = true;
    }
    expectLabelTest($sensitiveFieldRejected, 'Campos de credenciais devem ser recusados pela allowlist.');

    $administratorFieldRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'administrator_field_test',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A1' => ['field' => 'newbot_administrators.name', 'expected_labels' => ['Nome']],
            ],
        ]);
    } catch (RuntimeException) {
        $administratorFieldRejected = true;
    }
    expectLabelTest($administratorFieldRejected, 'A entidade de administradores deve permanecer fora do mapeamento automático.');

    $externalIdRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'external_id_test',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A1' => ['field' => 'newbot_channels.external_id', 'expected_labels' => ['Identificador']],
            ],
        ]);
    } catch (RuntimeException) {
        $externalIdRejected = true;
    }
    expectLabelTest($externalIdRejected, 'Identificadores externos devem ficar bloqueados até validação manual.');

    $sensitiveLabelRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'sensitive_label_test',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A1' => ['field' => 'company.name', 'expected_labels' => ['Senha']],
            ],
        ]);
    } catch (RuntimeException) {
        $sensitiveLabelRejected = true;
    }
    expectLabelTest($sensitiveLabelRejected, 'Rótulos de autenticação devem ser recusados pela allowlist.');

    $userLabelRejected = false;
    try {
        AllowedXlsxLabels::inspect($xlsxPath, [
            'id' => 'user_label_test',
            'sheet' => 'DOCUMENTAÇÃO CENTRAL',
            'cells' => [
                'A1' => ['field' => 'company.name', 'expected_labels' => ['Usuário']],
            ],
        ]);
    } catch (RuntimeException) {
        $userLabelRejected = true;
    }
    expectLabelTest($userLabelRejected, 'Rótulos de usuário/autenticação devem ser recusados.');

    fwrite(STDOUT, "OK: leitor XLSX allowlist, bloqueio de sharedStrings/fórmulas, isolamento de células e relatório sem valores.\n");
} finally {
    if (is_file($xlsxPath)) {
        unlink($xlsxPath);
    }
    if (is_string($allowlistPath) && is_file($allowlistPath)) {
        unlink($allowlistPath);
    }
    if (is_dir($workspace)) {
        rmdir($workspace);
    }
}
