<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Controllers\CompanyController;

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Falha serviços da empresa: ' . $label);
    }
};
$sessionBefore = $_SESSION ?? [];
try {
    $_SESSION = ['user' => ['id' => 1, 'name' => 'Técnico fictício', 'role' => 'technician']];
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    foreach (['001_initial_schema.sql', '002_newsic_schema.sql', '003_newbot_schema.sql', '009_newvoz_lines.sql'] as $migration) {
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/database/migrations/' . $migration));
    }
    $timestamp = '2026-01-01 00:00:00';
    $pdo->exec("INSERT INTO users (id,name,email,password_hash,role,created_at,updated_at) VALUES (1,'Técnico fictício','teste@example.invalid','hash-ficticio','technician','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO companies (id,name,created_at,updated_at) VALUES (1,'Empresa ativa','$timestamp','$timestamp'),(2,'Empresa inativa','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newsic_instances (company_id,server_name,status,created_at,updated_at) VALUES (1,'PBX principal','ativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newbot_instances (company_id,instance_name,status,created_at,updated_at) VALUES (1,'Bot ativo','ativo','$timestamp','$timestamp'),(2,'Bot inativo','inativo','$timestamp','$timestamp')");
    $pdo->exec("INSERT INTO newvoz_lines (company_id,phone_number,status,created_at,updated_at) VALUES (1,'1133334444','ativo','$timestamp','$timestamp')");

    $controller = new CompanyController($pdo);
    $activeHtml = $controller->show(1)->body;
    $inactiveHtml = $controller->show(2)->body;
    $module = static function (string $html, string $icon): string {
        $pattern = '#<div class="future-module"><span class="module-icon ' . preg_quote($icon, '#') . '">.*?</div>\s*</div>#s';
        if (preg_match($pattern, $html, $matches) !== 1) {
            throw new RuntimeException('Linha do módulo não encontrada: ' . $icon);
        }

        return $matches[0];
    };

    $activeNewbot = $module($activeHtml, 'icon-purple');
    $inactiveNewbot = $module($inactiveHtml, 'icon-purple');
    $newvoz = $module($activeHtml, 'icon-amber');
    $inactiveNewvoz = $module($inactiveHtml, 'icon-amber');
    $assert(substr_count($activeHtml, 'class="module-actions"') === 3, 'todos os módulos compartilham container de ações');
    $assert(str_contains($module($activeHtml, 'icon-blue'), 'class="status-badge status-ativo"')
        && str_contains($module($activeHtml, 'icon-blue'), '/newsic">Abrir</a>'), 'Newsic mantém badge e ação no container');
    $assert(strpos($activeNewbot, 'status-ativo') < strpos($activeNewbot, '/newbot">Abrir</a>'), 'Newbot ativo mostra badge antes da ação');
    $assert(str_contains($activeNewbot, '>Ativo</span>') && str_contains($inactiveNewbot, '>Indisponível</span>'), 'badge Newbot reflete o estado ativo');
    $assert(str_contains($newvoz, '>Ativo</span>') && str_contains($newvoz, '/newvoz">Abrir</a>'), 'Newvoz ativo mostra badge e ação');
    $assert(str_contains($inactiveNewvoz, '>Sem linhas</span>') && str_contains($inactiveNewvoz, '/newvoz">Abrir</a>'), 'Newvoz sem linhas continua acessível');
    echo "OK: card de serviços com estrutura compartilhada, estado Newbot e Newvoz.\n";
} finally {
    $_SESSION = $sessionBefore;
}
