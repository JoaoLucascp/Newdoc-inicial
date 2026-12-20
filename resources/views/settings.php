<?php

$title = 'Configurações';
$active = 'settings';
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">PREFERÊNCIAS DO SISTEMA</span>
        <h1>Configurações</h1>
        <p class="page-subtitle">Preferências de interface<?= \NewDoc\Auth::isAdmin() ? ' e administração de acessos' : '' ?>.</p>
    </div>
</div>
<?php if (\NewDoc\Auth::isAdmin()): ?>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Usuários</h2><p>Crie acessos, defina perfis e permissões, ative ou desative usuários e redefina senhas.</p></div>
        <a class="button button-primary" href="/usuarios">Configurações</a>
    </div>
</section>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Dispositivos autorizados</h2><p>Veja as máquinas com o helper local autorizado e revogue o acesso de qualquer uma.</p></div>
        <a class="button button-secondary" href="/configuracoes/dispositivos">Gerenciar</a>
    </div>
</section>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Backup</h2><p>Configure o destino, execute e gerencie os backups do sistema.</p></div>
        <a class="button button-primary" href="/configuracoes/backup">Backup</a>
    </div>
</section>


<?php endif; ?>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Tema da interface</h2><p>Escolha a aparência usada em todas as páginas deste navegador.</p></div>
    </div>
    <div class="settings-choice-grid" role="group" aria-label="Tema da interface">
        <button class="settings-choice" type="button" data-theme-choice="light" aria-pressed="false">
            <strong>Claro</strong><span>Superfícies claras e contraste tradicional.</span>
        </button>
        <button class="settings-choice" type="button" data-theme-choice="dark" aria-pressed="false">
            <strong>Escuro</strong><span>Superfícies escuras para ambientes com pouca luz.</span>
        </button>
    </div>
</section>

<section class="panel">
    <div class="panel-heading">
        <div><h2>Barra lateral</h2><p>Escolha como deseja recolher e expandir o menu.</p></div>
    </div>
    <div class="settings-choice-grid" role="group" aria-label="Modo da barra lateral">
        <button class="settings-choice" type="button" data-sidebar-mode="auto" aria-pressed="false">
            <strong>Automático</strong>
            <span>Expande ao passar o mouse e recolhe quando o ponteiro sai.</span>
        </button>
        <button class="settings-choice" type="button" data-sidebar-mode="manual" aria-pressed="false">
            <strong>Manual</strong>
            <span>Recolha pelo botão no topo; para expandir, clique em uma área livre da barra lateral.</span>
        </button>
    </div>
</section>
