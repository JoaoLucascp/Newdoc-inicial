<?php

$title = 'Backup';
$active = 'settings';
$automaticEnabled = (int) ($backupSchedule['enabled'] ?? 0) === 1;
$automaticInfo = 'Programe a execução recorrente no servidor. Status: ' . ($automaticEnabled ? 'Programação ativada no NewDOC.' : 'Programação desativada no NewDOC.')
    . ' O Agendador do Windows executa o PHP CLI no servidor mesmo quando nenhum usuário está conectado ao navegador.'
    . ($automaticEnabled ? '' : ' Para ativar a execução automática, configure e salve a programação.')
    . ' Se uma tarefa anterior existir no Windows, desative-a com schtasks.exe /Change /TN "NewDOC Backup" /DISABLE.';
$manualInfo = 'Cria e verifica um snapshot SQLite e copia os documentos criptografados associados. O backup não inclui arquivos .env, credenciais em texto puro nem CREDENTIALS_KEY. Preserve a chave separadamente em cofre seguro: sem ela, os documentos criptografados não podem ser recuperados.';
$destinationInfo = 'Escolha uma pasta existente em disco local no servidor. O banco de dados permanece no local atual.';
?>
<a class="back-link" href="/configuracoes">← Voltar para configurações</a>
<div class="page-heading">
    <div>
        <h1>Backup</h1>
        <p class="page-subtitle">Gerencie o destino, as cópias de segurança e a execução automática do NewDOC.</p>
    </div>
</div>

<section class="panel backup-combined-panel">
    <div class="panel-heading">
        <div><h2>Definição do backup</h2></div>
    </div>
    <div class="backup-combined-grid">
        <div class="backup-operations-column">
            <div class="backup-operation">
                <div><h3>Backup manual</h3></div>
                <div class="backup-heading-actions">
                    <button class="backup-info" type="button" aria-label="Informações importantes sobre o backup manual" aria-describedby="backup-manual-help" data-tooltip="<?= h($manualInfo) ?>"><span aria-hidden="true">!</span></button>
                    <span class="sr-only" id="backup-manual-help"><?= h($manualInfo) ?></span>
                    <form method="post" action="/configuracoes/backup/agora">
                        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
                        <button class="button button-primary" type="submit">Executar</button>
                    </form>
                </div>
            </div>
            <div class="backup-operation backup-operation-secondary">
                <div><h3>Backup automático</h3></div>
                <div class="backup-heading-actions">
                    <button class="backup-info" type="button" aria-label="Informações sobre a execução automática" aria-describedby="backup-automatic-help" data-tooltip="<?= h($automaticInfo) ?>"><span aria-hidden="true">!</span></button>
                    <span class="sr-only" id="backup-automatic-help"><?= h($automaticInfo) ?></span>
                    <button class="button button-primary" type="button" data-backup-modal-open>Programar</button>
                </div>
            </div>
        </div>
        <form method="post" action="/configuracoes/backup/pasta" class="form-grid backup-destination-form">
            <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
            <label class="form-field field-wide">
                <span class="backup-field-label-row"><span class="field-label">Diretório de destino</span><button class="backup-info" type="button" aria-label="Informações sobre o diretório de destino" aria-describedby="backup-destination-help" data-tooltip="<?= h($destinationInfo) ?>"><span aria-hidden="true">!</span></button><span class="sr-only" id="backup-destination-help"><?= h($destinationInfo) ?></span></span>
                <input class="form-input" type="text" name="backup_path" value="<?= h($backupDirectory !== '' ? $backupDirectory : $backupDirectoryDefault) ?>" maxlength="240" required autocomplete="off" spellcheck="false" placeholder="D:\NewDOC\Backups">
            </label>
            <div class="form-actions field-wide">
                <button class="button button-secondary" type="submit">Salvar</button>
            </div>
        </form>
    </div>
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

