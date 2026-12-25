<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/tools/propor-allowlists-cabecalhos-xlsx.php';

function expectProposal(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$familyNames = [
    'INVENTARIO' => 'INVENTÁRIO',
    'REDE' => 'REDE',
    'URA' => 'URA',
    'DIRECIONAMENTO' => 'DIRECIONAMENTO',
    'NEWBOT' => 'INformações Newbot',
];
$sheets = [];
foreach ($familyNames as $family => $sheetName) {
    for ($sample = 1; $sample <= 3; $sample++) {
        $rows = [];
        for ($rowNumber = 1; $rowNumber <= 7; $rowNumber++) {
            $rows[] = [
                'row' => $rowNumber,
                'cells' => 2,
                'coordinates' => ['A' . $rowNumber, 'B' . $rowNumber],
                'truncated' => false,
            ];
        }
        if ($sample === 3) {
            $rows[] = [
                'row' => 8,
                'cells' => 1,
                'coordinates' => ['C8'],
                'truncated' => false,
            ];
        }
        $sheets[] = [
            'file' => 'sample/' . strtolower($family) . '-' . $sample . '.xlsx',
            'sheet' => $sheetName,
            'status' => 'OK',
            'rows' => $rows,
            'untrusted_canary' => 'DO_NOT_COPY_THIS_VALUE',
        ];
    }
}

$proposal = proposalBuild([
    'mode' => 'structural_metadata_only',
    'max_rows' => 40,
    'sheets' => $sheets,
]);
expectProposal($proposal['text_extraction_performed'] === false, 'Não pode ler texto.');
expectProposal($proposal['cell_values_read'] === false, 'Não pode ler valores.');
expectProposal($proposal['shared_strings_opened'] === false, 'Não pode abrir shared strings.');
expectProposal($proposal['automatic_approval'] === false, 'Não pode aprovar allowlists.');
expectProposal(count($proposal['samples']) === 15, 'Devem existir três amostras por família.');

foreach ($familyNames as $family => $_sheetName) {
    $familySamples = array_values(array_filter(
        $proposal['samples'],
        static fn (array $sample): bool => $sample['family'] === $family
    ));
    expectProposal(count($familySamples) === 3, 'Cada família deve ter três amostras.');
    expectProposal(
        array_column($familySamples, 'signature_rank') === [1, 1, 2],
        'A seleção deve conter duas amostras modais e uma variante.'
    );
    foreach ($familySamples as $sample) {
        expectProposal($sample['approval_status'] === 'PENDING_HUMAN_REVIEW', 'Revisão humana obrigatória.');
        expectProposal($sample['text_extraction_authorized'] === false, 'Extração não pode ser autorizada.');
        expectProposal(count($sample['candidate_rows']) > 0, 'Amostra deve conter linhas candidatas.');
        foreach ($sample['candidate_rows'] as $candidateRow) {
            foreach ($candidateRow['coordinates'] as $coordinate) {
                expectProposal(
                    (bool) preg_match('/^[A-Z]{1,3}' . $candidateRow['row'] . '$/', $coordinate),
                    'Coordenada deve pertencer à linha candidata.'
                );
            }
        }
    }
}

$serialized = json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
expectProposal(!str_contains($serialized, 'DO_NOT_COPY_THIS_VALUE'), 'Não pode copiar conteúdo extra do inventário.');

$invalidRejected = false;
try {
    proposalBuild(['mode' => 'other', 'max_rows' => 40, 'sheets' => []]);
} catch (RuntimeException) {
    $invalidRejected = true;
}
expectProposal($invalidRejected, 'Formato de inventário desconhecido deve ser rejeitado.');

$unsafePathRejected = false;
try {
    proposalBuild([
        'mode' => 'structural_metadata_only',
        'max_rows' => 40,
        'sheets' => [[
            'file' => '../outside.xlsx',
            'sheet' => 'INVENTÁRIO',
            'status' => 'OK',
            'rows' => [],
        ]],
    ]);
} catch (RuntimeException) {
    $unsafePathRejected = true;
}
expectProposal($unsafePathRejected, 'Caminho fora da pasta de origem deve ser rejeitado.');

fwrite(STDOUT, "OK: proposta determinística de amostras por família, sem ler XLSX, rótulos ou valores.\n");
