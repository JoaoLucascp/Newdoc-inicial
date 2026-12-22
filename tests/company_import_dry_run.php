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

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-import-test-' . bin2hex(random_bytes(6));
$sheets = $directory . DIRECTORY_SEPARATOR . 'planilhas';
$previousDatabase = getenv('DB_PATH');

try {
    importAssert(mkdir($sheets, 0700, true), 'não foi possível criar a pasta temporária.');
    $secret = 'MinhaSenhaSuperSecreta#2026';
    $documents = [
        'AUTO CENTER WAGNER - SÃO GABRIEL DA PALHA - - NewBot - DOC.xlsx' => [['AUTO CENTER WAGNER']],
        'CARTÃO DE TODOS - (Serra - Laranjeiras) - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['CARTÃO DE TODOS']],
        'CENTROLAB - Linhares - CENTROLAB - LINHARES.xlsx' => [['CENTROLAB']],
        'PIANNA VEÍCULOS - PIANNA VEICULOS ARACRUZ - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['PIANNA']],
        'GRUPO JB - LASA - GRUPO JB-LASA-RECIFE - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['LASA']],
        'GRUPO JB - LASA - GRUPO JB-LASA-VSA - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['LASA']],
        'PREFEITURAS E ÓRGÃOS PÚBLICOS - PREFEITURA DE LINHARES - NEWSIC - Ramais.xlsx' => [['PREFEITURA']],
        'PREFEITURAS E ÓRGÃOS PÚBLICOS - NEWSIC-PA SHELL - (DESATIVADO).xlsx' => [['SHELL']],
        'SEGREDO LTDA - NEWSIC - DOCUMENTAÇÃO.xlsx' => [['SEGREDO LTDA'], ['Senha web', $secret], ['admin.segredo', $secret . '!']],
        'ALCON - NewBot - DOCUMENTAÇÃO.xlsx' => [['ALCON COMPANHIA DE ALCOOL'], ['CNPJ', '11.222.333/0001-81']],
        'ALCON - NEWSIC - Relação Ramais.xlsx' => [['ALCON']],
        '_MODELO PADRÃO - NEWSIC.xlsx' => [['Nome da empresa aqui...']],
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
    importAssert(count($files) === 15, 'a pasta deveria ter 15 planilhas reconhecidas (encontradas: ' . count($files) . ').');

    $plan = (new CompanyImportPlanner($existing, 'completo', ['PREFEITURAS E ÓRGÃOS PÚBLICOS', 'GRUPO JB']))->plan($files);
    $byName = [];
    foreach ($plan['candidates'] as $candidate) {
        $byName[(string) ($candidate['name'] ?? '(sem nome)')] = $candidate;
    }

    // Extração de nomes dos arquivos.
    foreach (['AUTO CENTER WAGNER - SÃO GABRIEL DA PALHA', 'CARTÃO DE TODOS - Serra - Laranjeiras', 'CENTROLAB - Linhares', 'PIANNA VEÍCULOS - ARACRUZ', 'LASA - RECIFE', 'LASA - VSA', 'PREFEITURA DE LINHARES'] as $expected) {
        importAssert(isset($byName[$expected]), 'nome esperado não extraído: ' . $expected . ' (obtidos: ' . implode(' | ', array_keys($byName)) . ').');
        importAssert($byName[$expected]['classification'] === 'nova', 'empresa nova deveria ser classificada como nova: ' . $expected);
    }
    importAssert(!isset($byName['PREFEITURAS E ÓRGÃOS PÚBLICOS']), 'pasta de agrupamento sozinha não pode virar empresa.');

    // Arquivos ignorados, com o motivo.
    $statusByFile = [];
    foreach ($plan['files'] as $file) {
        $statusByFile[$file['file']] = $file;
    }
    importAssert($statusByFile['ATACADO - Contatos-Teste.xls']['status'] === 'ignorado', 'arquivo .xls deve ser ignorado com aviso.');
    importAssert($statusByFile['_MODELO PADRÃO - NEWSIC.xlsx']['status'] === 'ignorado', 'modelo iniciado por "_" deve ser ignorado.');
    importAssert($statusByFile['PREFEITURAS E ÓRGÃOS PÚBLICOS - NEWSIC-PA SHELL - (DESATIVADO).xlsx']['status'] === 'ignorado', 'arquivo sem empresa identificável deve ser ignorado.');
    importAssert($statusByFile['lista com senha.csv']['status'] === 'ignorado', 'lista com coluna de senha não pode ser tratada como lista de clientes.');

    // Duplicidades contra o banco (nome sem diferenciar maiúsculas/acentos e CNPJ com ou sem máscara).
    importAssert($byName['Existente Ltda']['classification'] === 'existente', 'mesmo nome já cadastrado deve ser duplicado.');
    importAssert($byName['Padaria Duplicada']['classification'] === 'existente' && $byName['Padaria Duplicada']['matches'][0]['reason'] === 'mesmo CNPJ/CPF', 'CNPJ já cadastrado (sem máscara) deve ser duplicado.');
    importAssert($byName['ALCON']['classification'] === 'parecida' || $byName['ALCON']['classification'] === 'existente', 'nome parecido com empresa existente deve ser sinalizado.');
    importAssert(count($byName['ALCON']['files']) === 2, 'arquivos da mesma empresa devem ser reunidos em uma só.');

    // Lista de clientes: normalização, campos vazios e inválidos sem quebrar.
    $new = $byName['Empresa Nova LTDA'];
    importAssert($new['classification'] === 'nova' && $new['email'] === 'contato@nova.com.br' && $new['cnpj'] === '45.723.174/0001-10', 'linha válida deve ser normalizada (e-mail em minúsculas, CNPJ preservado).');
    importAssert($new['responsible_phone'] === '(27) 3333-4444', 'telefone deve ser preservado como informado.');
    importAssert($byName['(sem nome)']['classification'] === 'invalida', 'linha sem nome deve ser inválida.');
    $badCnpj = $byName['Cliente CNPJ Ruim'];
    importAssert($badCnpj['email'] === null && in_array('e-mail inválido ignorado', $badCnpj['warnings'], true), 'e-mail inválido deve ser ignorado com aviso.');
    importAssert(in_array('CNPJ/CPF com dígitos verificadores inválidos', $badCnpj['warnings'], true), 'CNPJ com dígitos inválidos deve gerar aviso.');
    importAssert(CompanyImportPlanner::documentIsValid('11222333000181') && !CompanyImportPlanner::documentIsValid('11111111111111'), 'validação de CNPJ incorreta.');

    // Nunca ler nem expor senhas ou logins.
    $encoded = json_encode($plan, JSON_UNESCAPED_UNICODE);
    importAssert(is_string($encoded) && !str_contains($encoded, $secret) && !str_contains($encoded, 'admin.segredo'), 'o plano expôs conteúdo de credenciais.');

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
    $dry = $run([$sheets, '--agrupadores=PREFEITURAS E ÓRGÃOS PÚBLICOS,GRUPO JB']);
    importAssert($dry['code'] === 0 && str_contains($dry['out'], 'nada foi gravado') && str_contains($dry['out'], 'NOVAS (seriam cadastradas)'), 'a simulação deveria concluir com o resumo (saída: ' . trim($dry['err'] . ' ' . substr($dry['out'], 0, 200)) . ').');
    importAssert(!str_contains($dry['out'], $secret), 'a saída do comando expôs uma senha.');
    $refused = $run([$sheets, '--apply']);
    importAssert($refused['code'] === 2 && str_contains($refused['err'], 'não está habilitada'), 'o modo de gravação deve estar recusado nesta versão.');
    importAssert(hash_file('sha256', $databasePath) === $hashBefore, 'a simulação alterou o banco de dados.');

    echo "OK: simulação de importação de empresas — nomes extraídos de arquivos (separadores duplicados, parênteses, repetições e pastas de agrupamento), lista de clientes em Windows-1252, duplicidade por nome e CNPJ, parecidas, CNPJ/e-mail inválidos, .xls/modelos ignorados, credenciais nunca lidas e banco intacto.\n";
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