<section class="panel backup-panel backup-restore-panel">
    <div class="panel-heading">
        <div><h2>Restauração de backup</h2><p>Valide e restaure um snapshot do NewDOC com os documentos criptografados associados.</p></div>
        <div class="backup-heading-actions">
            <button class="backup-info" type="button" aria-label="Informações importantes sobre a restauração" aria-describedby="backup-restore-help" data-tooltip="A restauração valida integridade, chaves estrangeiras, estrutura e documentos antes de alterar o ambiente. Os documentos precisam ser compatíveis com a CREDENTIALS_KEY atualmente configurada. Antes da troca, o NewDOC cria automaticamente um backup de segurança do banco e dos documentos atuais. Preserve a CREDENTIALS_KEY separadamente: ela não é incluída nos backups."><span aria-hidden="true">!</span></button>
            <span class="sr-only" id="backup-restore-help">Os documentos precisam ser compatíveis com a CREDENTIALS_KEY atual. Antes da troca, é criado um backup de segurança do banco e dos documentos atuais. A chave não é incluída nos backups.</span>
        </div>
    </div>
    <form method="post" action="/configuracoes/backup/restaurar/listar" class="form-grid backup-restore-form">
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <label class="form-field field-wide">
            <span class="field-label">Pasta de origem no servidor</span>
            <input class="form-input" type="text" name="restore_path" value="<?= h($restoreDirectory ?? $backupDirectory) ?>" maxlength="240" required autocomplete="off" spellcheck="false" placeholder="D:\NewDOC\Backups">
        </label>
        <div class="form-actions field-wide">
            <button class="button button-secondary" type="submit">Listar backups</button>
        </div>
    </form>
    <?php if (!empty($restoreError)): ?>
        <div class="alert alert-error" role="alert"><?= h($restoreError) ?></div>
    <?php endif; ?>
    <?php if (($restoreBackups ?? []) !== []): ?>
        <div class="form-grid backup-restore-select">
            <label class="form-field field-wide">
                <span class="field-label">Backup validado</span>
                <select class="form-input" data-restore-select required>
                    <option value="">Selecione um backup íntegro</option>
                    <?php foreach ($restoreBackups as $restoreBackup): ?>
                        <option value="<?= h($restoreBackup['filename']) ?>"><?= h($restoreBackup['filename']) ?> · <?= h($restoreBackup['created_at']) ?> · <?= h(number_format($restoreBackup['size'] / 1048576, 2, ',', '.')) ?> MB · <?= (int) $restoreBackup['documents'] ?> documento(s)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="form-actions field-wide">
                <button class="button button-danger" type="button" data-restore-open data-restore-directory="<?= h($restoreDirectory ?? '') ?>">Restaurar</button>
            </div>
        </div>
    <?php endif; ?>
</section>

<dialog class="backup-config-dialog" data-restore-dialog aria-labelledby="restore-dialog-title">
    <div class="backup-dialog-header">
        <div><span class="eyebrow">OPERAÇÃO CRÍTICA</span><h2 id="restore-dialog-title">Confirmar restauração</h2></div>
        <button class="icon-button" type="button" data-restore-close aria-label="Fechar" title="Fechar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <p>O banco de dados e os documentos atuais serão substituídos. Um backup de segurança será criado automaticamente antes da operação.</p>
    <p><strong>Backup selecionado:</strong> <span data-restore-filename-label></span></p>
    <form method="post" action="/configuracoes/backup/restaurar" class="form-grid" data-restore-form>
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <input type="hidden" name="restore_path" value="<?= h($restoreDirectory ?? '') ?>">
        <input type="hidden" name="restore_filename" value="">
        <label class="form-field field-wide">
            <span class="field-label">Digite RESTAURAR para confirmar</span>
            <input class="form-input" type="text" name="restore_confirmation" required pattern="RESTAURAR" autocomplete="off" spellcheck="false">
        </label>
        <div class="form-actions field-wide">
            <button class="button button-secondary" type="button" data-restore-close>Cancelar</button>
            <button class="button button-danger" type="submit">Confirmar restauração</button>
        </div>
    </form>
</dialog>

<dialog class="backup-config-dialog" data-backup-dialog aria-labelledby="backup-dialog-title">
    <div class="backup-dialog-header">
        <div><span class="eyebrow">AGENDAMENTO</span><h2 id="backup-dialog-title">Backup automático</h2></div>
        <button class="icon-button" type="button" data-backup-modal-close aria-label="Fechar" title="Fechar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <form method="post" action="/configuracoes/backup/programacao" class="form-grid">
        <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
        <label class="um-option field-wide">
            <input type="checkbox" name="enabled" value="1" <?= $automaticEnabled ? 'checked' : '' ?>>
            <span><strong>Ativar backup automático</strong><small>A tarefa será registrada ou desativada diretamente no Agendador do Windows.</small></span>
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
