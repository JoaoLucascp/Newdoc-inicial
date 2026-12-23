<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\CompanyImportPlanner;
use NewDoc\Database;
use NewDoc\MigrationRunner;

function importAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Simulação de importação: ' . $message);
    }
}

/** Cria um XLSX mínimo (primeira aba com células de texto) para o teste. */
function importMakeXlsx(string $path, array $rows): void
{
    $zip = new ZipArchive();
    importAssert($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'não foi possível criar o XLSX de teste.');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="DOCUMENTAÇÃO CENTRAL" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach ($rows as $rowIndex => $cells) {
        $xml .= '<row r="' . ($rowIndex + 1) . '">';
        foreach ($cells as $columnIndex => $value) {
            $xml .= '<c r="' . chr(65 + $columnIndex) . ($rowIndex + 1) . '" t="inlineStr"><is><t>' . htmlspecialchars($value, ENT_XML1) . '</t></is></c>';
        }
        $xml .= '</row>';
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml . '</sheetData></worksheet>');
    $zip->close();
}

function importRemoveTree(string $path): void
{
    if (is_dir($path)) {
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
            importRemoveTree($item->getPathname());
        }
        @rmdir($path);
    } elseif (file_exists($path)) {
        @unlink($path);
    }
}

/** @return array<string,array<string,mixed>> cadastros planejados indexados pelo nome do arquivo */
function importByFile(array $plan): array
{
    $result = [];
    foreach ($plan['candidates'] as $candidate) {
        $result[(string) $candidate['file'] . '#' . count($result)] = $candidate;
    }

    return $result;
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-import-test-' . bin2hex(random_bytes(6));
$sheets = $directory . DIRECTORY_SEPARATOR . 'planilhas';
$previousDatabase = getenv('DB_PATH');

try {
    importAssert(mkdir($sheets, 0700, true), 'não foi possível criar a pasta temporária.');
    $secret = 'MinhaSenhaSuperSecreta#2026';
    $passwordLikeCell = 'aB3$kLm9!x';
    $documents = [
        // Nome pelo título (primeira célula), mesmo com o nome do arquivo diferente.
        'ALCON - NewBot - DOCUMENTAÇÃO.xlsx' => [['ALCON COMPANHIA DE ALCOOL'], ['CNPJ', '11.222.333/0001-81']],
        'ALCON - NEWSIC - Relação Ramais.xlsx' => [['ALCON COMPANHIA DE ALCOOL']],
        'ALCON - NEWVOZ - Linhas.xlsx' => [['ALCON COMPANHIA DE ALCOOL']],
        // Rótulo "Nome Empresa": o valor está na linha de baixo.
        'Benevides Contabilidade - Informações Ramais.xlsx' => [['• Nome Empresa *', 'CNPJ', 'Senha web'], ['Benevides', '45178180186', 'x'], ['Ramal 100', 'Fulano de Tal'], ['Ramal 101', 'Beltrano']],
        // Rótulo "Título": o valor está ao lado.
        'CLIENTE X - NEWSIC - DOC.xlsx' => [['Título:', 'Empresa Titulada SA']],
        // Arquivo iniciado por "_" volta a ser lido normalmente.
        '_INTERNO_NEWTEL - NEWSIC - DOC.xlsx' => [['NEWTEL SOLUÇÕES']],
        // Pasta de agrupamento + título de unidade.
        'PREFEITURAS E ÓRGÃOS PÚBLICOS - PREFEITURA DE LINHARES - NEWSIC - Ramais.xlsx' => [['PREFEITURA DE LINHARES - DSI']],
        // Título genérico: plano B pelo nome do arquivo, com aviso.
        'FALLBACK LTDA - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['Newsic']],
        // Primeira célula parece senha: nunca vira nome nem aparece no plano.
        'SEGREDO LTDA - NEWSIC - DOCUMENTAÇÃO.xlsx' => [[$passwordLikeCell], ['Senha web', $secret], ['admin.segredo', $secret . '!']],
        // Texto-modelo e nome de arquivo genérico: sem empresa identificável.
        'MODELO PADRÃO - NEWSIC.xlsx' => [['Nome da empresa aqui...']],
    ];
    foreach ($documents as $file => $rows) {
        importMakeXlsx($sheets . DIRECTORY_SEPARATOR . $file, $rows);
    }
    file_put_contents($sheets . DIRECTORY_SEPARATOR . 'ATACADO - Contatos-Teste.xls', 'binário antigo');
    // Lista de clientes em Windows-1252, separador ";", com máscara variada e linhas problemáticas.
    $csv = "Raz\xe3o Social;CNPJ;E-mail;Telefone\r\n"
        . "Empresa Nova LTDA;45.723.174/0001-10;CONTATO@Nova.com.br;(27) 3333-4444\r\n"
        . "Padaria Duplicada;11222333000181;;\r\n"
        . "Existente Ltda;;;\r\n"
        . ";12345678000195;;\r\n"
        . "Cliente CNPJ Ruim;12.345.678/0001-00;email-invalido;\r\n";
    file_put_contents($sheets . DIRECTORY_SEPARATOR . 'clientes.csv', $csv);
    file_put_contents($sheets . DIRECTORY_SEPARATOR . 'lista com senha.csv', "Empresa;Senha\r\nSegredo SA;" . $secret . "\r\n");

    $existing = [
        ['id' => 1, 'name' => 'Existente LTDA', 'cnpj' => null],
        ['id' => 2, 'name' => 'Outra Empresa', 'cnpj' => '11.222.333/0001-81'],
        ['id' => 3, 'name' => 'ALCON COMPANHIA DE ÁLCOOL', 'cnpj' => null],
    ];
    $files = CompanyImportPlanner::scan($sheets, false);
    importAssert(count($files) === 13, 'a pasta deveria ter 13 planilhas reconhecidas (encontradas: ' . count($files) . ').');

    $plan = (new CompanyImportPlanner($existing, 'completo', ['PREFEITURAS E ÓRGÃOS PÚBLICOS']))->plan($files);
    $items = importByFile($plan);
    $find = static function (string $file) use ($items): array {
        foreach ($items as $key => $item) {
            if (str_starts_with($key, $file . '#')) {
                return $item;
            }
        }
        throw new RuntimeException('Simulação de importação: nenhum cadastro planejado para ' . $file);
    };

    // O nome vem do título dentro da planilha, com a origem registrada.
    $alcon = $find('ALCON - NewBot - DOCUMENTAÇÃO.xlsx');
    importAssert($alcon['name'] === 'ALCON COMPANHIA DE ALCOOL' && $alcon['title_cell'] === 'A1' && str_starts_with((string) $alcon['title_source'], 'primeira célula'), 'o nome deve vir da primeira célula (título), com a célula registrada.');
    importAssert($alcon['cnpj'] === '11.222.333/0001-81', 'CNPJ rotulado na planilha deve ser lido.');
    $benevides = $find('Benevides Contabilidade - Informações Ramais.xlsx');
    importAssert($benevides['name'] === 'Benevides' && $benevides['title_cell'] === 'A2' && str_starts_with((string) $benevides['title_source'], 'nome da empresa'), 'o valor abaixo de "Nome Empresa" deve ser o nome.');
    $benevidesRecords = array_values(array_filter($items, static fn (array $item): bool => $item['file'] === 'Benevides Contabilidade - Informações Ramais.xlsx'));
    importAssert(count($benevidesRecords) === 1, 'documentação com rótulo de senha não pode virar uma empresa por linha (encontradas: ' . count($benevidesRecords) . ').');
    $titled = $find('CLIENTE X - NEWSIC - DOC.xlsx');
    importAssert($titled['name'] === 'Empresa Titulada SA' && $titled['title_cell'] === 'B1' && str_starts_with((string) $titled['title_source'], 'título'), 'o valor ao lado de "Título" deve ser o nome.');
    $internal = $find('_INTERNO_NEWTEL - NEWSIC - DOC.xlsx');
    importAssert($internal['name'] === 'NEWTEL SOLUÇÕES', 'arquivo iniciado por "_" deve ser lido normalmente.');
    $prefecture = $find('PREFEITURAS E ÓRGÃOS PÚBLICOS - PREFEITURA DE LINHARES - NEWSIC - Ramais.xlsx');
    importAssert($prefecture['name'] === 'PREFEITURA DE LINHARES - DSI' && $prefecture['group'] === 'PREFEITURAS E ÓRGÃOS PÚBLICOS', 'o título da unidade deve ser o nome e a pasta agrupadora só informativa.');

    // Plano B: sem título válido, usa o nome do arquivo com aviso explícito.
    $fallback = $find('FALLBACK LTDA - NEWSIC - DOCUMENTAÇÃO.xlsx');
    importAssert($fallback['name'] === 'FALLBACK LTDA' && $fallback['title_source'] === 'nome do arquivo (fallback)' && $fallback['confidence'] === 'baixa', 'sem título válido o nome do arquivo deve ser usado como plano B.');
    importAssert(in_array('sem título válido na planilha: nome obtido do nome do arquivo (fallback)', $fallback['warnings'], true), 'o plano B deve gerar aviso explícito.');

    // Valor que parece senha nunca vira nome nem aparece no plano.
    $secretFile = $find('SEGREDO LTDA - NEWSIC - DOCUMENTAÇÃO.xlsx');
    importAssert($secretFile['name'] === 'SEGREDO LTDA' && $secretFile['title_source'] === 'nome do arquivo (fallback)', 'célula com cara de senha não pode ser usada como título.');
    $encoded = json_encode($plan, JSON_UNESCAPED_UNICODE);
    importAssert(is_string($encoded) && !str_contains($encoded, $secret) && !str_contains($encoded, 'admin.segredo') && !str_contains($encoded, $passwordLikeCell), 'o plano expôs conteúdo de credenciais.');

    // Títulos internos idênticos representam uma empresa candidata, com as planilhas de cada produto preservadas.
    $alconRecords = array_values(array_filter($items, static fn (array $item): bool => $item['name'] === 'ALCON COMPANHIA DE ALCOOL'));
    importAssert(count($alconRecords) === 1, 'planilhas com título idêntico devem gerar uma empresa candidata.');
    $alconSources = $alconRecords[0]['sources'];
    $alconServices = array_column($alconSources, 'service');
    sort($alconServices);
    importAssert(count($alconRecords[0]['files']) === 3 && $alconServices === ['newbot', 'newsic', 'newvoz'], 'as fontes Newsic, Newbot e Newvoz devem permanecer vinculadas à mesma empresa candidata.');
    $separated = (new CompanyImportPlanner($existing, 'completo', ['PREFEITURAS E ÓRGÃOS PÚBLICOS'], false))->plan($files);
    importAssert(count(array_filter($separated['candidates'], static fn (array $item): bool => $item['name'] === 'ALCON COMPANHIA DE ALCOOL')) === 3, 'a opção de separação deve preservar uma candidata por planilha.');

    // Duplicidade com o banco é só aviso: o cadastro continua planejado e separado.
    $matchReasons = [];
    foreach ($alcon['matches'] as $match) {
        $matchReasons[(int) $match['id']] = $match['reason'];
    }
    importAssert($alcon['classification'] === 'duplicada' && ($matchReasons[3] ?? '') === 'mesmo nome' && ($matchReasons[2] ?? '') === 'mesmo CNPJ/CPF', 'mesmo nome (sem acentos) e mesmo CNPJ de empresas existentes devem ser sinalizados.');
    importAssert(str_contains(implode(' ', $alcon['warnings']), 'decidir no manifesto'), 'o aviso deve exigir uma decisão no manifesto para empresa já existente.');
    $byName = [];
    foreach ($plan['candidates'] as $candidate) {
        $byName[(string) ($candidate['name'] ?? '(sem nome)')] = $candidate;
    }
    importAssert($byName['Existente Ltda']['classification'] === 'duplicada', 'mesmo nome já cadastrado deve ser sinalizado como duplicado.');
    importAssert($byName['Padaria Duplicada']['classification'] === 'duplicada' && $byName['Padaria Duplicada']['matches'][0]['reason'] === 'mesmo CNPJ/CPF', 'CNPJ já cadastrado (sem máscara) deve ser sinalizado.');
    importAssert($plan['summary']['planejados'] === $plan['summary']['novas'] + $plan['summary']['duplicadas'] + $plan['summary']['parecidas'], 'duplicadas e parecidas continuam entre os cadastros planejados.');

    // Arquivos ignorados, com o motivo; apenas .xls é ignorado por extensão.
    $statusByFile = [];
    foreach ($plan['files'] as $file) {
        $statusByFile[$file['file']] = $file;
    }
    importAssert($statusByFile['ATACADO - Contatos-Teste.xls']['status'] === 'ignorado', 'arquivo .xls deve ser ignorado.');
    importAssert($statusByFile['_INTERNO_NEWTEL - NEWSIC - DOC.xlsx']['status'] === 'ok', 'arquivo iniciado por "_" não deve mais ser ignorado.');
    importAssert($statusByFile['MODELO PADRÃO - NEWSIC.xlsx']['status'] === 'ignorado', 'texto-modelo sem empresa identificável deve constar como ignorado, com motivo.');
    importAssert($statusByFile['lista com senha.csv']['status'] === 'ignorado', 'lista com coluna de senha não pode ser tratada como lista de clientes.');

    // Lista de clientes: normalização, campos vazios e inválidos sem quebrar; status padrão do contrato.
    $new = $byName['Empresa Nova LTDA'];
    importAssert($new['classification'] === 'nova' && $new['email'] === 'contato@nova.com.br' && $new['cnpj'] === '45.723.174/0001-10', 'linha válida deve ser normalizada.');
    importAssert($new['responsible_phone'] === '(27) 3333-4444' && $new['contract_status'] === 'inexistente', 'telefone preservado e contrato padrão "inexistente".');
    importAssert($byName['(sem nome)']['classification'] === 'invalida', 'linha sem nome deve ser inválida.');
    $badCnpj = $byName['Cliente CNPJ Ruim'];
    importAssert($badCnpj['email'] === null && in_array('e-mail inválido ignorado', $badCnpj['warnings'], true), 'e-mail inválido deve ser ignorado com aviso.');
    importAssert(in_array('CNPJ/CPF com dígitos verificadores inválidos', $badCnpj['warnings'], true), 'CNPJ com dígitos inválidos deve gerar aviso.');
    importAssert(CompanyImportPlanner::documentIsValid('11222333000181') && !CompanyImportPlanner::documentIsValid('11111111111111'), 'validação de CNPJ incorreta.');

    // O comando nunca grava: banco intacto e modo de gravação recusado.
    $databasePath = $directory . DIRECTORY_SEPARATOR . 'newdoc.sqlite';
    putenv('DB_PATH=' . $databasePath);
    Database::resetConnection();
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);
    $pdo->prepare('INSERT INTO companies (name, contract_status, created_at, updated_at) VALUES (:name, :status, :now, :now2)')
        ->execute(['name' => 'Existente LTDA', 'status' => 'ativo', 'now' => date('Y-m-d H:i:s'), 'now2' => date('Y-m-d H:i:s')]);
    $pdo = null;
    Database::resetConnection();
    gc_collect_cycles();
    $hashBefore = hash_file('sha256', $databasePath);
    $run = static function (array $arguments) use ($directory): array {
        $stdout = $directory . DIRECTORY_SEPARATOR . 'cli.out';
        $stderr = $directory . DIRECTORY_SEPARATOR . 'cli.err';
        $process = proc_open(
            array_merge([PHP_BINARY, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'import-companies.php'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes
        );
        importAssert(is_resource($process), 'não foi possível executar o comando de simulação.');
        fclose($pipes[0]);
        $code = proc_close($process);

        return ['code' => $code, 'out' => (string) file_get_contents($stdout), 'err' => (string) file_get_contents($stderr)];
    };
    $report = $directory . DIRECTORY_SEPARATOR . 'relatorio.csv';
    $manifest = $directory . DIRECTORY_SEPARATOR . 'manifesto.json';
    $dry = $run([$sheets, '--agrupadores=PREFEITURAS E ÓRGÃOS PÚBLICOS', '--relatorio=' . $report, '--manifesto=' . $manifest]);
    importAssert($dry['code'] === 0 && str_contains($dry['out'], 'nada foi gravado') && str_contains($dry['out'], 'CADASTROS PLANEJADOS'), 'a simulação deveria concluir com o resumo (saída: ' . trim($dry['err'] . ' ' . substr($dry['out'], 0, 200)) . ').');
    importAssert(!str_contains($dry['out'], $secret) && !str_contains($dry['out'], $passwordLikeCell), 'a saída do comando expôs uma senha.');
    importAssert(is_file($report) && !str_contains((string) file_get_contents($report), $secret) && !str_contains((string) file_get_contents($report), $passwordLikeCell), 'o relatório CSV expôs uma senha ou não foi criado.');
    $manifestData = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    $manifestAlcon = array_values(array_filter($manifestData['companies'], static fn (array $company): bool => $company['name'] === 'ALCON COMPANHIA DE ALCOOL'));
    importAssert(count($manifestAlcon) === 1 && count($manifestAlcon[0]['sources']) === 3, 'o manifesto deve apresentar uma empresa ALCON e as três fontes.');
    importAssert(!str_contains((string) file_get_contents($manifest), $secret) && !str_contains((string) file_get_contents($manifest), $passwordLikeCell), 'o manifesto expôs uma senha.');
    $refused = $run([$sheets, '--apply']);
    importAssert($refused['code'] === 2 && str_contains($refused['err'], 'não está habilitada'), 'o modo de gravação deve estar recusado nesta versão.');
    importAssert(hash_file('sha256', $databasePath) === $hashBefore, 'a simulação alterou o banco de dados.');

    echo "OK: simulação de importação de empresas — nome pelo título da planilha (primeira célula, \"Nome da empresa\" e \"Título\") com célula registrada, planilhas de Newsic/Newbot/Newvoz com título idêntico agrupadas em uma empresa candidata, manifesto sem credenciais, plano B do nome do arquivo com aviso, duplicidade com o banco só como aviso, .xls ignorado e arquivos com \"_\" lidos, título com cara de senha rejeitado, lista de clientes em Windows-1252, credenciais nunca lidas e banco intacto.\n";
} finally {
    Database::resetConnection();
    if ($previousDatabase === false) {
        putenv('DB_PATH');
    } else {
        putenv('DB_PATH=' . $previousDatabase);
    }
    gc_collect_cycles();
    importRemoveTree($directory);
}
