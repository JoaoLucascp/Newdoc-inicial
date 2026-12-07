<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\NewsicController;
use NewDoc\MigrationRunner;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha nas grades de Direcionamentos e URA: ' . $label);
    }
};
$previousSession = $_SESSION ?? [];
$previousPost = $_POST ?? [];
try {
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Técnico fictício', 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    MigrationRunner::migrate($pdo);

    $timestamp = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','grades@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa fictícia','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (id,company_id,server_name,status,created_at,updated_at) VALUES (1,1,'Servidor fictício','ativo','$timestamp','$timestamp')");

    $controller = new NewsicController($pdo);
    $panelsOf = static function (string $html): array {
        $routing = strpos($html, 'data-grid-panel="routings"');
        $ura = strpos($html, 'data-grid-panel="ura_options"');
        if ($routing === false || $ura === false || $routing > $ura) {
            return ['', ''];
        }

        return [substr($html, $routing, $ura - $routing), substr($html, $ura)];
    };
    $legacy = ['Salvar registro', 'Adicionar registro', '<details', 'Registro #', 'data-newsic-add-toggle', 'newsic-record'];

    [$routing, $ura] = $panelsOf($controller->show(1)->body);
    $assert($routing !== '' && $ura !== '', 'painéis de Direcionamentos e URA renderizados');
    foreach ([[$routing, 'Nenhum direcionamento cadastrado.', '0 direcionamentos'], [$ura, 'Nenhuma opção cadastrada.', '0 opções']] as [$panel, $emptyText, $counter]) {
        $assert(str_contains($panel, $emptyText) && str_contains($panel, $counter), 'estado vazio: ' . $emptyText);
        $assert(substr_count($panel, 'data-grid-row-template') === 1, 'modelo de nova linha: ' . $emptyText);
    }

    $_POST = ['section' => 'routings', 'record_id' => '', 'number' => '3001', 'name' => 'Suporte', 'forwarding' => 'sim', 'recording' => 'nao', 'destination' => '7008', 'notes' => 'Grade de direcionamento'];
    $assert($controller->saveChild(1)->status === 303, 'criação de direcionamento pela grade');
    $_POST = ['section' => 'ura_options', 'record_id' => '', 'ura_type' => 'Principal', 'option' => '1 - Comercial', 'schedule' => '07:30', 'recording' => 'Sim', 'destination' => '7008', 'notes' => 'Grade de URA'];
    $assert($controller->saveChild(1)->status === 303, 'criação de opção de URA pela grade');
    $routingId = (int) $pdo->query("SELECT id FROM newsic_routings WHERE number = '3001'")->fetchColumn();
    $uraId = (int) $pdo->query("SELECT id FROM newsic_ura_options WHERE option = '1 - Comercial'")->fetchColumn();
    $assert($routingId > 0 && $uraId > 0, 'registros persistidos nas tabelas corretas');

    [$routing, $ura] = $panelsOf($controller->show(1)->body);
    $assert(
        preg_match('/data-grid-toggle[^>]*>Novo direcionamento<\/button>\s*<button\b[^>]*data-grid-save[^>]*>Salvar<\/button>/', $routing) === 1
        && str_contains($routing, '<span class="newsic-card-count">1 direcionamento</span>'),
        'cabeçalho de Direcionamentos com Novo, Salvar e contador'
    );
    $assert(
        preg_match('/data-grid-toggle[^>]*>Nova opção<\/button>\s*<button\b[^>]*data-grid-save[^>]*>Salvar<\/button>/', $ura) === 1
        && str_contains($ura, '<span class="newsic-card-count">1 opção</span>'),
        'cabeçalho de Opções de URA com Nova opção, Salvar e contador'
    );
    foreach ([$routing, $ura] as $panel) {
        foreach ($legacy as $text) {
            $assert(!str_contains($panel, $text), 'legado removido: ' . $text);
        }
    }
    foreach (['>Número</th>', '>Nome</th>', '>Transbordo</th>', '>Gravação</th>', '>Destino</th>', '>Observações</th>'] as $header) {
        $assert(str_contains($routing, $header), 'coluna de Direcionamentos: ' . $header);
    }
    foreach (['>Tipo de URA</th>', '>Opção</th>', '>Horário</th>', '>Gravação</th>', '>Destino</th>', '>Observações</th>'] as $header) {
        $assert(str_contains($ura, $header), 'coluna de URA: ' . $header);
    }
    $assert(!str_contains($routing, '>Opção</th>') && !str_contains($ura, '>Transbordo</th>'), 'colunas não se misturam entre as seções');
    foreach (['number', 'name', 'forwarding', 'recording', 'destination', 'notes'] as $name) {
        $assert(str_contains($routing, 'name="' . $name . '" form="routing-row-' . $routingId . '"'), 'campo de direcionamento no formulário da linha: ' . $name);
    }
    foreach (['ura_type', 'option', 'schedule', 'recording', 'destination', 'notes'] as $name) {
        $assert(str_contains($ura, 'name="' . $name . '" form="ura-row-' . $uraId . '"'), 'campo de URA no formulário da linha: ' . $name);
    }
    $assert(
        str_contains($routing, '<option value="sim" selected>Sim</option>') && str_contains($routing, '<option value="nao"'),
        'Transbordo e Gravação como seleção Sim/Não'
    );
    $assert(
        str_contains($routing, 'name="section" value="routings"') && str_contains($ura, 'name="section" value="ura_options"'),
        'cada grade envia a própria seção'
    );

    $_POST = ['section' => 'routings', 'record_id' => (string) $routingId, 'number' => '3001', 'name' => 'Suporte técnico', 'forwarding' => 'nao', 'recording' => 'sim', 'destination' => '7009', 'notes' => 'Editado'];
    $assert($controller->saveChild(1)->status === 303, 'edição de direcionamento pela grade');
    $routingRow = $pdo->query("SELECT name, forwarding, recording, destination FROM newsic_routings WHERE id = $routingId")->fetch();
    $uraRow = $pdo->query("SELECT ura_type, option, destination FROM newsic_ura_options WHERE id = $uraId")->fetch();
    $assert(
        $routingRow['name'] === 'Suporte técnico' && $routingRow['forwarding'] === 'nao' && $routingRow['recording'] === 'sim' && $routingRow['destination'] === '7009',
        'edição do direcionamento persistida'
    );
    $assert($uraRow['ura_type'] === 'Principal' && $uraRow['option'] === '1 - Comercial' && $uraRow['destination'] === '7008', 'edição de Direcionamentos não altera URA');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newsic_routings')->fetchColumn() === 1, 'edição não cria direcionamentos extras');

    $_POST = ['section' => 'ura_options', 'record_id' => (string) $uraId, 'ura_type' => 'Principal', 'option' => '2 - Suporte', 'schedule' => '08:00', 'recording' => 'Não', 'destination' => '7010', 'notes' => 'Editada'];
    $assert($controller->saveChild(1)->status === 303, 'edição de opção de URA pela grade');
    $routingAfter = $pdo->query("SELECT name, destination FROM newsic_routings WHERE id = $routingId")->fetch();
    $uraAfter = $pdo->query("SELECT option, schedule, destination FROM newsic_ura_options WHERE id = $uraId")->fetch();
    $assert($uraAfter['option'] === '2 - Suporte' && $uraAfter['schedule'] === '08:00' && $uraAfter['destination'] === '7010', 'edição da opção de URA persistida');
    $assert($routingAfter['name'] === 'Suporte técnico' && $routingAfter['destination'] === '7009', 'edição de URA não altera Direcionamentos');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM newsic_ura_options')->fetchColumn() === 1, 'edição não cria opções extras');

    foreach ([[$routing, 'routing', 'direcionamentos'], [$ura, 'ura', 'ura']] as [$panel, $key, $slug]) {
        $assert(
            str_contains($panel, 'data-grid-delete-form')
            && str_contains($panel, 'action="/newsic/1/' . $slug . '/excluir"')
            && preg_match('/<button class="button button-secondary" type="submit"[^>]*>Excluir<\/button>/', $panel) === 1
            && str_contains($panel, 'data-grid-select-all'),
            'botão Excluir e seleção em lote: ' . $key
        );
        $assert(
            preg_match('/data-grid-select form="' . $key . '-delete-form" name="ids\[\]" value="\d+"/', $panel) === 1,
            'caixa de seleção por linha: ' . $key
        );
    }
    echo "OK: grades editáveis de Direcionamentos e Opções de URA com cabeçalho de ações, colunas próprias e persistência independente.\n";
} finally {
    $_SESSION = $previousSession;
    $_POST = $previousPost;
}
