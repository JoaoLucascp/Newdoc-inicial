<?php

use NewDoc\Auth;
use NewDoc\Csrf;

$title = $title ?? 'Visão geral';
$active = $active ?? '';
if (in_array($active, ['newsic', 'newbot', 'newvoz', 'documents'], true)) {
    $active = 'companies';
}
$user = Auth::user();
$sessionTheme = strtolower(trim((string) ($_SESSION['preferences']['theme'] ?? '')));
$cookieTheme = strtolower(trim((string) ($_COOKIE['newdoc-theme'] ?? '')));
$resolvedTheme = in_array($sessionTheme, ['light', 'dark'], true) ? $sessionTheme : (in_array($cookieTheme, ['light', 'dark'], true) ? $cookieTheme : 'light');
$appCssVersion = filemtime(dirname(__DIR__, 2) . '/public/assets/app.css');
$navItems = [
    ['label' => 'Visão geral', 'href' => '/', 'icon' => 'grid', 'key' => 'dashboard'],
    ['label' => 'Empresas', 'href' => '/empresas', 'icon' => 'building', 'key' => 'companies'],
    ['label' => 'Auditoria', 'href' => '/auditoria', 'icon' => 'history', 'key' => 'audit'],
    ['label' => 'Configurações', 'href' => '/configuracoes', 'icon' => 'settings', 'key' => 'settings'],
];
$icons = [
    'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
    'building' => '<path d="M3 21h18M5 21V5l7-2 7 2v16M9 8h.01M15 8h.01M9 12h.01M15 12h.01M10 21v-5h4v5"/>',
    'history' => '<path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>',
    'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.14 12.94a7.49 7.49 0 0 0 0-1.88l2.03-1.58-2-3.46-2.39.96a7.1 7.1 0 0 0-1.63-.94L14.79 3h-4l-.36 3.04a7.1 7.1 0 0 0-1.63.94l-2.39-.96-2 3.46 2.03 1.58a7.49 7.49 0 0 0 0 1.88l-2.03 1.58 2 3.46 2.39-.96c.5.39 1.04.7 1.63.94L10.79 21h4l.36-3.04c.59-.24 1.13-.55 1.63-.94l2.39.96 2-3.46-2.03-1.58z"/>',
];
?>
<!doctype html>
<html lang="pt-BR" data-theme="<?= h($resolvedTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7fb">
    <meta name="csrf-token" content="<?= h(Csrf::token()) ?>">
    <script>
    (function () {
        var root = document.documentElement;
        var valid = function (value) {
            if (typeof value !== 'string') return null;
            value = value.trim().toLowerCase();
            return value === 'dark' || value === 'light' ? value : null;
        };
        var readCookie = function () {
            var match = document.cookie.match(/(?:^|;\s*)newdoc-theme=([^;]*)/);
            try { return match ? valid(decodeURIComponent(match[1])) : null; } catch (e) { return null; }
        };
        try {
            var candidates = [valid(localStorage.getItem('newdoc-theme'))];
            ['NewDOC-theme', 'newdoc_theme', 'newdocTheme', 'theme'].forEach(function (key) {
                candidates.push(valid(localStorage.getItem(key)));
            });
            candidates.push(readCookie(), valid(root.dataset.theme));
            root.dataset.theme = candidates.indexOf('dark') !== -1 ? 'dark' : (candidates.find(Boolean) || 'light');
        } catch (e) {
            var cookieFallback = readCookie();
            var htmlFallback = valid(root.dataset.theme);
            root.dataset.theme = cookieFallback === 'dark' || htmlFallback === 'dark'
                ? 'dark'
                : (cookieFallback || htmlFallback || 'light');
        }
    })();
    </script>
    <title><?= h($title) ?> | NewDOC</title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= h((string) $appCssVersion) ?>">
    <script src="/assets/app.js" defer></script>
</head>
<body>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Navegação principal">
        <div class="sidebar-header">
            <a class="brand" href="/" aria-label="NewDOC - início">
                <span class="brand-mark">N</span>
                <span class="brand-copy"><strong>NewDOC</strong><small>Gestão técnica</small></span>
            </a>
            <button class="icon-button sidebar-collapse-button" type="button" aria-label="Recolher menu"
                    title="Recolher menu" aria-controls="sidebar" aria-expanded="true" data-sidebar-collapse>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/></svg>
            </button>
        </div>
        <div class="sidebar-caption">MENU PRINCIPAL</div>
        <nav class="nav-list">
            <?php foreach ($navItems as $item): ?>
                <?php if ($item['key'] === 'audit' && !Auth::can('audit', 'view')) { continue; } ?>
                <a class="nav-link <?= $active === $item['key'] ? 'is-active' : '' ?>"
                   href="<?= h($item['href']) ?>" <?= $active === $item['key'] ? 'aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$item['icon']] ?></svg>
                    <span><?= h($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-bottom">
            <div class="phase-note">
                <span class="phase-dot"></span>
                <div><strong>Fase 3</strong><small>Módulos Newsic e Newbot</small></div>
            </div>
            <div class="sidebar-foot">Newtel Soluções<br>Ambiente local</div>
        </div>
    </aside>
    <div class="sidebar-scrim" data-sidebar-toggle></div>
    <main class="main-area">
        <header class="topbar">
            <button class="icon-button mobile-menu" type="button" aria-label="Abrir menu" aria-expanded="false"
                    aria-controls="sidebar" data-sidebar-toggle>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div class="topbar-heading">
                <span class="eyebrow">NEWTEL SOLUÇÕES</span>
                <span class="topbar-title"><?= h($title) ?></span>
            </div>
            <div class="user-menu">
                <span class="avatar"><?= h(strtoupper(substr((string) ($user['name'] ?? 'U'), 0, 1))) ?></span>
                <span class="user-info"><strong><?= h($user['name'] ?? '') ?></strong>
                    <small><?= h(match ($user['role'] ?? '') {
                        'admin' => 'Administrador',
                        'technician' => 'Técnico',
                        default => 'Somente leitura',
                    }) ?></small></span>
                <form action="/logout" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <button class="icon-button logout-button" type="submit" aria-label="Sair" title="Sair">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3"/><path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/></svg>
                    </button>
                </form>
            </div>
        </header>
        <section class="page-content">
            <?php if (($flashError ?? null) !== null): ?><div class="alert alert-error" role="alert"><?= h($flashError) ?></div><?php endif; ?>
            <?php if ($flashSuccess !== null): ?><div class="alert alert-success" role="status"><?= h($flashSuccess) ?></div><?php endif; ?>
            <?= $content ?>
        </section>
        <footer class="app-footer"><span>NewDOC <span class="footer-separator">•</span> Fase 3</span><span>Dados protegidos e auditáveis</span></footer>
    </main>
</div>
</body>
</html>
