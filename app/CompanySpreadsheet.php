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
        $sheets = [];
        foreach (CompanySpreadsheetSchema::sectionLabels() as $section => $label) {
            $sheets[] = [
                'name' => $label,
                'headers' => CompanySpreadsheetSchema::headers($section),
                'rows' => $section === 'company' ? [['company_id' => $companyId]] : [],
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
            $module = CompanySpreadsheetSchema::sectionModules()[$section];
            if (!Auth::can($module, 'view')) {
                throw new RuntimeException('Você não tem permissão para exportar ' . CompanySpreadsheetSchema::sectionLabels()[$section] . '.');
            }

            $rows = match ($section) {
                'company' => [$this->companyExportRow($company)],
                'newsic', 'newbot' => $this->serviceExportRows($companyId, $section),
                'newvoz' => $this->newvozExportRows($companyId),
                default => [],
            };
            $sheets[] = [
                'name' => CompanySpreadsheetSchema::sectionLabels()[$section],
                'headers' => CompanySpreadsheetSchema::headers($section),
                'rows' => $rows,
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
        $labelToSection = [];
        foreach (CompanySpreadsheetSchema::sectionLabels() as $section => $label) {
            $labelToSection[$label] = $section;
        }
        foreach ($rawSheets as $name => $_rows) {
            if (!isset($labelToSection[$name])) {
                throw new RuntimeException('Aba não reconhecida: ' . $name . '. Use o modelo oficial baixado do NewDOC.');
            }
        }

        $prepared = [];
        foreach ($rawSheets as $sheetName => $grid) {
            $section = $labelToSection[$sheetName];
            $prepared[$section] = $this->prepareSheet($section, $grid);
        }
        foreach ($sections as $section) {
            $sheetName = CompanySpreadsheetSchema::sectionLabels()[$section];
            if (!array_key_exists($section, $prepared)) {
                throw new RuntimeException('Aba "' . $sheetName . '" ausente. Baixe e use o modelo oficial do sistema.');
            }
        }

        foreach ($prepared as $section => $rows) {
            if ($rows === []) {
                continue;
            }
            $module = CompanySpreadsheetSchema::sectionModules()[$section];
            if (!Auth::can($module, 'add') && !Auth::can($module, 'edit')) {
                throw new RuntimeException('Sem permissão para importar a seção ' . CompanySpreadsheetSchema::sectionLabels()[$section] . '.');
            }
        }

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Não é possível iniciar a importação dentro de outra transação.');
        }

        $this->pdo->beginTransaction();
        $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        try {
            $this->applyCompanyRows($companyId, $prepared['company'] ?? [], $summary);
            $instanceMaps = [];
            foreach (['newsic', 'newbot'] as $section) {
                if (!isset($prepared[$section])) {
                    continue;
                }
                $instanceMaps[$section] = $this->applyServiceRows($companyId, $section, $prepared[$section], $summary);
            }
            if (isset($prepared['newvoz'])) {
                $this->applyNewvozRows($companyId, $prepared['newvoz'], $summary);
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
            throw new RuntimeException('A seleção contém uma seção desconhecida.');
        }
        $selected = array_values(array_intersect($valid, $provided));
        if ($selected === []) {
            throw new RuntimeException('Selecione ao menos uma seção.');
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

    private function serviceExportRows(int $companyId, string $section): array
    {
        $rows = [];
        $definitions = CompanySpreadsheetSchema::recordDefinitions($section);
        $parent = $definitions['instance'];
        $fields = array_keys($parent['fields']);
        $query = $this->pdo->prepare(
            'SELECT id, ' . implode(', ', $fields) . ' FROM ' . $parent['table'] . ' WHERE company_id = :company_id ORDER BY id'
        );
        $query->execute(['company_id' => $companyId]);
        $instances = $query->fetchAll(PDO::FETCH_ASSOC);

        foreach ($instances as $instance) {
            $instanceId = (int) $instance['id'];
            $reference = 'id:' . $instanceId;
            $parentRow = ['record_type' => 'instance', 'instance_ref' => $reference, 'record_id' => $instanceId];
            foreach ($parent['fields'] as $field => $_definition) {
                $parentRow[$field] = $instance[$field] ?? null;
            }
            $rows[] = $parentRow;

            foreach ($definitions as $type => $definition) {
                if ($type === 'instance') {
                    continue;
                }
                $childFields = array_keys($definition['fields']);
                $childQuery = $this->pdo->prepare(
                    'SELECT id, ' . implode(', ', $childFields) . ' FROM ' . $definition['table']
                    . ' WHERE ' . $definition['foreign_key'] . ' = :instance_id ORDER BY id'
                );
                $childQuery->execute(['instance_id' => $instanceId]);
                foreach ($childQuery->fetchAll(PDO::FETCH_ASSOC) as $child) {
                    $childRow = ['record_type' => $type, 'instance_ref' => $reference, 'record_id' => (int) $child['id']];
                    foreach ($definition['fields'] as $field => $_fieldDefinition) {
                        $childRow[$field] = $child[$field] ?? null;
                    }
                    $rows[] = $childRow;
                }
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
        if (!isset($grid[1])) {
            throw new RuntimeException('Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section] . '": cabeçalho ausente.');
        }
        $headers = CompanySpreadsheetSchema::headers($section);
        $actualHeaders = [];
        foreach ($headers as $index => $expected) {
            $actual = trim((string) ($grid[1][$index + 1] ?? ''));
            $actualHeaders[] = $actual;
            if ($actual !== $expected) {
                throw new RuntimeException(
                    'Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section] . '", linha 1: '
                    . 'coluna ' . ($index + 1) . ' deveria ser "' . $expected . '". Use o modelo oficial.'
                );
            }
        }
        foreach ($grid[1] as $columnIndex => $value) {
            if ($columnIndex < 1 || $columnIndex > count($headers) || trim((string) $value) === '') {
                throw new RuntimeException('Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section] . '", linha 1: cabeçalho extra ou vazio.');
            }
        }
        if (count($grid[1]) !== count($headers)) {
            throw new RuntimeException('Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section] . '", linha 1: quantidade de colunas inesperada.');
        }

        $rows = [];
        foreach ($grid as $lineNumber => $cells) {
            if ($lineNumber === 1) {
                continue;
            }
            foreach ($cells as $columnIndex => $cellValue) {
                if ($columnIndex > count($headers) && trim((string) $cellValue) !== '') {
                    $this->rowError(CompanySpreadsheetSchema::sectionLabels()[$section], (int) $lineNumber, 'há dados além da última coluna do modelo oficial.');
                }
            }
            $record = [];
            $hasValue = false;
            foreach ($headers as $index => $header) {
                $value = trim((string) ($cells[$index + 1] ?? ''));
                if ($value !== '') {
                    $hasValue = true;
                }
                $record[$header] = $value;
            }
            if (!$hasValue) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS_PER_SECTION) {
                throw new RuntimeException('Aba "' . CompanySpreadsheetSchema::sectionLabels()[$section] . '": máximo de 5.000 linhas de dados.');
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
        if (!Auth::can('companies', 'edit')) {
            throw new RuntimeException('A importação de Informações cadastrais exige permissão de edição de empresas.');
        }
        if (count($rows) > 1) {
            throw new RuntimeException('Aba "Informações cadastrais": deve existir apenas uma linha de empresa.');
        }
        $row = $rows[0];
        $line = $row['_line'];
        if ((string) $row['company_id'] !== (string) $companyId) {
            $this->rowError('Informações cadastrais', $line, 'company_id não corresponde à empresa aberta.');
        }
        $data = $this->normaliseFields('Informações cadastrais', $line, $row, CompanySpreadsheetSchema::companyFields(), false);
        $this->updateRecord(
            'companies',
            $companyId,
            null,
            null,
            $data,
            'companies',
            $companyId,
            $summary,
            CompanySpreadsheetSchema::companyFields()
        );
    }

    private function applyServiceRows(int $companyId, string $section, array $rows, array &$summary): array
    {
        $definitions = CompanySpreadsheetSchema::recordDefinitions($section);
        $label = CompanySpreadsheetSchema::sectionLabels()[$section];
        $instances = [];
        $children = [];
        foreach ($rows as $row) {
            $type = (string) $row['record_type'];
            if (!isset($definitions[$type])) {
                $this->rowError($label, $row['_line'], 'record_type inválido.');
            }
            if ($type === 'instance') {
                $instances[] = $row;
            } else {
                $children[] = $row;
            }
        }

        $instanceMap = [];
        foreach ($instances as $row) {
            $line = $row['_line'];
            $reference = trim((string) $row['instance_ref']);
            if ($reference === '' || !preg_match('/^(?:id:[1-9][0-9]*|novo-[A-Za-z0-9_-]{1,40})$/D', $reference)) {
                $this->rowError($label, $line, 'instance_ref inválido; use id:ID para atualizar ou novo-CODIGO para criar.');
            }
            if (isset($instanceMap[$reference])) {
                $this->rowError($label, $line, 'instance_ref duplicado.');
            }
            $definition = $definitions['instance'];
            $data = $this->normaliseFields($label, $line, $row, $definition['fields'], trim((string) $row['record_id']) === '');
            $recordId = $this->parseRecordId($label, $line, $row['record_id']);
            if ($recordId !== null) {
                if (!str_starts_with($reference, 'id:') || substr($reference, 3) !== (string) $recordId) {
                    $this->rowError($label, $line, 'record_id e instance_ref não correspondem.');
                }
                $this->requireAction($section, 'edit', $label, $line);
                $this->updateRecord($definition['table'], $recordId, 'company_id', $companyId, $data, $section, $companyId, $summary, $definition['fields']);
                $instanceMap[$reference] = $recordId;
            } else {
                if (!str_starts_with($reference, 'novo-')) {
                    $this->rowError($label, $line, 'Uma nova instância precisa de instance_ref iniciado por novo-.');
                }
                $this->requireAction($section, 'add', $label, $line);
                $id = $this->insertRecord($definition['table'], 'company_id', $companyId, $data, $definition['fields'], $section, $companyId);
                $instanceMap[$reference] = $id;
                $summary['created']++;
            }
        }

        $seenChildIds = [];
        $seenChildIdentities = [];
        foreach ($children as $row) {
            $line = $row['_line'];
            $type = (string) $row['record_type'];
            $reference = trim((string) $row['instance_ref']);
            if (!isset($instanceMap[$reference])) {
                if (!preg_match('/^id:([1-9][0-9]*)$/D', $reference, $matches)) {
                    $this->rowError($label, $line, 'instance_ref não possui instância correspondente na planilha.');
                }
                $instanceId = (int) $matches[1];
                $parent = $this->pdo->prepare('SELECT id FROM ' . $definitions['instance']['table'] . ' WHERE id = :id AND company_id = :company_id');
                $parent->execute(['id' => $instanceId, 'company_id' => $companyId]);
                if (!$parent->fetchColumn()) {
                    $this->rowError($label, $line, 'A instância indicada não pertence à empresa aberta.');
                }
                $instanceMap[$reference] = $instanceId;
            }
            $instanceId = $instanceMap[$reference];
            $definition = $definitions[$type];
            $recordId = $this->parseRecordId($label, $line, $row['record_id']);
            if ($recordId === null) {
                $hasBusinessValue = false;
                foreach ($definition['fields'] as $field => $_fieldDefinition) {
                    if (trim((string) ($row[$field] ?? '')) !== '') {
                        $hasBusinessValue = true;
                        break;
                    }
                }
                if (!$hasBusinessValue) {
                    continue;
                }
            }
            $data = $this->normaliseFields($label, $line, $row, $definition['fields'], $recordId === null);
            if ($recordId !== null) {
                $duplicateKey = $type . '|' . $reference . '|id:' . $recordId;
                if (isset($seenChildIds[$duplicateKey])) {
                    $this->rowError($label, $line, 'record_id duplicado na planilha para o mesmo tipo e instância.');
                }
                $seenChildIds[$duplicateKey] = true;
            } elseif ($this->hasCompleteIdentity($definition, $data)) {
                $identityKey = $type . '|' . $reference . '|' . hash('sha256', serialize(array_map(
                    static fn (string $field): mixed => $data[$field] ?? null,
                    $definition['identity']
                )));
                if (isset($seenChildIdentities[$identityKey])) {
                    $this->rowError($label, $line, 'registro duplicado na planilha pela chave natural.');
                }
                $seenChildIdentities[$identityKey] = true;
            }
            if ($recordId !== null) {
                $this->requireAction($section, 'edit', $label, $line);
                $this->updateRecord($definition['table'], $recordId, $definition['foreign_key'], $instanceId, $data, $section, $companyId, $summary, $definition['fields']);
            } else {
                $this->requireAction($section, 'add', $label, $line);
                if ($definition['identity'] !== []) {
                    $matches = $this->findByIdentity($definition, $instanceId, $data);
                    if (count($matches) > 1) {
                        $this->rowError($label, $line, 'A chave natural identifica mais de um registro; informe record_id no modelo.');
                    }
                    if (count($matches) === 1) {
                        $this->requireAction($section, 'edit', $label, $line);
                        $this->updateRecord($definition['table'], (int) $matches[0]['id'], $definition['foreign_key'], $instanceId, $data, $section, $companyId, $summary, $definition['fields']);
                        continue;
                    }
                }
                $id = $this->insertRecord($definition['table'], $definition['foreign_key'], $instanceId, $data, $definition['fields'], $section, $companyId);
                $summary['created']++;
            }
        }

        return $instanceMap;
    }

    private function applyNewvozRows(int $companyId, array $rows, array &$summary): void
    {
        $fields = CompanySpreadsheetSchema::newvozFields();
        $seenIds = [];
        $seenPhones = [];
        foreach ($rows as $row) {
            $line = $row['_line'];
            $recordId = $this->parseRecordId('Newvoz', $line, $row['record_id']);
            $data = $this->normaliseFields('Newvoz', $line, $row, $fields, $recordId === null);
            if ($recordId !== null) {
                if (isset($seenIds[$recordId])) {
                    $this->rowError('Newvoz', $line, 'record_id duplicado na planilha.');
                }
                $seenIds[$recordId] = true;
            } else {
                $phoneKey = (string) ($data['phone_number'] ?? '');
                if ($phoneKey !== '' && isset($seenPhones[$phoneKey])) {
                    $this->rowError('Newvoz', $line, 'número telefônico duplicado na planilha.');
                }
                if ($phoneKey !== '') {
                    $seenPhones[$phoneKey] = true;
                }
            }
            if ($recordId !== null) {
                $this->requireAction('newvoz', 'edit', 'Newvoz', $line);
                $this->updateRecord('newvoz_lines', $recordId, 'company_id', $companyId, $data, 'newvoz', $companyId, $summary, $fields);
            } else {
                $this->requireAction('newvoz', 'add', 'Newvoz', $line);
                $matches = $this->findByIdentity([
                    'table' => 'newvoz_lines',
                    'foreign_key' => 'company_id',
                    'identity' => ['phone_number'],
                ], $companyId, $data);
                if (count($matches) > 1) {
                    $this->rowError('Newvoz', $line, 'Número telefônico identifica mais de um registro; informe record_id.');
                }
                if (count($matches) === 1) {
                    $this->requireAction('newvoz', 'edit', 'Newvoz', $line);
                    $this->updateRecord('newvoz_lines', (int) $matches[0]['id'], 'company_id', $companyId, $data, 'newvoz', $companyId, $summary, $fields);
                    continue;
                }
                $this->insertRecord('newvoz_lines', 'company_id', $companyId, $data, $fields, 'newvoz', $companyId);
                $summary['created']++;
            }
        }
    }

    private function normaliseFields(string $label, int $line, array $row, array $definitions, bool $isInsert): array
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
                    $this->rowError($label, $line, 'campo obrigatório ausente: ' . $field . '.');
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
                    $this->rowError($label, $line, 'não é permitido limpar o campo obrigatório ou não anulável ' . $field . '.');
                }
                $data[$field] = null;
                continue;
            }
            $raw = $preserve ? $input : trim($input);
            $type = $definition['type'] ?? 'text';
            if ($type === 'date') {
                $raw = $this->normaliseDate($label, $line, $field, $raw);
            } elseif ($type === 'time') {
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $raw) !== 1) {
                    $this->rowError($label, $line, 'data inválida em ' . $field . '. Use HH:MM.');
                }
            } elseif ($type === 'email') {
                if (filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
                    $this->rowError($label, $line, 'e-mail inválido em ' . $field . '.');
                }
            } elseif ($type === 'ip') {
                if (!$this->validIpOrCidr($raw)) {
                    $this->rowError($label, $line, 'endereço IP ou CIDR inválido em ' . $field . '.');
                }
            } elseif ($type === 'ip_or_url') {
                if (!$this->validIpOrUrl($raw)) {
                    $this->rowError($label, $line, 'informe um IP ou endereço HTTP/HTTPS válido em ' . $field . '.');
                }
            } elseif ($type === 'url') {
                if (preg_match('#^https?://[^\\s]+$#i', $raw) !== 1) {
                    $this->rowError($label, $line, 'informe um link iniciado por http:// ou https:// em ' . $field . '.');
                }
            } elseif ($type === 'port') {
                $port = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
                if ($port === false) {
                    $this->rowError($label, $line, 'porta inválida em ' . $field . '; use um número entre 1 e 65.535.');
                }
                $raw = (string) $port;
            } elseif ($type === 'integer') {
                $integer = filter_var($raw, FILTER_VALIDATE_INT);
                if ($integer === false || $integer < (int) ($definition['min'] ?? 0)) {
                    $this->rowError($label, $line, 'número inteiro inválido em ' . $field . '.');
                }
                $raw = $integer;
            } elseif ($type === 'boolean') {
                $flag = strtolower($raw);
                if (!in_array($flag, ['1', '0', 'sim', 'nao', 'não', 'true', 'false'], true)) {
                    $this->rowError($label, $line, 'valor booleano inválido em ' . $field . '; use 1/0 ou Sim/Não.');
                }
                $raw = in_array($flag, ['1', 'sim', 'true'], true) ? 1 : 0;
            } elseif ($type === 'select') {
                $options = $definition['options'] ?? [];
                if (!in_array($raw, $options, true)) {
                    $this->rowError($label, $line, 'valor não permitido em ' . $field . '.');
                }
            } else {
                $max = (int) ($definition['max'] ?? 2000);
                if (isset($definition['min']) && strlen($raw) < (int) $definition['min']) {
                    $this->rowError($label, $line, 'campo ' . $field . ' deve ter ao menos ' . (int) $definition['min'] . ' caracteres.');
                }
                if (strlen($raw) > $max) {
                    $this->rowError($label, $line, 'campo ' . $field . ' excede ' . $max . ' bytes.');
                }
            }
            $data[$field] = $raw;
        }

        return $data;
    }

    private function validIpOrUrl(string $value): bool
    {
        if ($this->validIpOrCidr($value)) {
            return true;
        }
        $url = preg_match('#^https?://#i', $value) === 1 ? $value : 'https://' . $value;
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function validIpOrCidr(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (preg_match('/^(.+)\\/([0-9]{1,3})$/D', $value, $matches) !== 1) {
            return false;
        }
        $address = $matches[1];
        $prefix = (int) $matches[2];
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefix >= 0 && $prefix <= 32;
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefix >= 0 && $prefix <= 128;
        }

        return false;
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
        $this->rowError($label, $line, 'data inválida em ' . $field . '. Use AAAA-MM-DD ou DD/MM/AAAA.');
    }

    private function parseRecordId(string $label, int $line, mixed $raw): ?int
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            $this->rowError($label, $line, 'record_id inválido.');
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
        array $fieldDefinitions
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
            throw new RuntimeException('Registro #' . $id . ' não pertence à empresa aberta.');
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

    private function findByIdentity(array $definition, int $foreignId, array $data): array
    {
        $identity = $definition['identity'] ?? [];
        if (!$this->hasCompleteIdentity($definition, $data)) {
            return [];
        }
        $conditions = [];
        $parameters = [];
        foreach ($identity as $field) {
            $conditions[] = $field . ' IS :' . $field;
            $parameters[$field] = $data[$field] ?? null;
        }
        $sql = 'SELECT id FROM ' . $definition['table'] . ' WHERE ' . $definition['foreign_key'] . ' = :foreign_id AND '
            . implode(' AND ', $conditions) . ' ORDER BY id LIMIT 3';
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
        if ($section === 'company') {
            $definitions = CompanySpreadsheetSchema::companyFields();
        } elseif ($section === 'newvoz') {
            $definitions = CompanySpreadsheetSchema::newvozFields();
        } else {
            $definitions = [];
            foreach (CompanySpreadsheetSchema::recordDefinitions($section) as $record) {
                foreach ($record['fields'] as $field => $definition) {
                    $definitions[$field] ??= $definition;
                }
            }
        }
        $types = [];
        foreach ($definitions as $field => $definition) {
            $types[$field] = $definition['type'] ?? 'text';
        }
        $types += array_fill_keys(CompanySpreadsheetSchema::numberColumns($section), 'integer');

        return $types;
    }
}
