<?php

declare(strict_types=1);

namespace NewDoc;

use RuntimeException;

final class CompanyImportPlanner
{
    private const IGNORED_TITLE = 'MODELO PADRAO DA DOCUMENTACAO';
    private const KNOWN_SERVICES = ['newsic', 'newbot', 'newvoz'];

    public static function normalizeName(string $name): string
    {
        $name = trim(mb_strtolower($name, 'UTF-8'));
        $name = strtr($name, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
        $name = preg_replace('/[\p{P}\p{S}]+/u', ' ', $name) ?? '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';

        return trim($name);
    }

    /**
     * @param array<string,mixed> $manifest
     * @param list<array{id:int,name:string}> $existingCompanies
     * @return array<string,mixed>
     */
    public static function build(array $manifest, array $existingCompanies): array
    {
        if (($manifest['version'] ?? null) !== 1 || !is_array($manifest['companies'] ?? null)) {
            throw new RuntimeException('Manifesto incompatível: esperado version=1 e companies como lista.');
        }

        $groups = [];
        $skipped = [];
        foreach ($manifest['companies'] as $entryIndex => $entry) {
            if (!is_array($entry)) {
                $skipped[] = ['entry' => $entryIndex, 'reason' => 'registro_invalido'];
                continue;
            }

            $name = trim((string) ($entry['name'] ?? ''));
            $key = self::normalizeName($name);
            if ($key === '' || $key === self::normalizeName(self::IGNORED_TITLE)) {
                $skipped[] = ['name' => $name, 'reason' => 'titulo_generico_ou_vazio'];
                continue;
            }
            if (mb_strlen($name, 'UTF-8') > 200) {
                $skipped[] = ['name' => mb_substr($name, 0, 80, 'UTF-8'), 'reason' => 'nome_excede_200_caracteres'];
                continue;
            }

            $sources = is_array($entry['sources'] ?? null) ? $entry['sources'] : [];
            $acceptedSources = [];
            foreach ($sources as $source) {
                if (!is_array($source)) {
                    continue;
                }
                $service = strtolower(trim((string) ($source['service'] ?? '')));
                $file = trim((string) ($source['file'] ?? ''));
                if (!in_array($service, self::KNOWN_SERVICES, true)) {
                    $skipped[] = [
                        'name' => $name,
                        'file' => basename($file),
                        'reason' => 'servico_desconhecido',
                    ];
                    continue;
                }
                if ($file !== '') {
                    $acceptedSources[] = [
                        'file' => basename($file),
                        'service' => $service,
                    ];
                }
            }

            if ($acceptedSources === []) {
                $skipped[] = ['name' => $name, 'reason' => 'sem_fonte_de_servico_reconhecida'];
                continue;
            }

            if (!isset($groups[$key])) {
                $groups[$key] = ['name' => $name, 'key' => $key, 'sources' => [], 'warnings' => []];
            }
            foreach ($acceptedSources as $source) {
                $groups[$key]['sources'][$source['service'] . '|' . $source['file']] = $source;
            }
            foreach (($entry['warnings'] ?? []) as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $groups[$key]['warnings'][$warning] = true;
                }
            }
        }

        $existingByKey = [];
        foreach ($existingCompanies as $company) {
            $existingName = (string) ($company['name'] ?? '');
            $existingKey = self::normalizeName($existingName);
            if ($existingKey !== '') {
                $existingByKey[$existingKey][] = [
                    'id' => (int) $company['id'],
                    'name' => $existingName,
                ];
            }
        }

        $create = [];
        $alreadyExists = [];
        $ambiguous = [];
        foreach ($groups as $key => $group) {
            $candidate = [
                'name' => $group['name'],
                'normalized_key' => $key,
                'sources' => array_values($group['sources']),
                'warnings' => array_keys($group['warnings']),
            ];
            $matches = $existingByKey[$key] ?? [];
            if (count($matches) > 1) {
                $ambiguous[] = $candidate + ['existing_matches' => $matches, 'reason' => 'mais_de_uma_empresa_existente_com_a_mesma_chave'];
            } elseif (count($matches) === 1) {
                $alreadyExists[] = $candidate + ['existing_company' => $matches[0]];
            } else {
                $create[] = $candidate;
            }
        }

        return [
            'manifest_generated_at' => (string) ($manifest['generated_at'] ?? ''),
            'manifest_rule_ignored' => (string) ($manifest['rule'] ?? ''),
            'identity_rule' => 'nome_normalizado_com_filial_unidade_preservada',
            'scope' => 'companies',
            'create' => $create,
            'already_exists' => $alreadyExists,
            'ambiguous' => $ambiguous,
            'skipped' => $skipped,
            'summary' => [
                'manifest_entries' => count($manifest['companies']),
                'unique_candidate_companies' => count($groups),
                'to_create' => count($create),
                'already_exists' => count($alreadyExists),
                'ambiguous' => count($ambiguous),
                'skipped_entries_or_sources' => count($skipped),
            ],
        ];
    }
}
