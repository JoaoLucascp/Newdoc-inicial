<?php

$title = 'Backup';
$active = 'settings';
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">ADMINISTRAÇÃO DO SISTEMA</span>
        <h1>Backup</h1>
        <p class="page-subtitle">Gerencie o destino, as cópias de segurança e a execução automática do NewDOC.</p>
    </div>
    <a class="button button-secondary" href="/configuracoes">Voltar às configurações</a>
</div>

<section class="panel">
    <div class="panel-heading">
        <div><h2>Destino dos arquivos</h2><p>Escolha uma pasta existente em disco local no servidor. O banco de dados permanece no local atual.</p></div>
    </div>
    <form method="post" action="/configuracoes/backup/pasta" class="form-grid">
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <label class="form-field field-wide">
            <span class="field-label">Pasta local de backup</span>
            <input class="form-input" type="text" name="backup_path" value="<?= h($backupDirectory !== '' ? $backupDirectory : $backupDirectoryDefault) ?>" maxlength="240" required autocomplete="off" spellcheck="false" placeholder="D:\NewDOC\Backups">
            <small class="muted">Use caminho absoluto. Pastas UNC, unidades de rede e a pasta do banco de dados não são aceitas. A pasta precisa existir e ser gravável pela conta do serviço.</small>
        </label>
        <div class="form-actions field-wide">
            <button class="button button-secondary" type="submit">Salvar pasta</button>
        </div>
    </form>
</section>

<section class="panel">
    <div class="panel-heading">
        <div><h2>Backup manual</h2><p>Cria e verifica um snapshot SQLite e copia os documentos criptografados associados.</p></div>
        <form method="post" action="/configuracoes/backup/agora">
            <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
            <button class="button button-primary" type="submit">Executar backup agora</button>
        </form>
    </div>
    <div class="notice">O backup não inclui arquivos .env, credenciais em texto puro nem CREDENTIALS_KEY. Preserve a chave separadamente em cofre seguro: sem ela, os documentos criptografados não podem ser recuperados.</div>
</section>

<section class="panel">
    <div class="panel-heading">
        <div><h2>Backups disponíveis</h2><p>Até 50 arquivos mais recentes no diretório configurado.</p></div>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Arquivo</th><th>Data/hora</th><th>Tamanho</th><th>Ações</th></tr></thead>
            <tbody>
            <?php if (($backups ?? []) === []): ?>
                <tr><td colspan="4"><div class="empty-inline">Nenhum backup encontrado na pasta configurada.</div></td></tr>
            <?php else: ?>
                <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td><strong><?= h($backup['filename']) ?></strong></td>
                        <td><?= h($backup['created_at']) ?></td>
                        <td><?= h(number_format($backup['size'] / 1048576, 2, ',', '.')) ?> MB</td>
                        <td class="backup-row-actions">
                            <a class="icon-button" href="/configuracoes/backup/baixar/<?= rawurlencode($backup['filename']) ?>" aria-label="Baixar backup <?= h($backup['filename']) ?>" title="Baixar backup">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 17v3h14v-3"/></svg>
                            </a>
                            <form method="post" action="/configuracoes/backup/excluir/<?= rawurlencode($backup['filename']) ?>" data-confirm-backup-delete>
                                <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
                                <input type="hidden" name="confirm_delete" value="1">
                                <button class="icon-button backup-delete-button" type="submit" aria-label="Excluir backup <?= h($backup['filename']) ?>" title="Excluir backup">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M5 7l1 14h12l1-14M9 7V4h6v3"/></svg>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel-heading">
        <div><h2>Backup automático</h2><p>Programe a execução pelo Agendador de Tarefas do Windows, sem depender do navegador.</p></div>
        <button class="button button-primary" type="button" data-backup-modal-open>Configurar backup automático</button>
    </div>
    <div class="notice">
        <strong>Status:</strong> <?= (int) ($backupSchedule['enabled'] ?? 0) === 1 ? 'Programação ativada no NewDOC.' : 'Programação desativada no NewDOC.' ?>
        O Agendador do Windows executa o PHP CLI no servidor mesmo quando nenhum usuário está conectado ao navegador.
    </div>
    <?php if (!empty($backupTaskCommand)): ?>
        <label class="form-field field-wide">
            <span class="field-label">Comando para registrar ou atualizar a tarefa no Windows</span>
            <textarea class="form-input" rows="3" readonly data-copy-select><?= h($backupTaskCommand) ?></textarea>
        </label>
        <p class="muted">Execute este comando no PowerShell do servidor com uma conta que tenha permissão para criar tarefas e acesso ao projeto, banco, arquivo .env e pasta de backup. Ao alterar a programação, execute novamente o comando.</p>
    <?php else: ?>
        <div class="notice">Para ativar a execução automática, configure e salve a programação. Se uma tarefa anterior existir no Windows, desative-a com <code>schtasks.exe /Change /TN "NewDOC Backup" /DISABLE</code>.</div>
    <?php endif; ?>
</section>

<dialog class="backup-config-dialog" data-backup-dialog aria-labelledby="backup-dialog-title">
    <div class="backup-dialog-header">
        <div><span class="eyebrow">AGENDAMENTO</span><h2 id="backup-dialog-title">Configurar backup automático</h2></div>
        <button class="icon-button" type="button" data-backup-modal-close aria-label="Fechar" title="Fechar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <form method="post" action="/configuracoes/backup/programacao" class="form-grid">
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <label class="um-option field-wide">
            <input type="checkbox" name="enabled" value="1" <?= (int) ($backupSchedule['enabled'] ?? 0) === 1 ? 'checked' : '' ?>>
            <span><strong>Ativar backup automático</strong><small>O Windows executará a tarefa conforme a programação salva.</small></span>
        </label>
        <label class="form-field">
            <span class="field-label">Frequência</span>
            <select class="form-input" name="frequency">
                <option value="daily" <?= ($backupSchedule['frequency'] ?? 'daily') === 'daily' ? 'selected' : '' ?>>Diariamente</option>
                <option value="weekly" <?= ($backupSchedule['frequency'] ?? '') === 'weekly' ? 'selected' : '' ?>>Dias específicos da semana</option>
            </select>
        </label>
        <label class="form-field">
            <span class="field-label">Horário</span>
            <input class="form-input" type="time" name="run_time" value="<?= h($backupSchedule['run_time'] ?? '02:00') ?>" required>
        </label>
        <fieldset class="field-wide">
            <legend class="field-label">Dias da semana (para frequência semanal)</legend>
            <div class="settings-choice-grid">
                <?php foreach (['MON' => 'Segunda', 'TUE' => 'Terça', 'WED' => 'Quarta', 'THU' => 'Quinta', 'FRI' => 'Sexta', 'SAT' => 'Sábado', 'SUN' => 'Domingo'] as $day => $label): ?>
                    <label class="um-option"><input type="checkbox" name="days[]" value="<?= h($day) ?>" <?= in_array($day, $backupDays ?? [], true) ? 'checked' : '' ?>><span><strong><?= h($label) ?></strong></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="form-actions field-wide">
            <button class="button button-secondary" type="button" data-backup-modal-close>Cancelar</button>
            <button class="button button-primary" type="submit">Salvar programação</button>
        </div>
    </form>
</dialog>
