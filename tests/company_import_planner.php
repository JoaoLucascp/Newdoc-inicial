<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CompanyImportPlanner;

function importAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$manifest = [
    'version' => 1,
    'generated_at' => '2026-12-23T14:08:11+00:00',
    'companies' => [
        [
            'name' => 'ACME - Vila Velha',
            'sources' => [
                ['file' => 'acme-newsic.xlsx', 'service' => 'newsic'],
                ['file' => 'acme-newbot.xlsx', 'service' => 'newbot'],
            ],
            'warnings' => [],
        ],
        [
            'name' => 'Acme Vila Velha',
            'sources' => [['file' => 'acme-newvoz.xlsx', 'service' => 'newvoz']],
            'warnings' => ['nome repetido'],
        ],
        [
            'name' => 'ACME - Vitória',
            'sources' => [['file' => 'acme-vitoria.xlsx', 'service' => 'newsic']],
            'warnings' => [],
        ],
        [
            'name' => 'MODELO PADRÃO DA DOCUMENTAÇÃO',
            'sources' => [['file' => 'modelo.xlsx', 'service' => 'newsic']],
            'warnings' => [],
        ],
        [
            'name' => 'Fonte fora do escopo',
            'sources' => [['file' => 'unknown.xlsx', 'service' => 'desconhecida']],
            'warnings' => [],
        ],
    ],
];

$plan = CompanyImportPlanner::build($manifest, []);
importAssert(count($plan['create']) === 2, 'Filiais/unidades diferentes precisam continuar separadas.');
importAssert(count($plan['create'][0]['sources']) === 2, 'Somente Newsic e Newbot devem ser fontes aceitas nesta importação.');
importAssert(
    count(array_filter($plan['skipped'], static fn (array $item): bool => ($item['file'] ?? '') === 'acme-newvoz.xlsx')) === 1,
    'Newvoz deve ser tratado como fonte fora do escopo e ignorado.'
);
importAssert($plan['summary']['skipped_entries_or_sources'] >= 2, 'Título padrão e serviço desconhecido devem ser ignorados.');
importAssert(CompanyImportPlanner::normalizeName('  São José - Centro! ') === 'sao jose centro', 'Normalização deve remover acentos e pontuação.');

$existingPlan = CompanyImportPlanner::build($manifest, [
    ['id' => 10, 'name' => 'Acme Vila Velha'],
    ['id' => 11, 'name' => 'ACME VITÓRIA'],
]);
importAssert(count($existingPlan['create']) === 0, 'Empresas já existentes não devem ser recriadas.');
importAssert(count($existingPlan['already_exists']) === 2, 'Correspondências únicas devem ser classificadas como existentes.');

// A revalidação deve detectar mudança de identidade mesmo quando a quantidade permanece igual.
$originalPlan = CompanyImportPlanner::build([
    'version' => 1,
    'companies' => [
        ['name' => 'Empresa Alfa', 'sources' => [['file' => 'alfa.xlsx', 'service' => 'newsic']]],
        ['name' => 'Empresa Beta', 'sources' => [['file' => 'beta.xlsx', 'service' => 'newbot']]],
    ],
], []);
$changedPlan = CompanyImportPlanner::build([
    'version' => 1,
    'companies' => [
        ['name' => 'Empresa Alfa', 'sources' => [['file' => 'alfa.xlsx', 'service' => 'newsic']]],
        ['name' => 'Empresa Gama', 'sources' => [['file' => 'gama.xlsx', 'service' => 'newbot']]],
    ],
], []);
$canonical = static function (array $companies): array {
    $result = [];
    foreach ($companies as $company) {
        $result[$company['normalized_key']] = $company['name'];
    }
    ksort($result, SORT_STRING);
    return $result;
};
importAssert(count($originalPlan['create']) === count($changedPlan['create']), 'O cenário concorrente de teste mantém a mesma quantidade de candidatos.');
importAssert(
    $canonical($originalPlan['create']) !== $canonical($changedPlan['create']),
    'A revalidação deve detectar identidades diferentes mesmo quando a quantidade é igual.'
);

$ambiguousPlan = CompanyImportPlanner::build($manifest, [
    ['id' => 10, 'name' => 'Acme Vila Velha'],
    ['id' => 12, 'name' => 'ACME - VILA VELHA'],
]);
importAssert(count($ambiguousPlan['ambiguous']) === 1, 'Mais de uma empresa existente com a mesma chave deve bloquear a aplicação.');

fwrite(STDOUT, "OK: company import planner\n");
