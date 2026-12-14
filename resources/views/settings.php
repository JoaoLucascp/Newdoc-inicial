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
        <div>
            <h2>Backup do Sistema</h2>
            <p>Crie snapshots verificados do banco SQLite e baixe os arquivos recentes.</p>
        </div>
        <form method="post" action="/configuracoes/backup/agora">
            <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
            <button class="button button-primary" type="submit">Fazer backup agora</button>
        </form>
    </div>
    <div class="notice">
        O backup usa o mesmo serviço seguro do comando CLI: snapshot SQLite, verificação de integridade e cópia dos documentos criptografados. Arquivos .env e CREDENTIALS_KEY nunca são incluídos.
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Arquivo</th><th>Data/hora</th><th>Tamanho</th><th>Ação</th></tr></thead>
            <tbody>
            <?php if (($backups ?? []) === []): ?>
                <tr><td colspan="4"><div class="empty-inline">Nenhum backup encontrado em BACKUP_PATH.</div></td></tr>
            <?php else: ?>
                <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td><strong><?= h($backup['filename']) ?></strong></td>
                        <td><?= h($backup['created_at']) ?></td>
                        <td><?= h(number_format($backup['size'] / 1048576, 2, ',', '.')) ?> MB</td>
                        <td><a class="button button-secondary button-small" href="/configuracoes/backup/baixar/<?= rawurlencode($backup['filename']) ?>">Baixar</a></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Programação automática</h2><p>Defina quando o Windows deve executar o backup fora de uma requisição do navegador.</p></div>
    </div>
    <form method="post" action="/configuracoes/backup/programacao" class="form-grid">
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <label class="um-option field-wide">
            <input type="checkbox" name="enabled" value="1" <?= (int) ($backupSchedule['enabled'] ?? 0) === 1 ? 'checked' : '' ?>>
            <span><strong>Ativar programação</strong><small>O Agendador de Tarefas do Windows executará o comando gerado abaixo.</small></span>
        </label>
        <label class="form-field">
            <span class="field-label">Periodicidade</span>
            <select class="form-input" name="frequency">
                <option value="daily" <?= ($backupSchedule['frequency'] ?? 'daily') === 'daily' ? 'selected' : '' ?>>Diariamente</option>
                <option value="weekly" <?= ($backupSchedule['frequency'] ?? '') === 'weekly' ? 'selected' : '' ?>>Semanalmente (dias específicos)</option>
            </select>
        </label>
        <label class="form-field">
            <span class="field-label">Horário</span>
            <input class="form-input" type="time" name="run_time" value="<?= h($backupSchedule['run_time'] ?? '02:00') ?>" required>
        </label>
        <fieldset class="field-wide">
            <legend class="field-label">Dias da semana (usado na opção semanal)</legend>
            <div class="settings-choice-grid">
                <?php foreach (['MON' => 'Segunda', 'TUE' => 'Terça', 'WED' => 'Quarta', 'THU' => 'Quinta', 'FRI' => 'Sexta', 'SAT' => 'Sábado', 'SUN' => 'Domingo'] as $day => $label): ?>
                    <label class="um-option"><input type="checkbox" name="days[]" value="<?= h($day) ?>" <?= in_array($day, $backupDays ?? [], true) ? 'checked' : '' ?>><span><strong><?= h($label) ?></strong></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="form-actions field-wide">
            <button class="button button-primary" type="submit">Salvar programação</button>
        </div>
    </form>
    <div class="notice">
        <strong>Importante:</strong> o PHP web não executa tarefas em segundo plano quando o navegador fecha. Salvar esta programação grava a preferência no NewDOC; para executar automaticamente, copie o comando abaixo e execute-o no PowerShell da máquina que hospeda o NewDOC. A tarefa do Windows roda mesmo com o navegador fechado. Se alterar ou desativar a programação, atualize ou desative também a tarefa existente.
    </div>
    <?php if (!empty($backupTaskCommand)): ?>
        <div class="form-grid">
            <label class="form-field field-wide">
                <span class="field-label">Comando para registrar/atualizar a tarefa no Windows</span>
                <textarea class="form-input" rows="3" readonly onclick="this.select()"><?= h($backupTaskCommand) ?></textarea>
            </label>
            <p class="field-wide muted">Execute no PowerShell com uma conta que tenha permissão para criar tarefas agendadas. O comando utiliza o PHP CLI e o caminho absoluto do script.</p>
        </div>
    <?php else: ?>
        <div class="notice">Programação desativada no NewDOC. Se uma tarefa já tiver sido criada no Windows, desative-a com: <code>schtasks /Change /TN "NewDOC Backup" /DISABLE</code></div>
    <?php endif; ?>
</section>
<?php endif; ?>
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
