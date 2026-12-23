<?php

declare(strict_types=1);

namespace NewDoc;

use Throwable;

/**
 * Planeja (simula) a importação de empresas a partir de planilhas, sem gravar nada.
 *
 * Regras desta versão:
 *  - o nome da empresa vem do TÍTULO dentro da planilha (célula rotulada "Título", "Nome da empresa" ou a
 *    primeira célula); o nome do arquivo é só plano B, sempre com aviso, e para identificar o agrupador;
 *  - planilhas com o mesmo título interno são agrupadas em uma empresa candidata; o nome do arquivo
 *    nunca decide esse agrupamento e continua apenas como plano B;
 *  - igualdade ou semelhança com empresas já cadastradas gera aviso, nunca bloqueio nem sobrescrita;
 *  - só .xls é ignorado; campos ausentes ficam nulos e o status de contrato padrão é "inexistente".
 *
 * Também reconhece listas de clientes tabulares (colunas Empresa, Razão Social, CNPJ...): uma empresa por linha.
 *
 * Nenhum valor de célula além de título, nome, CNPJ, e-mail, telefone e endereço de cadastro é lido; células de
 * senhas, tokens, logins e IPs nunca são usadas, copiadas ou exibidas.
 */
final class CompanyImportPlanner
{
    public const LEVELS = ['completo', 'grupo', 'ultimo'];
    public const DETECTION_ROWS = 40;
    public const TABLE_ROWS = 20000;
    public const DEFAULT_CONTRACT_STATUS = 'inexistente';

