<?php

declare(strict_types=1);

namespace NewDoc;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class CompanySpreadsheet
{
    private const MAX_ROWS_PER_SECTION = 5000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CompanySpreadsheetXlsx $xlsx = new CompanySpreadsheetXlsx()
    ) {
    }

    public function template(int $companyId): string
    {
        $this->company($companyId);
        $sheets = [];
        foreach (CompanySpreadsheetSchema::sectionLabels() as $section => $label) {
            $rows = $section === 'company'
                ? [$this->spreadsheetRow($section, ['company_id' => $companyId])]
                : [];
            $sheets[] = [
                'name' => $label,
                'headers' => CompanySpreadsheetSchema::headers($section),
                'rows' => $rows,
                'types' => $this->columnTypes($section),
                'validations' => CompanySpreadsheetSchema::validationLists($section),
            ];
        }

        return $this->xlsx->create($sheets);
    }

    public function export(int $companyId, array $sections): array
    {
        $sections = $this->selectedSections($sections);
        $company = $this->company($companyId);
        $sheets = [];

        foreach ($sections as $section) {
            $definition = CompanySpreadsheetSchema::sheetDefinitions()[$section];
            $module = $definition['module'];
            if (!Auth::can($module, 'view')) {
                throw new RuntimeException('Você não tem permissão para exportar ' . $definition['label'] . '.');
            }

            $canonicalRows = match ($definition['kind']) {
                'company' => [$this->companyExportRow($company)],
                'instance' => $this->instanceExportRows($companyId, $definition['service']),
                'child' => $this->childExportRows($companyId, $definition['service'], $definition['record_type']),
                'newvoz' => $this->newvozExportRows($companyId),
                default => [],
            };

            $sheets[] = [
                'name' => $definition['label'],
                'headers' => CompanySpreadsheetSchema::headers($section),
                'rows' => array_map(
                    fn (array $row): array => $this->spreadsheetRow($section, $row),
                    $canonicalRows
                ),
                'types' => $this->columnTypes($section),
                'validations' => CompanySpreadsheetSchema::validationLists($section),
            ];
        }

        $bytes = $this->xlsx->create($sheets);
        Audit::record($this->pdo, 'consulta', 'companies', $companyId, 'exportacao_xlsx', $companyId);

        return [
            'content' => $bytes,
            'filename' => 'empresa-' . $companyId . '-newdoc-' . date('Ymd-His') . '.xlsx',
        ];
    }

    public function import(int $companyId, string $bytes, array $sections): array
    {
        $sections = $this->selectedSections($sections);
        $this->company($companyId);

        $rawSheets = $this->xlsx->read($bytes);
        $nameToSection = array_flip(CompanySpreadsheetSchema::sectionLabels());
        foreach ($rawSheets as $name => $_rows) {
            if (!isset($nameToSection[$name])) {
                throw new RuntimeException('Aba não reconhecida: ' . $name . '. Use o modelo oficial PT-BR baixado do NewDOC.');
            }
        }

        $prepared = [];
        foreach ($rawSheets as $sheetName => $grid) {
            $section = $nameToSection[$sheetName];
            $prepared[$section] = $this->prepareSheet($section, $grid);
        }
        foreach ($sections as $section) {
            if (!array_key_exists($section, $prepared)) {
                throw new RuntimeException(
                    'Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section]
                    . '" ausente. Baixe e use o modelo oficial do sistema.'
                );
            }
        }

        foreach ($sections as $section) {
            $rows = $prepared[$section] ?? [];
            if ($rows === []) {
                continue;
            }
            $definition = CompanySpreadsheetSchema::sheetDefinitions()[$section];
            if ($definition['kind'] === 'company') {
                if (!Auth::can('companies', 'edit')) {
                    throw new RuntimeException('A importação da aba Dados Empresa exige permissão companies:edit.');
                }
            } elseif (!Auth::can($definition['module'], 'add') && !Auth::can($definition['module'], 'edit')) {
                throw new RuntimeException('Sem permissão para importar a aba ' . $definition['label'] . '.');
            }
        }

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Não é possível iniciar a importação dentro de outra transação.');
        }

        $this->pdo->beginTransaction();
        $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $instanceMaps = ['newsic' => [], 'newbot' => []];
        try {
            // sectionLabels() mantém a ordem: empresa, instâncias, filhos e Newvoz.
            foreach ($sections as $section) {
                $definition = CompanySpreadsheetSchema::sheetDefinitions()[$section];
                $rows = $prepared[$section] ?? [];
                if ($rows === []) {
                    continue;
                }

                switch ($definition['kind']) {
                    case 'company':
                        $this->applyCompanyRows($companyId, $rows, $summary);
                        break;
                    case 'instance':
                        $this->applyInstanceRows($companyId, $section, $rows, $summary, $instanceMaps);
                        break;
                    case 'child':
                        $this->applyChildRows($companyId, $section, $rows, $summary, $instanceMaps);
                        break;
                    case 'newvoz':
                        $this->applyNewvozRows($companyId, $section, $rows, $summary);
                        break;
                }
            }

            Audit::record(
                $this->pdo,
                'importacao',
                'companies',
                $companyId,
                'planilha_xlsx',
                $companyId
            );
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $summary;
    }

    private function selectedSections(array $sections): array
    {
        $valid = array_keys(CompanySpreadsheetSchema::sectionLabels());
        $provided = array_values(array_unique(array_map('strval', $sections)));
        $unknown = array_values(array_diff($provided, $valid));
        if ($unknown !== []) {
            throw new RuntimeException('A seleção contém uma aba desconhecida.');
        }
        $selected = array_values(array_intersect($valid, $provided));
        if ($selected === []) {
            throw new RuntimeException('Selecione ao menos uma aba.');
        }

        return $selected;
    }

    private function company(int $companyId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM companies WHERE id = :id');
        $statement->execute(['id' => $companyId]);
        $company = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($company)) {
            throw new RuntimeException('Empresa não encontrada.');
        }

        return $company;
    }

    private function companyExportRow(array $company): array
    {
        $row = ['company_id' => (int) $company['id']];
        foreach (CompanySpreadsheetSchema::companyFields() as $field => $_definition) {
            $row[$field] = $company[$field] ?? null;
        }

        return $row;
    }

    private function spreadsheetRow(string $section, array $canonicalRow): array
    {
        $row = [];
        foreach (CompanySpreadsheetSchema::columns($section) as $field => $label) {
            $row[$label] = $canonicalRow[$field] ?? null;
        }

        return $row;
    }

    private function instanceExportRows(int $companyId, string $service): array
    {
        $definition = CompanySpreadsheetSchema::recordDefinitions($service)['instance'];
        $fields = array_keys($definition['fields']);
        $query = $this->pdo->prepare(
            'SELECT id, ' . implode(', ', $fields) . ' FROM ' . $definition['table']
            . ' WHERE company_id = :company_id ORDER BY id'
        );
        $query->execute(['company_id' => $companyId]);

        $rows = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $instance) {
            $instanceId = (int) $instance['id'];
            $row = [
                'instance_ref' => 'id:' . $instanceId,
                'record_id' => $instanceId,
            ];
            foreach ($fields as $field) {
                $row[$field] = $instance[$field] ?? null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function childExportRows(int $companyId, string $service, string $recordType): array
    {
        $definitions = CompanySpreadsheetSchema::recordDefinitions($service);
        $parent = $definitions['instance'];
        $child = $definitions[$recordType];
        $instancesQuery = $this->pdo->prepare(
            'SELECT id FROM ' . $parent['table'] . ' WHERE company_id = :company_id ORDER BY id'
        );
        $instancesQuery->execute(['company_id' => $companyId]);

        $rows = [];
        $fields = array_keys($child['fields']);
        foreach ($instancesQuery->fetchAll(PDO::FETCH_ASSOC) as $instance) {
            $instanceId = (int) $instance['id'];
            $childrenQuery = $this->pdo->prepare(
                'SELECT id, ' . implode(', ', $fields) . ' FROM ' . $child['table']
                . ' WHERE ' . $child['foreign_key'] . ' = :instance_id ORDER BY id'
            );
            $childrenQuery->execute(['instance_id' => $instanceId]);
            foreach ($childrenQuery->fetchAll(PDO::FETCH_ASSOC) as $childRow) {
                $row = [
                    'instance_ref' => 'id:' . $instanceId,
                    'record_id' => (int) $childRow['id'],
                ];
                foreach ($fields as $field) {
                    $row[$field] = $childRow[$field] ?? null;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function newvozExportRows(int $companyId): array
    {
        $fields = array_keys(CompanySpreadsheetSchema::newvozFields());
        $query = $this->pdo->prepare(
            'SELECT id, ' . implode(', ', $fields) . ' FROM newvoz_lines WHERE company_id = :company_id ORDER BY id'
        );
        $query->execute(['company_id' => $companyId]);
        $rows = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $row = ['record_id' => (int) $line['id']];
            foreach ($fields as $field) {
                $row[$field] = $line[$field] ?? null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function prepareSheet(string $section, array $grid): array
    {
        $label = CompanySpreadsheetSchema::sectionLabels()[$section];
        if (!isset($grid[1])) {
            throw new RuntimeException('Aba "' . $label . '": cabeçalho ausente.');
        }

        $headers = CompanySpreadsheetSchema::headers($section);
        $fieldMap = CompanySpreadsheetSchema::fieldMap($section);
        foreach ($headers as $index => $expected) {
            $actual = trim((string) ($grid[1][$index + 1] ?? ''));
            if ($actual !== $expected) {
                throw new RuntimeException(
                    'Aba "' . $label . '", linha 1: coluna ' . ($index + 1)
                    . ' deveria ser "' . $expected . '". Use o modelo oficial PT-BR.'
                );
            }
        }
        foreach ($grid[1] as $columnIndex => $value) {
            if ($columnIndex < 1 || $columnIndex > count($headers) || trim((string) $value) === '') {
                throw new RuntimeException('Aba "' . $label . '", linha 1: cabeçalho extra ou vazio.');
            }
        }
        if (count($grid[1]) !== count($headers)) {
            throw new RuntimeException('Aba "' . $label . '", linha 1: quantidade de colunas inesperada.');
        }

        $fieldDefinitions = CompanySpreadsheetSchema::fieldDefinitions($section);
        $rows = [];
        foreach ($grid as $lineNumber => $cells) {
            if ($lineNumber === 1) {
                continue;
            }
            foreach ($cells as $columnIndex => $cellValue) {
                if ($columnIndex > count($headers) && trim((string) $cellValue) !== '') {
                    $this->rowError($label, (int) $lineNumber, 'há dados além da última coluna do modelo oficial.');
                }
            }

            $record = [];
            $hasValue = false;
            foreach ($headers as $index => $header) {
                $field = $fieldMap[$header];
                $value = (string) ($cells[$index + 1] ?? '');
                if (empty($fieldDefinitions[$field]['preserve'])) {
                    $value = trim($value);
                }
                if ($value !== '') {
                    $hasValue = true;
                }
                $record[$field] = $value;
            }
            if (!$hasValue) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS_PER_SECTION) {
                throw new RuntimeException('Aba "' . $label . '": máximo de 5.000 linhas de dados.');
            }
            $record['_line'] = (int) $lineNumber;
            $rows[] = $record;
        }

        return $rows;
    }

    private function applyCompanyRows(int $companyId, array $rows, array &$summary): void
    {
        if ($rows === []) {
            return;
        }
        $label = CompanySpreadsheetSchema::sectionLabels()['company'];
        if (!Auth::can('companies', 'edit')) {
            throw new RuntimeException('A importação da aba Dados Empresa exige permissão de edição de empresas.');
        }
        if (count($rows) > 1) {
            throw new RuntimeException('Aba "Dados Empresa": deve existir apenas uma linha de empresa.');
        }

        $row = $rows[0];
        $line = $row['_line'];
        if ((string) $row['company_id'] !== (string) $companyId) {
            $this->rowError($label, $line, 'ID da empresa não corresponde à ficha aberta.');
        }

        $data = $this->normaliseFields(
            $label,
            $line,
            $row,
            CompanySpreadsheetSchema::companyFields(),
            false,
            'company'
        );
        $this->updateRecord(
            'companies',
            $companyId,
            null,
            null,
            $data,
            'companies',
            $companyId,
            $summary,
            CompanySpreadsheetSchema::companyFields(),
            $label,
            $line
        );
    }

    private function applyInstanceRows(
        int $companyId,
        string $section,
        array $rows,
        array &$summary,
        array &$instanceMaps
    ): void {
        $sheet = CompanySpreadsheetSchema::sheetDefinitions()[$section];
        $service = $sheet['service'];
        $label = $sheet['label'];
        $definition = CompanySpreadsheetSchema::recordDefinitions($service)['instance'];
        $seenIdentities = [];

        foreach ($rows as $row) {
            $line = $row['_line'];
            $reference = trim((string) ($row['instance_ref'] ?? ''));
            if ($reference === '' || !preg_match('/^(?:id:[1-9][0-9]*|novo-[A-Za-z0-9_-]{1,40})$/D', $reference)) {
                $this->rowError($label, $line, 'Referência da instância inválida; use id:ID para atualizar ou novo-CODIGO para criar.');
            }
            if (isset($instanceMaps[$service][$reference])) {
                $this->rowError($label, $line, 'Referência da instância duplicada nesta planilha.');
            }

            $recordId = $this->parseRecordId($label, $line, $row['record_id'] ?? '');
            $data = $this->normaliseFields($label, $line, $row, $definition['fields'], false, $section);
            if ($recordId !== null) {
                if ($reference !== 'id:' . $recordId) {
                    $this->rowError($label, $line, 'ID do registro e referência da instância não correspondem.');
                }
                $this->requireAction($service, 'edit', $label, $line);
                $this->updateRecord(
                    $definition['table'],
                    $recordId,
                    'company_id',
                    $companyId,
                    $data,
                    $service,
                    $companyId,
                    $summary,
                    $definition['fields'],
                    $label,
                    $line
                );
                $instanceMaps[$service][$reference] = $recordId;
            } else {
                if (!str_starts_with($reference, 'novo-')) {
                    $this->rowError($label, $line, 'Para criar uma instância, use uma referência iniciada por novo- e deixe o ID do registro vazio.');
                }

                // A referência novo-* só existe no arquivo. Para reimportação idempotente,
                // uma chave de negócio deve localizar a instância já criada anteriormente.
                $identityFields = $service === 'newsic'
                    ? ['server_name']
                    : (!empty($data['instance_code']) ? ['instance_code'] : ['instance_name']);
                if (!$this->hasCompleteIdentity(['identity' => $identityFields], $data)) {
                    $identityLabel = $service === 'newsic' ? 'Nome do servidor' : 'Código ou nome da instância';
                    $this->rowError($label, $line, 'Informe ' . $identityLabel . ' para criar ou reconhecer uma instância sem ID.');
                }
                $identityKey = hash('sha256', serialize([
                    $identityFields,
                    array_map(static fn (string $field): mixed => $data[$field] ?? null, $identityFields),
                ]));
                if (isset($seenIdentities[$identityKey])) {
                    $this->rowError($label, $line, 'A chave de identificação da instância está duplicada nesta aba.');
                }
                $seenIdentities[$identityKey] = true;

                $identityDefinition = $definition;
                $identityDefinition['identity'] = $identityFields;
                $matches = $this->findByIdentity($identityDefinition, $companyId, $data);
                if (count($matches) > 1) {
                    $this->rowError($label, $line, 'A identificação da instância corresponde a mais de um registro; use o ID do registro no modelo.');
                }
                if (count($matches) === 1) {
                    $id = (int) $matches[0]['id'];
                    $this->requireAction($service, 'edit', $label, $line);
                    $this->updateRecord(
                        $definition['table'],
                        $id,
                        'company_id',
                        $companyId,
                        $data,
                        $service,
                        $companyId,
                        $summary,
                        $definition['fields'],
                        $label,
                        $line
                    );
                    $instanceMaps[$service][$reference] = $id;
                    continue;
                }

                $this->requireAction($service, 'add', $label, $line);
                $insertData = $this->normaliseFields(
                    $label,
                    $line,
                    $row,
                    $definition['fields'],
                    true,
                    $section
                );
                $id = $this->insertRecord(
                    $definition['table'],
                    'company_id',
                    $companyId,
                    $insertData,
                    $definition['fields'],
                    $service,
                    $companyId
                );
                $instanceMaps[$service][$reference] = $id;
                $summary['created']++;
            }
        }
    }

    private function applyChildRows(
        int $companyId,
        string $section,
        array $rows,
        array &$summary,
        array &$instanceMaps
    ): void {
        $sheet = CompanySpreadsheetSchema::sheetDefinitions()[$section];
        $service = $sheet['service'];
        $recordType = $sheet['record_type'];
        $label = $sheet['label'];
        $definitions = CompanySpreadsheetSchema::recordDefinitions($service);
        $parentDefinition = $definitions['instance'];
        $definition = $definitions[$recordType];
        $seenIds = [];
        $seenIdentities = [];

        foreach ($rows as $row) {
            $line = $row['_line'];
            $recordId = $this->parseRecordId($label, $line, $row['record_id'] ?? '');
            if ($recordId === null && !$this->hasBusinessValues($row, $definition['fields'])) {
                continue;
            }

            $reference = trim((string) ($row['instance_ref'] ?? ''));
            if (!preg_match('/^(?:id:[1-9][0-9]*|novo-[A-Za-z0-9_-]{1,40})$/D', $reference)) {
                $this->rowError($label, $line, 'Informe uma Referência da instância válida.');
            }
            if (isset($instanceMaps[$service][$reference])) {
                $instanceId = (int) $instanceMaps[$service][$reference];
            } elseif (preg_match('/^id:([1-9][0-9]*)$/D', $reference, $matches) === 1) {
                $instanceId = (int) $matches[1];
                $parentQuery = $this->pdo->prepare(
                    'SELECT id FROM ' . $parentDefinition['table']
                    . ' WHERE id = :id AND company_id = :company_id'
                );
                $parentQuery->execute(['id' => $instanceId, 'company_id' => $companyId]);
                if (!$parentQuery->fetchColumn()) {
                    $this->rowError($label, $line, 'A instância indicada não pertence à empresa aberta.');
                }
                $instanceMaps[$service][$reference] = $instanceId;
            } else {
                $this->rowError($label, $line, 'A Referência da instância não corresponde a uma linha da aba de instâncias nem a uma instância existente.');
            }

            $data = $this->normaliseFields($label, $line, $row, $definition['fields'], false, $section);
            if ($recordId !== null) {
                if (isset($seenIds[$recordId])) {
                    $this->rowError($label, $line, 'ID do registro duplicado na planilha.');
                }
                $seenIds[$recordId] = true;
                $this->requireAction($service, 'edit', $label, $line);
                $this->updateRecord(
                    $definition['table'],
                    $recordId,
                    $definition['foreign_key'],
                    $instanceId,
                    $data,
                    $service,
                    $companyId,
                    $summary,
                    $definition['fields'],
                    $label,
                    $line
                );
                continue;
            }

            $identityFields = array_values(array_filter(
                $definition['identity'] ?? [],
                static fn (string $field): bool => isset($data[$field]) && trim((string) $data[$field]) !== ''
            ));
            if ($identityFields === []) {
                $this->rowError($label, $line, 'Preencha ao menos um campo de identificação ou informe o ID do registro.');
            }

            $identityDefinition = $definition;
            $identityDefinition['identity'] = $identityFields;
            $identityKey = $reference . '|' . hash('sha256', serialize([
                $identityFields,
                array_map(static fn (string $field): mixed => $data[$field] ?? null, $identityFields),
            ]));
            if (isset($seenIdentities[$identityKey])) {
                $this->rowError($label, $line, 'Registro duplicado na planilha pela chave natural.');
            }
            $seenIdentities[$identityKey] = true;

            $matches = $this->findByIdentity($identityDefinition, $instanceId, $data);
            if (count($matches) > 1) {
                $this->rowError($label, $line, 'A identificação informada corresponde a mais de um registro; informe o ID do registro.');
            }
            if (count($matches) === 1) {
                $this->requireAction($service, 'edit', $label, $line);
                $this->updateRecord(
                    $definition['table'],
                    (int) $matches[0]['id'],
                    $definition['foreign_key'],
                    $instanceId,
                    $data,
                    $service,
                    $companyId,
                    $summary,
                    $definition['fields'],
                    $label,
                    $line
                );
                continue;
            }

            $this->requireAction($service, 'add', $label, $line);
            $insertData = $this->normaliseFields($label, $line, $row, $definition['fields'], true, $section);
            $this->insertRecord(
                $definition['table'],
                $definition['foreign_key'],
                $instanceId,
                $insertData,
                $definition['fields'],
                $service,
                $companyId
            );
            $summary['created']++;
        }
    }

    private function hasBusinessValues(array $row, array $definitions): bool
    {
        foreach ($definitions as $field => $_definition) {
            if (trim((string) ($row[$field] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function applyNewvozRows(int $companyId, string $section, array $rows, array &$summary): void
    {
        $fields = CompanySpreadsheetSchema::newvozFields();
        $label = CompanySpreadsheetSchema::sectionLabels()[$section];
        $seenIds = [];
        $seenPhones = [];
        foreach ($rows as $row) {
            $line = $row['_line'];
            $recordId = $this->parseRecordId($label, $line, $row['record_id'] ?? '');
            $data = $this->normaliseFields($label, $line, $row, $fields, false, $section);
            if ($recordId !== null) {
                if (isset($seenIds[$recordId])) {
                    $this->rowError($label, $line, 'ID do registro duplicado na planilha.');
                }
                $seenIds[$recordId] = true;
            } else {
                $phoneKey = (string) ($data['phone_number'] ?? '');
                if ($phoneKey !== '' && isset($seenPhones[$phoneKey])) {
                    $this->rowError($label, $line, 'Número telefônico duplicado na planilha.');
                }
                if ($phoneKey !== '') {
                    $seenPhones[$phoneKey] = true;
                }
            }

            if ($recordId !== null) {
                $this->requireAction('newvoz', 'edit', $label, $line);
                $this->updateRecord(
                    'newvoz_lines',
                    $recordId,
                    'company_id',
                    $companyId,
                    $data,
                    'newvoz',
                    $companyId,
                    $summary,
                    $fields,
                    $label,
                    $line
                );
                continue;
            }

            if ((string) ($data['phone_number'] ?? '') === '') {
                $this->rowError($label, $line, 'Número telefônico é obrigatório para criar ou reconhecer uma linha.');
            }
            $matches = $this->findByIdentity([
                'table' => 'newvoz_lines',
                'foreign_key' => 'company_id',
                'identity' => ['phone_number'],
            ], $companyId, $data);
            if (count($matches) > 1) {
                $this->rowError($label, $line, 'Número telefônico identifica mais de um registro; informe o ID do registro.');
            }
            if (count($matches) === 1) {
                $this->requireAction('newvoz', 'edit', $label, $line);
                $this->updateRecord(
                    'newvoz_lines',
                    (int) $matches[0]['id'],
                    'company_id',
                    $companyId,
                    $data,
                    'newvoz',
                    $companyId,
                    $summary,
                    $fields,
                    $label,
                    $line
                );
                continue;
            }

            $this->requireAction('newvoz', 'add', $label, $line);
            $insertData = $this->normaliseFields($label, $line, $row, $fields, true, $section);
            $this->insertRecord('newvoz_lines', 'company_id', $companyId, $insertData, $fields, 'newvoz', $companyId);
            $summary['created']++;
        }
    }

    private function normaliseFields(string $label, int $line, array $row, array $definitions, bool $isInsert, string $sheetKey): array
    {
        $data = [];
        foreach ($definitions as $field => $definition) {
            $input = (string) ($row[$field] ?? '');
            $preserve = !empty($definition['preserve']);
            $isBlank = $preserve ? $input === '' : trim($input) === '';
            if ($isBlank) {
                if (!$isInsert) {
                    continue;
                }
                if (($definition['required'] ?? false) === true) {
                    $this->rowError($label, $line, 'campo obrigatório ausente: ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
                if (array_key_exists('default', $definition)) {
                    $data[$field] = $definition['default'];
                } else {
                    $data[$field] = null;
                }
                continue;
            }
            if (trim($input) === CompanySpreadsheetSchema::CLEAR_VALUE) {
                if ($isInsert || ($definition['required'] ?? false) === true || ($definition['nullable'] ?? true) === false) {
                    $this->rowError($label, $line, 'não é permitido limpar o campo obrigatório ou não anulável ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
                $data[$field] = null;
                continue;
            }
            $raw = $preserve ? $input : trim($input);
            $type = $definition['type'] ?? 'text';
            if ($type === 'date') {
                $raw = $this->normaliseDate($label, $line, CompanySpreadsheetSchema::fieldLabel($sheetKey, $field), $raw);
            } elseif ($type === 'time') {
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $raw) !== 1) {
                    $this->rowError($label, $line, 'horário inválido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '. Use HH:MM.');
                }
            } elseif ($type === 'email') {
                if (filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
                    $this->rowError($label, $line, 'e-mail inválido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
            } elseif ($type === 'ip') {
                if (filter_var($raw, FILTER_VALIDATE_IP) === false) {
                    $this->rowError($label, $line, 'endereço IPv4 ou IPv6 inválido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
            } elseif ($type === 'ip_or_url') {
                if (!$this->validIpOrUrl($raw)) {
                    $this->rowError($label, $line, 'informe um IP ou endereço HTTP/HTTPS válido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
            } elseif ($type === 'url') {
                if (preg_match('#^https?://[^\\s]+$#i', $raw) !== 1) {
                    $this->rowError($label, $line, 'informe um link iniciado por http:// ou https:// em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
            } elseif ($type === 'port') {
                $port = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
                if ($port === false) {
                    $this->rowError($label, $line, 'porta inválida em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '; use um número entre 1 e 65.535.');
                }
                $raw = (string) $port;
            } elseif ($type === 'integer') {
                $integer = filter_var($raw, FILTER_VALIDATE_INT);
                if ($integer === false || $integer < (int) ($definition['min'] ?? 0)) {
                    $this->rowError($label, $line, 'número inteiro inválido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
                $raw = $integer;
            } elseif ($type === 'boolean') {
                $flag = strtolower($raw);
                if (!in_array($flag, ['1', '0', 'sim', 'nao', 'não', 'true', 'false'], true)) {
                    $this->rowError($label, $line, 'valor booleano inválido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '; use 1/0 ou Sim/Não.');
                }
                $raw = in_array($flag, ['1', 'sim', 'true'], true) ? 1 : 0;
            } elseif ($type === 'select') {
                $options = $definition['options'] ?? [];
                if (!in_array($raw, $options, true)) {
                    $this->rowError($label, $line, 'valor não permitido em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '.');
                }
            } else {
                $max = (int) ($definition['max'] ?? 2000);
                if (isset($definition['min']) && strlen($raw) < (int) $definition['min']) {
                    $this->rowError($label, $line, 'campo ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . ' deve ter ao menos ' . (int) $definition['min'] . ' caracteres.');
                }
                if (strlen($raw) > $max) {
                    $this->rowError($label, $line, 'campo ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . ' excede ' . $max . ' bytes.');
                }
            }
            $data[$field] = $raw;
        }

        return $data;
    }

    private function validIpOrUrl(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $url = preg_match('#^https?://#i', $value) === 1 ? $value : 'https://' . $value;
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function normaliseDate(string $label, int $line, string $field, string $value): string
    {
        if (is_numeric($value) && (float) $value >= 1 && (float) $value <= 100000) {
            $days = (int) floor((float) $value);
            return (new DateTimeImmutable('1899-12-30'))->modify('+' . $days . ' days')->format('Y-m-d');
        }
        foreach (['!Y-m-d', '!d/m/Y', '!m/d/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            if ($date !== false) {
                $expected = str_replace('!', '', $format);
                if ($date->format($expected) === $value) {
                    return $date->format('Y-m-d');
                }
            }
        }
        $this->rowError($label, $line, 'data inválida em ' . CompanySpreadsheetSchema::fieldLabel($sheetKey, $field) . '. Use AAAA-MM-DD ou DD/MM/AAAA.');
    }

    private function parseRecordId(string $label, int $line, mixed $raw): ?int
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            $this->rowError($label, $line, 'ID do registro inválido.');
        }

        return (int) $id;
    }

    private function updateRecord(
        string $table,
        int $id,
        ?string $foreignKey,
        ?int $foreignId,
        array $data,
        string $module,
        int $companyId,
        array &$summary,
        array $fieldDefinitions,
        string $label,
        int $line
    ): void {
        $sql = 'SELECT * FROM ' . $table . ' WHERE id = :id';
        $parameters = ['id' => $id];
        if ($foreignKey !== null) {
            $sql .= ' AND ' . $foreignKey . ' = :foreign_id';
            $parameters['foreign_id'] = $foreignId;
        }
        if ($table === 'companies') {
            $parameters = ['id' => $id];
        }
        $find = $this->pdo->prepare($sql);
        $find->execute($parameters);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if (!is_array($existing) || ($table === 'companies' && (int) $existing['id'] !== $companyId)) {
            $this->rowError($label, $line, 'record_id #' . $id . ' não pertence à empresa ou instância indicada.');
        }
        $changed = [];
        foreach ($data as $field => $value) {
            if (!array_key_exists($field, $existing) || $field === 'id' || $field === $foreignKey) {
                continue;
            }
            if (($existing[$field] ?? null) !== $value) {
                $changed[$field] = $value;
            }
        }
        if ($changed === []) {
            $summary['unchanged']++;
            return;
        }
        $assignments = [];
        foreach (array_keys($changed) as $field) {
            $assignments[] = $field . ' = :' . $field;
        }
        $now = date('Y-m-d H:i:s');
        if (array_key_exists('updated_at', $existing)) {
            $assignments[] = 'updated_at = :updated_at';
            $changed['updated_at'] = $now;
        }
        if (array_key_exists('updated_by', $existing)) {
            $assignments[] = 'updated_by = :updated_by';
            $changed['updated_by'] = (int) (Auth::user()['id'] ?? 0) ?: null;
        }
        $update = $this->pdo->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $assignments) . ' WHERE id = :id');
        $update->execute($changed + ['id' => $id]);

        foreach (array_keys($data) as $field) {
            if (array_key_exists($field, $changed)) {
                Audit::record($this->pdo, 'alteracao', $table, $id, $field, $companyId);
            }
        }
        $summary['updated']++;
    }

    private function insertRecord(
        string $table,
        string $foreignKey,
        int $foreignId,
        array $data,
        array $fieldDefinitions,
        string $module,
        int $companyId
    ): int {
        $columns = array_keys($data);
        $columns[] = $foreignKey;
        $values = $data;
        $values[$foreignKey] = $foreignId;
        $now = date('Y-m-d H:i:s');
        $schemaColumns = $this->tableColumns($table);
        if (in_array('created_at', $schemaColumns, true)) {
            $columns[] = 'created_at';
            $values['created_at'] = $now;
        }
        if (in_array('updated_at', $schemaColumns, true)) {
            $columns[] = 'updated_at';
            $values['updated_at'] = $now;
        }
        if (in_array('created_by', $schemaColumns, true)) {
            $columns[] = 'created_by';
            $values['created_by'] = (int) (Auth::user()['id'] ?? 0) ?: null;
        }
        if (in_array('updated_by', $schemaColumns, true)) {
            $columns[] = 'updated_by';
            $values['updated_by'] = (int) (Auth::user()['id'] ?? 0) ?: null;
        }
        $quoted = implode(', ', $columns);
        $placeholders = implode(', ', array_map(static fn (string $column): string => ':' . $column, $columns));
        $insert = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . $quoted . ') VALUES (' . $placeholders . ')');
        $insert->execute($values);
        $id = (int) $this->pdo->lastInsertId();
        Audit::record($this->pdo, 'criacao', $table, $id, 'record', $companyId);

        return $id;
    }

    private function tableColumns(string $table): array
    {
        $statement = $this->pdo->query('PRAGMA table_info(' . $table . ')');

        return array_column($statement->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    private function hasCompleteIdentity(array $definition, array $data): bool
    {
        $identity = $definition['identity'] ?? [];
        if ($identity === []) {
            return false;
        }
        foreach ($identity as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Reconhece por qualquer identificador preenchido. O chamador rejeita
     * resultados ambíguos antes de atualizar ou criar um novo registro.
     */
    private function findByIdentity(array $definition, int $foreignId, array $data): array
    {
        $identity = $definition['identity'] ?? [];
        $providedIdentity = array_values(array_filter(
            $identity,
            static fn (string $field): bool => isset($data[$field]) && trim((string) $data[$field]) !== ''
        ));
        if ($providedIdentity === []) {
            return [];
        }
        $conditions = [];
        $parameters = [];
        foreach ($providedIdentity as $index => $field) {
            $parameter = 'identity_' . $index;
            $conditions[] = $field . ' IS :' . $parameter;
            $parameters[$parameter] = $data[$field];
        }
        $sql = 'SELECT id FROM ' . $definition['table'] . ' WHERE ' . $definition['foreign_key'] . ' = :foreign_id AND ('
            . implode(' OR ', $conditions) . ') ORDER BY id LIMIT 3';
        $parameters['foreign_id'] = $foreignId;
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function requireAction(string $module, string $action, string $label, int $line): void
    {
        if (!Auth::can($module, $action)) {
            $this->rowError($label, $line, 'operação exige permissão ' . $module . ':' . $action . '.');
        }
    }

    private function rowError(string $label, int $line, string $message): never
    {
        throw new RuntimeException('Aba "' . $label . '", linha ' . $line . ': ' . $message);
    }

    private function columnTypes(string $section): array
    {
        $columns = CompanySpreadsheetSchema::columns($section);
        $types = [];
        foreach (CompanySpreadsheetSchema::fieldDefinitions($section) as $field => $definition) {
            $types[$columns[$field]] = $definition['type'] ?? 'text';
        }
        foreach (['company_id', 'record_id'] as $metadataField) {
            if (isset($columns[$metadataField])) {
                $types[$columns[$metadataField]] = 'integer';
            }
        }

        return $types;
    }
}