    private const SYSTEM = '/^(newsic|new\s?bot|newbot\+ia|newvoz)\b/iu';
    private const DOCUMENT = '/^(documenta|informa|infomra|infom|rela[cç]|modelo|ramais|lista|usu[aá]rios|contatos|controle|quantitativo|dados\b|planilha|[aá]rvore|mapeamento|direcionamentos|ips\b|roteamento|troncos|hor[aá]rios|registro|bloco|c[oó]pia)/iu';
    private const PLACEHOLDER = '/nome da empresa aqui|^os marcados|^informa|^documenta|^gest[aã]o|^painel|^cadastro|^url\b|^id\b|^ramal|^faixa|^range|^rela[cç]/iu';
    private const SECRET_HEADER = '/senha|password|passwd|token|secret|chave|login|usuario|ramal|\bip\b/u';
    private const TITLE_LABEL = '/^\W*t[ií]tulo\b/iu';
    private const COMPANY_LABEL = '/^\W*nome\s+(da\s+)?empresa\b/iu';
    private const GENERIC_TITLES = ['empresa', 'nome', 'cliente', 'razao social', 'nome empresa', 'nome da empresa', 'titulo', 'cnpj', 'telefone', 'email', 'ramal', 'usuario', 'senha', 'login', 'setor', 'departamento', 'tipo', 'status', 'ip', 'contato', 'responsavel', 'descricao', 'observacoes'];
    private const STOP_WORDS = ['de', 'da', 'do', 'dos', 'das', 'e', 'ltda', 'the'];

    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ];

    private const FIELD_HEADERS = [
        'name' => ['empresa', 'nome empresa', 'nome da empresa', 'razao social', 'cliente', 'nome cliente', 'nome do cliente', 'razao', 'denominacao social'],
        'weak_name' => ['nome'],
        'trade_name' => ['nome fantasia', 'fantasia'],
        'cnpj' => ['cnpj', 'cnpj cpf', 'cpf cnpj', 'documento', 'cnpj cpf cliente'],
        'responsible_name' => ['responsavel', 'nome responsavel', 'nome do responsavel', 'contato', 'nome contato'],
        'responsible_phone' => ['telefone', 'telefone responsavel', 'celular', 'fone', 'whatsapp', 'tel', 'telefone contato'],
        'email' => ['email', 'e mail', 'email responsavel'],
        'address' => ['endereco', 'logradouro', 'endereco completo'],
    ];

    /** @var list<string> */
    private readonly array $groupers;

    /**
     * @param list<array{id:int|string,name:string,cnpj:?string}> $existingCompanies
     * @param list<string> $groupers pastas de agrupamento (não são empresas), usadas só ao ler o nome do arquivo
     */
    public function __construct(
        private readonly array $existingCompanies = [],
        private readonly string $level = 'completo',
        array $groupers = [],
        private readonly bool $mergeSameName = true,
    ) {
        $this->groupers = array_values(array_filter(array_map(static fn (string $value): string => self::normalizeName($value), $groupers), static fn (string $value): bool => $value !== ''));
    }

    /** @return list<string> */
    public static function scan(string $directory, bool $recursive): array
    {
        $files = [];
        $flags = \FilesystemIterator::SKIP_DOTS;
        $iterator = $recursive
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, $flags))
            : new \FilesystemIterator($directory, $flags);
        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            if (in_array(strtolower($item->getExtension()), ['csv', 'txt', 'xlsx', 'xlsm', 'xls', 'ods'], true)) {
                $files[] = $item->getPathname();
            }
        }
        sort($files, SORT_NATURAL | SORT_FLAG_CASE);

        return $files;
    }

    public static function normalizeName(string $name): string
    {
        $name = strtr(mb_strtolower($name, 'UTF-8'), self::ACCENTS);
        $name = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $name));
        $name = (string) preg_replace('/\s+(ltda|me|epp|eireli|mei|sa|s a)$/', '', $name);

        return $name;
    }

    public static function cnpjDigits(?string $value): string
    {
        return (string) preg_replace('/\D+/', '', (string) $value);
    }

    public static function documentIsValid(string $digits): bool
    {
        if (strlen($digits) === 14) {
            if (preg_match('/^(\d)\1{13}$/', $digits) === 1) {
                return false;
            }
            foreach ([12, 13] as $length) {
                $sum = 0;
                $weight = $length - 7;
                for ($i = 0; $i < $length; $i++) {
                    $sum += (int) $digits[$i] * $weight;
                    $weight = $weight - 1 < 2 ? 9 : $weight - 1;
                }
                $check = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
                if ((int) $digits[$length] !== $check) {
                    return false;
                }
            }

            return true;
        }
        if (strlen($digits) === 11) {
            if (preg_match('/^(\d)\1{10}$/', $digits) === 1) {
                return false;
            }
            foreach ([9, 10] as $length) {
                $sum = 0;
                for ($i = 0; $i < $length; $i++) {
                    $sum += (int) $digits[$i] * ($length + 1 - $i);
                }
                if ((int) $digits[$length] !== (($sum * 10) % 11) % 10) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param list<string> $files
     * @return array{files:list<array<string,mixed>>,candidates:list<array<string,mixed>>,summary:array<string,int>}
     */
    public function plan(array $files): array
    {
        $fileReports = [];
        $entries = [];
        foreach ($files as $path) {
            $report = $this->analyseFile($path);
            $fileReports[] = [
                'file' => basename($path),
                'status' => $report['status'],
                'mode' => $report['mode'],
                'reason' => $report['reason'],
                'companies' => count($report['candidates']),
            ];
            foreach ($report['candidates'] as $candidate) {
                $candidate['file'] = basename($path);
                $candidate['files'] = [basename($path)];
                $candidate['sources'] = [[
                    'file' => basename($path),
                    'service' => self::serviceFromFilename(basename($path)),
                ]];
                $key = $this->exactTitleKey($candidate);
                if (!$this->mergeSameName || $key === null) {
                    $entries[] = $candidate;
                    continue;
                }
                if (!isset($entries[$key])) {
                    $entries[$key] = $candidate;
                    continue;
                }
                $entries[$key]['files'][] = basename($path);
                $entries[$key]['sources'][] = [
                    'file' => basename($path),
                    'service' => self::serviceFromFilename(basename($path)),
                ];
                foreach (['trade_name', 'cnpj', 'responsible_name', 'responsible_phone', 'email', 'address'] as $field) {
                    if (($entries[$key][$field] ?? null) === null && ($candidate[$field] ?? null) !== null) {
                        $entries[$key][$field] = $candidate[$field];
                    }
                }
                $entries[$key]['warnings'] = array_values(array_unique(array_merge($entries[$key]['warnings'], $candidate['warnings'])));
            }
        }

        $candidates = [];
        foreach ($entries as $candidate) {
            $candidates[] = $this->classify($candidate);
        }
        usort($candidates, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']) ?: strcmp((string) $a['file'], (string) $b['file']));

        $counts = [];
        foreach ($candidates as $candidate) {
            if ($candidate['classification'] !== 'invalida') {
                $key = self::normalizeName((string) $candidate['name']);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        foreach ($candidates as $index => $candidate) {
            $key = self::normalizeName((string) $candidate['name']);
            if ($candidate['classification'] !== 'invalida' && ($counts[$key] ?? 0) > 1) {
                $candidates[$index]['repeated'] = true;
                $candidates[$index]['warnings'][] = 'mesmo nome de ' . ($counts[$key] - 1) . ' outro(s) cadastro(s) desta importação: títulos não foram agrupados porque não são idênticos ou vieram do nome do arquivo';
            }
        }

        $summary = [
            'arquivos' => count($files), 'usados' => 0, 'ignorados' => 0, 'erros' => 0,
            'planejados' => 0, 'novas' => 0, 'duplicadas' => 0, 'parecidas' => 0, 'invalidas' => 0,
            'do_titulo' => 0, 'do_arquivo' => 0, 'repetidas' => 0, 'sem_cnpj' => 0, 'cnpj_invalido' => 0,
            'fontes' => 0, 'fontes_newsic' => 0, 'fontes_newbot' => 0, 'fontes_newvoz' => 0, 'fontes_desconhecidas' => 0,
        ];
        foreach ($fileReports as $report) {
            $summary[['ok' => 'usados', 'ignorado' => 'ignorados', 'erro' => 'erros'][$report['status']]]++;
        }
        foreach ($candidates as $candidate) {
            $summary[['nova' => 'novas', 'duplicada' => 'duplicadas', 'parecida' => 'parecidas', 'invalida' => 'invalidas'][$candidate['classification']]]++;
            if ($candidate['classification'] === 'invalida') {
                continue;
            }
            $summary['planejados']++;
            $summary[($candidate['title_source'] ?? '') === 'nome do arquivo (fallback)' ? 'do_arquivo' : 'do_titulo']++;
            $summary['repetidas'] += ($candidate['repeated'] ?? false) ? 1 : 0;
            $summary['sem_cnpj'] += ($candidate['cnpj'] ?? null) === null ? 1 : 0;
            $summary['cnpj_invalido'] += in_array('CNPJ/CPF com dígitos verificadores inválidos', $candidate['warnings'], true) ? 1 : 0;
            foreach ($candidate['sources'] as $source) {
                $summary['fontes']++;
                $summary['fontes_' . $source['service']]++;
            }
        }

        return ['files' => $fileReports, 'candidates' => $candidates, 'summary' => $summary];
    }

    /** @param array<string,mixed> $candidate */
    private function exactTitleKey(array $candidate): ?string
    {
        if (($candidate['title_source'] ?? '') === 'nome do arquivo (fallback)' || ($candidate['name'] ?? null) === null) {
            return null;
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $candidate['name']) ?? (string) $candidate['name']);
    }

    private static function serviceFromFilename(string $filename): string
    {
        $name = self::normalizeName(pathinfo($filename, PATHINFO_FILENAME));
        if (preg_match('/\bnewsic\b/u', $name) === 1) {
            return 'newsic';
        }
        if (preg_match('/\bnewbot\b|\bnew bot\b/u', $name) === 1) {
            return 'newbot';
        }
        if (preg_match('/\bnewvoz\b|\bnew voz\b/u', $name) === 1) {
            return 'newvoz';
        }

        return 'desconhecidas';
    }

    /** @return array{status:string,mode:string,reason:string,candidates:list<array<string,mixed>>} */
    private function analyseFile(string $path): array
    {
        $base = pathinfo($path, PATHINFO_FILENAME);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $none = static fn (string $status, string $mode, string $reason): array => ['status' => $status, 'mode' => $mode, 'reason' => $reason, 'candidates' => []];

        if (str_starts_with($base, '~$')) {
            return $none('ignorado', '-', 'arquivo temporário do Office (não é uma planilha)');
        }
        if ($extension === 'xls') {
            return $none('ignorado', '-', 'formato .xls ignorado por decisão: salve como .xlsx para importar');
        }
        if ($extension === 'ods') {
            return $none('ignorado', '-', 'formato .ods não suportado: salve como .xlsx ou .csv');
        }

        try {
            $sheet = SpreadsheetReader::read($path, self::DETECTION_ROWS);
            $table = $this->detectTable($sheet['rows']);
            if ($table !== null) {
                $full = SpreadsheetReader::read($path, self::TABLE_ROWS);

                return ['status' => 'ok', 'mode' => 'lista de clientes', 'reason' => '', 'candidates' => $this->candidatesFromTable($full['rows'], $this->detectTable($full['rows']) ?? $table)];
            }
            $candidate = $this->candidateFromDocument($base, $sheet['rows']);
            if ($candidate === null) {
                return $none('ignorado', 'documentação', 'sem título válido na planilha e o nome do arquivo não identifica a empresa');
            }

            return ['status' => 'ok', 'mode' => 'documentação', 'reason' => '', 'candidates' => [$candidate]];
        } catch (Throwable $exception) {
            return $none('erro', '-', 'falha de leitura: ' . $exception->getMessage());
        }
    }

    /** @param array<int,list<string>> $rows */
    private function detectTable(array $rows): ?array
    {
        // Documentação técnica tem rótulos de senha, login, ramal, IP ou chave: nunca é lista de clientes.
        foreach (array_slice($rows, 0, self::DETECTION_ROWS, true) as $cells) {
            foreach ($cells as $cell) {
                if (preg_match(self::SECRET_HEADER, self::normalizeName($cell)) === 1) {
                    return null;
                }
            }
        }
        $checked = 0;
        foreach ($rows as $number => $cells) {
            if (++$checked > 12) {
                break;
            }
            $map = [];
            $secret = false;
            foreach ($cells as $index => $cell) {
                $normalized = self::normalizeName($cell);
                if ($normalized === '') {
                    continue;
                }
                if (preg_match(self::SECRET_HEADER, $normalized) === 1) {
                    $secret = true;
                }
                foreach (self::FIELD_HEADERS as $field => $synonyms) {
                    if (in_array($normalized, $synonyms, true) && !isset($map[$field])) {
                        $map[$field] = $index;
                    }
                }
            }
            if ($secret) {
                continue;
            }
            $hasStrongName = isset($map['name']) || isset($map['trade_name']);
            $hasWeakName = isset($map['weak_name']) && isset($map['cnpj']);
            if (($hasStrongName || $hasWeakName) && count($map) >= 2) {
                if (!isset($map['name']) && isset($map['weak_name'])) {
                    $map['name'] = $map['weak_name'];
                }
                if (!isset($map['name']) && isset($map['trade_name'])) {
                    $map['name'] = $map['trade_name'];
                }
                unset($map['weak_name']);

                return ['header_row' => $number, 'columns' => $map];
            }
        }

        return null;
    }

    /**
     * @param array<int,list<string>> $rows
     * @param array{header_row:int,columns:array<string,int>} $table
     * @return list<array<string,mixed>>
     */
    private function candidatesFromTable(array $rows, array $table): array
    {
        $candidates = [];
        foreach ($rows as $number => $cells) {
            if ($number <= $table['header_row']) {
                continue;
            }
            $data = [];
            foreach ($table['columns'] as $field => $index) {
                $value = trim((string) ($cells[$index] ?? ''));
                $data[$field] = $value === '' ? null : $value;
            }
            $name = ($data['name'] ?? null) === null ? null : (string) $data['name'];
            $candidate = $this->candidate($name, $data, 'linha ' . $number, 'alta', $name === null ? ['linha ' . $number . ': sem nome da empresa'] : []);
            $candidate['title_source'] = 'coluna da lista de clientes';
            $candidate['title_cell'] = 'linha ' . $number;
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /** @param array<int,list<string>> $rows */
    private function candidateFromDocument(string $base, array $rows): ?array
    {
        $hint = $this->filenameCompany($base);
        $warnings = [];
        $title = null;
        $found = $this->findTitle($rows);
        if ($found !== null) {
            $clean = self::plausibleTitle($found['text']);
            if ($clean !== null) {
                $title = ['text' => $clean, 'source' => $found['source'], 'cell' => $found['cell']];
            } else {
                $warnings[] = 'título da planilha ausente, genérico ou inválido (célula ' . $found['cell'] . ')';
            }
        }
        if ($title === null && ($hint === null || $hint['name'] === null)) {
            return null;
        }

        if ($title !== null) {
            $name = $title['text'];
            $source = $title['source'] . ' (célula ' . $title['cell'] . ')';
            $cell = $title['cell'];
            $confidence = 'alta';
            if ($hint !== null && $hint['name'] !== null && !self::sharesWord($name, (string) $hint['name'])) {
                $warnings[] = 'título sem relação com o nome do arquivo ("' . $hint['name'] . '"): confira a célula ' . $cell;
                $confidence = 'média';
            }
        } else {
            $name = (string) $hint['name'];
            $source = 'nome do arquivo (fallback)';
            $cell = '';
            $confidence = 'baixa';
            $warnings[] = 'sem título válido na planilha: nome obtido do nome do arquivo (fallback)';
            if ($hint['parts'] > 1) {
                $warnings[] = 'nome do arquivo com grupo/unidade: confirme o nível desejado';
            }
        }

        $candidate = $this->candidate($name, ['cnpj' => $this->labeledDocument($rows)], $cell !== '' ? $cell : 'arquivo', $confidence, $warnings);
        $candidate['group'] = $hint['group'] ?? null;
        $candidate['title_source'] = $title !== null ? $title['source'] : 'nome do arquivo (fallback)';
        $candidate['title_cell'] = $cell;
        $candidate['file_hint'] = $hint['name'] ?? null;

        return $candidate;
    }

    /** @return array{name:?string,group:string,parts:int}|null */
    private function filenameCompany(string $base): ?array
    {
        $company = [];
        $unit = null;
        foreach (self::splitTokens($base) as $position => $token) {
            $token = trim($token);
            if ($token === '' || $token === '-') {
                continue;
            }
            if ($position > 0 && (preg_match(self::SYSTEM, $token) === 1 || preg_match(self::DOCUMENT, $token) === 1 || preg_match('/^\d{4}[.\-\/]\d{2}/', $token) === 1)) {
                break;
            }
            if ($position === 0 && preg_match(self::SYSTEM, $token) === 1) {
                return null;
            }
            if (preg_match('/^\((.+)\)$/u', $token, $match) === 1) {
                $unit = trim($match[1]);
                continue;
            }
            if (str_starts_with($token, '(')) {
                break;
            }
            $company = self::mergeToken($company, $token);
        }
        if ($unit !== null && $company !== []) {
            $company = self::mergeToken($company, $unit);
        }
        if ($company === [] || preg_match(self::DOCUMENT, $company[0]) === 1) {
            return null;
        }
        $group = $company[0];
        if (in_array(self::normalizeName($company[0]), $this->groupers, true)) {
            array_shift($company);
        }
        if ($company === []) {
            return ['name' => null, 'group' => $group, 'parts' => 0];
        }
        $name = match ($this->level) {
            'grupo' => $company[0],
            'ultimo' => $company[count($company) - 1],
            default => implode(' - ', $company),
        };

        return ['name' => $name, 'group' => $group, 'parts' => count($company)];
    }

    /** @return list<string> separa o nome do arquivo em níveis " - ", sem quebrar o que está entre parênteses */
    private static function splitTokens(string $base): array
    {
        $base = preg_replace('/(?:\s+-)+\s+/u', ' - ', trim($base)) ?? $base;
        $tokens = [];
        $depth = 0;
        $current = '';
        $length = strlen($base);
        for ($i = 0; $i < $length; $i++) {
            $char = $base[$i];
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')' && $depth > 0) {
                $depth--;
            }
            if ($depth === 0 && substr($base, $i, 3) === ' - ') {
                $tokens[] = $current;
                $current = '';
                $i += 2;
                continue;
            }
            $current .= $char;
        }
        $tokens[] = $current;

        return $tokens;
    }

    /**
     * Junta um nível de pasta ao nome, descartando repetições (ex.: "MVC - MVC - ARACRUZ").
     *
     * @param list<string> $company
     * @return list<string>
     */
    private static function mergeToken(array $company, string $token): array
    {
        $normalized = self::normalizeName($token);
        if ($normalized === '') {
            return $company;
        }
        foreach ($company as $existing) {
            if ($normalized === self::normalizeName($existing)) {
                return $company;
            }
        }
        if ($company !== []) {
            $first = self::normalizeName($company[0]);
            if ($first !== '' && str_starts_with($normalized . ' ', $first . ' ')) {
                $known = [];
                foreach ($company as $existing) {
                    foreach (explode(' ', self::normalizeName($existing)) as $word) {
                        $known[$word] = true;
                    }
                }
                $remainder = [];
                foreach (array_slice(preg_split('/[\s\-]+/u', trim($token), -1, PREG_SPLIT_NO_EMPTY) ?: [], count(explode(' ', $first))) as $word) {
                    if (!isset($known[self::normalizeName($word)])) {
                        $remainder[] = $word;
                    }
                }
                if ($remainder !== [] && count($remainder) <= 4) {
                    $company[] = implode(' ', $remainder);
                }

                return $company;
            }
            if (strlen($normalized) >= 4 && str_contains($first, $normalized)) {
                return $company;
            }
        }
        $company[] = $token;

        return $company;
    }

    /**
     * Procura o título da empresa: rótulo "Título" (valor ao lado ou abaixo), rótulo "Nome da empresa" (valor abaixo)
     * ou, na falta de rótulos, a primeira célula da primeira linha.
     *
     * @param array<int,list<string>> $rows
     * @return array{text:string,source:string,cell:string}|null
     */
    private function findTitle(array $rows): ?array
    {
        $limited = array_slice($rows, 0, 14, true);
        foreach ($limited as $number => $cells) {
            foreach ($cells as $index => $cell) {
                if (preg_match(self::TITLE_LABEL, $cell) === 1) {
                    $value = $this->valueNear($rows, (int) $number, (int) $index, true);
                    if ($value !== null) {
                        return ['text' => $value[0], 'source' => 'título', 'cell' => $value[1]];
                    }
                }
                if (preg_match(self::COMPANY_LABEL, $cell) === 1) {
                    $value = $this->valueNear($rows, (int) $number, (int) $index, false);
                    if ($value !== null) {
                        return ['text' => $value[0], 'source' => 'nome da empresa', 'cell' => $value[1]];
                    }
                }
            }
        }
        foreach ($limited as $number => $cells) {
            foreach ($cells as $index => $cell) {
                if ($cell !== '') {
                    return ['text' => $cell, 'source' => 'primeira célula', 'cell' => self::cellAddress((int) $index, (int) $number)];
                }
            }
            break;
        }

        return null;
    }

    /**
     * @param array<int,list<string>> $rows
     * @return array{0:string,1:string}|null
     */
    private function valueNear(array $rows, int $number, int $index, bool $rightFirst): ?array
    {
        $cells = $rows[$number];
        if ($rightFirst) {
            for ($i = $index + 1; $i < count($cells); $i++) {
                if ($cells[$i] !== '') {
                    return [$cells[$i], self::cellAddress($i, $number)];
                }
            }
        }
        $numbers = array_keys($rows);
        $position = array_search($number, $numbers, true);
        if ($position !== false && isset($numbers[$position + 1])) {
            $nextNumber = (int) $numbers[$position + 1];
            $next = $rows[$nextNumber];
            if (($next[$index] ?? '') !== '') {
                return [$next[$index], self::cellAddress($index, $nextNumber)];
            }
            foreach ($next as $i => $cell) {
                if ($cell !== '') {
                    return [$cell, self::cellAddress((int) $i, $nextNumber)];
                }
            }
        }

        return null;
    }

    private static function cellAddress(int $index, int $row): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
            $n = intdiv($n - 1, 26);
        }

        return $letters . $row;
    }

    /** Valida o título: descarta textos genéricos, modelos, IPs, e-mails, URLs e valores que parecem senhas. */
    private static function plausibleTitle(string $value): ?string
    {
        $value = trim($value);
        if (strlen($value) < 2 || strlen($value) > 200 || preg_match('/\p{L}{2}/u', $value) !== 1) {
            return null;
        }
        if (preg_match(self::PLACEHOLDER, $value) === 1 || preg_match(self::SYSTEM, $value) === 1 || preg_match(self::DOCUMENT, $value) === 1) {
            return null;
        }
        if (in_array(self::normalizeName($value), self::GENERIC_TITLES, true)) {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_IP) !== false || str_contains($value, '@') || preg_match('~^https?://~i', $value) === 1) {
            return null;
        }
        if (preg_match('/^\S+$/u', $value) === 1 && preg_match('/\d/', $value) === 1 && preg_match('/[^\p{L}\d.\-_&()\/]/u', $value) === 1) {
            return null;
        }

        return (string) preg_replace('/\s+/u', ' ', $value);
    }

    private static function sharesWord(string $a, string $b): bool
    {
        $words = static function (string $text): array {
            return array_values(array_filter(
                explode(' ', self::normalizeName($text)),
                static fn (string $word): bool => strlen($word) >= 3 && !in_array($word, self::STOP_WORDS, true)
            ));
        };

        return array_intersect($words($a), $words($b)) !== [];
    }

    /** @param array<int,list<string>> $rows */
    private function labeledDocument(array $rows): ?string
    {
        $rowList = array_values($rows);
        foreach ($rowList as $rowIndex => $cells) {
            foreach ($cells as $index => $cell) {
                if (preg_match('/\bcnpj\b/iu', $cell) !== 1) {
                    continue;
                }
                $options = [$cell];
                foreach (array_slice($cells, $index + 1) as $next) {
                    if ($next !== '') {
                        $options[] = $next;
                        break;
                    }
                }
                $options[] = (string) ($rowList[$rowIndex + 1][$index] ?? '');
                foreach ($options as $option) {
                    $digits = self::cnpjDigits($option);
                    if (strlen($digits) === 14 || strlen($digits) === 11) {
                        return $option;
                    }
                }
            }
        }

        return null;
    }

    /** @param array<string,mixed> $data @param list<string> $warnings */
    private function candidate(?string $name, array $data, string $origin, string $confidence, array $warnings): array
    {
        $email = null;
        if (($data['email'] ?? null) !== null) {
            $email = Validator::email((string) $data['email']);
            if ($email === null) {
                $warnings[] = 'e-mail inválido ignorado';
            }
        }
        $cnpj = null;
        if (($data['cnpj'] ?? null) !== null) {
            $cnpj = trim((string) $data['cnpj']);
            $digits = self::cnpjDigits($cnpj);
            if (!self::documentIsValid($digits)) {
                $warnings[] = 'CNPJ/CPF com dígitos verificadores inválidos';
            }
            if (strlen($cnpj) > 30) {
                $cnpj = null;
                $warnings[] = 'CNPJ/CPF maior que 30 caracteres ignorado';
            }
        }

        return [
            'name' => $name === null ? null : trim(preg_replace('/\s+/u', ' ', $name) ?? $name),
            'trade_name' => Validator::text($data['trade_name'] ?? null, 200),
            'cnpj' => $cnpj,
            'responsible_name' => Validator::text($data['responsible_name'] ?? null, 160),
            'responsible_phone' => Validator::text($data['responsible_phone'] ?? null, 40),
            'email' => $email,
            'address' => Validator::text($data['address'] ?? null, 500),
            'contract_status' => self::DEFAULT_CONTRACT_STATUS,
            'origin' => $origin,
            'confidence' => $confidence,
            'warnings' => $warnings,
            'group' => null,
            'title_source' => null,
            'title_cell' => '',
            'file_hint' => null,
            'repeated' => false,
            'file' => null,
            'files' => [],
            'sources' => [],
        ];
    }

    /** @param array<string,mixed> $candidate */
    private function classify(array $candidate): array
    {
        $candidate['matches'] = [];
        $name = $candidate['name'];
        if ($name === null || mb_strlen((string) $name) < 2 || strlen((string) $name) > 200) {
            $candidate['classification'] = 'invalida';
            $candidate['warnings'][] = $name === null ? 'sem nome' : 'nome fora do limite de 2 a 200 caracteres';

            return $candidate;
        }
        $key = self::normalizeName((string) $name);
        $digits = self::cnpjDigits($candidate['cnpj'] ?? null);
        $exact = [];
        $similar = [];
        foreach ($this->existingCompanies as $existing) {
            $existingKey = self::normalizeName((string) $existing['name']);
            if ($digits !== '' && $digits === self::cnpjDigits($existing['cnpj'] ?? null)) {
                $exact[] = ['id' => $existing['id'], 'name' => $existing['name'], 'reason' => 'mesmo CNPJ/CPF'];
            } elseif ($existingKey === $key) {
                $exact[] = ['id' => $existing['id'], 'name' => $existing['name'], 'reason' => 'mesmo nome'];
            } elseif (self::similar($key, $existingKey)) {
                $similar[] = ['id' => $existing['id'], 'name' => $existing['name'], 'reason' => 'nome parecido'];
            }
        }
        // Igualdade ou semelhança com o banco exige decisão no manifesto: nunca sobrescreve dados.
        if ($exact !== []) {
            $candidate['classification'] = 'duplicada';
            $candidate['matches'] = $exact;
            $candidate['warnings'][] = 'já existe empresa igual no banco (id ' . $exact[0]['id'] . '): decidir no manifesto entre vincular à existente ou criar outra';
        } elseif ($similar !== []) {
            $candidate['classification'] = 'parecida';
            $candidate['matches'] = $similar;
            $candidate['warnings'][] = 'parecida com empresa do banco (id ' . $similar[0]['id'] . '): decidir no manifesto entre vincular à existente ou criar outra';
        } else {
            $candidate['classification'] = 'nova';
        }

        return $candidate;
    }

    private static function similar(string $a, string $b): bool
    {
        if ($a === '' || $b === '' || $a === $b || min(strlen($a), strlen($b)) < 4) {
            return false;
        }

        return str_starts_with($a . ' ', $b . ' ') || str_starts_with($b . ' ', $a . ' ');
    }
}
