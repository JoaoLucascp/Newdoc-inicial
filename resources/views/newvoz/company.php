<?php

use NewDoc\\Csrf;

$title = 'Newvoz · ' . $company['name'];
$active = 'companies';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'cancelado' => 'Cancelado'];
$statusClasses = ['ativo' => 'status-ativo', 'inativo' => 'status-inativo', 'cancelado' => 'status-muted'];
$base = '/empresas/' . (int) $company['id'] . '/newvoz';
$renderFields = static function (array $line, string $suffix = '') use ($statusLabels): void {
    $value = static fn (string $key, string $default = ''): string => (string) ($line[$key] ?? $default);
    $portability = $value('portability_scheduled_at');
    if ($portability !== '') {
        $portability = str_replace(' ', 'T', substr($portability, 0, 16));
    }
    ?>
    <div class="newvoz-form-section form-wide">
        <h3>Dados da linha</h3>
        <div class="form-grid newvoz-fields">
            <label class="form-field">Número telefônico *
                <input class="form-input" name="phone_number" required maxlength="40" value="<?= h($value('phone_number')) ?>"></label>
            <label class="form-field">Ramal
                <input class="form-input" name="extension" maxlength="40" value="<?= h($value('extension')) ?>"></label>
            <label class="form-field">Operadora
                <input class="form-input" name="carrier" maxlength="120" value="<?= h($value('carrier')) ?>"></label>
            <label class="form-field">Plano
                <input class="form-input" name="plan" maxlength="160" value="<?= h($value('plan')) ?>"></label>
            <label class="form-field">Limite de minutos
                <input class="form-input" name="minute_limit" type="number" min="0" step="1" value="<?= h($value('minute_limit')) ?>"></label>
            <label class="form-field">Vencimento
                <input class="form-input" name="due_date" type="date" value="<?= h($value('due_date')) ?>"></label>
            <label class="form-field">Status
                <select class="form-select" name="status">
                    <?php foreach ($statusLabels as $status => $label): ?>
                        <option value="<?= h($status) ?>"<?= $value('status', 'ativo') === $status ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <label class="form-field">Canais
                <input class="form-input" name="channels" type="number" min="0" max="<?= h((string) PHP_INT_MAX) ?>" step="1" inputmode="numeric" value="<?= h($value('channels')) ?>" placeholder="Informe a quantidade"></label>
            <label class="form-field form-wide">Observações
                <textarea class="form-input" name="notes" rows="2" maxlength="2000"><?= h($value('notes')) ?></textarea></label>
        </div>
    </div>
    <div class="newvoz-form-section form-wide">
        <h3>Dados de autenticação SIP / portabilidade</h3>
        <div class="form-grid newvoz-fields">
            <label class="form-field">Data/hora da portabilidade agendada
                <input class="form-input" name="portability_scheduled_at" type="datetime-local" value="<?= h($portability) ?>"></label>
            <label class="form-field">Número do tronco
                <input class="form-input" name="trunk_number" maxlength="40" value="<?= h($value('trunk_number')) ?>"></label>
            <label class="form-field">Servidor
                <input class="form-input" name="sip_server" maxlength="255" value="<?= h($value('sip_server')) ?>" placeholder="sip.newtel.com.br"></label>
            <label class="form-field">Porta
                <input class="form-input" name="sip_port" type="number" min="1" max="65535" step="1" value="<?= h($value('sip_port')) ?>" placeholder="5060"></label>
            <label class="form-field">Login
                <input class="form-input" name="sip_login" maxlength="160" value="<?= h($value('sip_login')) ?>"></label>
            <label class="form-field">Senha SIP
                <input class="form-input" name="sip_password" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= !empty($line['has_sip_password']) ? 'Senha cadastrada — deixe vazio para manter' : 'Informe a senha' ?>">
                <?php if (!empty($line['has_sip_password'])): ?><small class="field-help">Credencial armazenada criptografada. Não é exibida nesta tela.</small><?php endif; ?>
            </label>
            <label class="form-field">Codec principal
                <input class="form-input" name="primary_codec" maxlength="80" value="<?= h($value('primary_codec', 'G.729')) ?>"></label>
            <label class="form-field">Codec secundário
                <input class="form-input" name="secondary_codec" maxlength="80" value="<?= h($value('secondary_codec', 'G.711 alaw')) ?>"></label>
            <label class="form-field form-wide">Números portados ou range DDR
                <textarea class="form-input" name="ported_numbers" rows="3" maxlength="10000" placeholder="Informe os números portados ou o range DDR"><?= h($value('ported_numbers')) ?></textarea></label>
        </div>
    </div>
    <?php
};
?>
<div class="page-heading">
    <div>
        <a class="back-link" href="/empresas/<?= h($company['id']) ?>">← Voltar à empresa</a>
        <h1><?= h($company['name']) ?></h1>
        <p class="page-subtitle">Linhas telefônicas e informações contratuais.</p>
    </div>
    <?php if ($canAdd): ?>
        <div class="newvoz-heading-actions">
            <button class="button button-primary" type="button" data-newvoz-open="create">Nova linha</button>
            <button class="backup-info" type="button" aria-label="Informação sobre campos obrigatórios"
                data-tooltip="Somente o número telefônico é obrigatório. Os demais campos podem ser preenchidos ou atualizados posteriormente.">!</button>
        </div>
    <?php endif; ?>
</div>

<?php if ($canAdd): ?>
<dialog class="newvoz-dialog" data-newvoz-dialog="create" aria-labelledby="newvoz-create-title">
    <div class="newvoz-dialog-heading">
        <div><span class="eyebrow">CADASTRO NEWVOZ</span><h2 id="newvoz-create-title">Nova linha</h2></div>
        <button class="button button-secondary" type="button" data-newvoz-close>Fechar</button>
    </div>
    <form class="form-grid newvoz-dialog-form" action="<?= h($base) ?>" method="post">
        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
        <?php $renderFields([]); ?>
        <div class="form-actions form-wide">
            <button class="button button-quiet" type="button" data-newvoz-close>Cancelar</button>
            <button class="button button-primary" type="submit">Adicionar</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<section class="panel">
    <div class="panel-heading"><div><h2>Linhas Newvoz</h2><p>Linhas ativas, inativas e canceladas desta empresa.</p></div></div>
    <?php if ($lines === []): ?>
        <div class="empty-state compact-empty"><strong>Nenhuma linha cadastrada</strong>
            <p>Cadastre as linhas telefônicas contratadas por esta empresa.</p>
            <?php if ($canAdd): ?><button class="button button-secondary" type="button" data-newvoz-open="create">Cadastrar linha</button><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="list-meta"><span><strong><?= h(count($lines)) ?></strong> <?= count($lines) === 1 ? 'linha' : 'linhas' ?></span></div>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Telefone</th><th>Ramal</th><th>Operadora</th><th>Plano</th><th>Canais</th><th>Vencimento</th><th>Status</th><?php if ($canEdit || $canDelete): ?><th>Ações</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($lines as $line): ?>
                <tr>
                    <td><strong><?= h($line['phone_number']) ?></strong></td>
                    <td><?= h($line['extension'] ?: '—') ?></td>
                    <td><?= h($line['carrier'] ?: '—') ?></td>
                    <td><?= h($line['plan'] ?: '—') ?></td>
                    <td><?= $line['channels'] === null ? '—' : h($line['channels']) ?></td>
                    <td><?= $line['due_date'] ? h(date('d/m/Y', strtotime((string) $line['due_date']))) : '—' ?></td>
                    <td><span class="status-badge <?= h($statusClasses[$line['status']] ?? 'status-muted') ?>"><span></span><?= h($statusLabels[$line['status']] ?? $line['status']) ?></span></td>
                    <?php if ($canEdit || $canDelete): ?>
                    <td class="newvoz-row-actions">
                        <?php if ($canEdit): ?>
                            <button class="button button-quiet" type="button" data-newvoz-open="edit-<?= h($line['id']) ?>">Editar</button>
                        <?php endif; ?>
                        <?php if ($canDelete): ?>
                            <form action="/newvoz/<?= h($line['id']) ?>/excluir" method="post" onsubmit="return window.confirm('Excluir esta linha Newvoz?')">
                                <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                <button class="button button-quiet" type="submit">Excluir</button>
                            </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php if ($canEdit): ?>
                <dialog class="newvoz-dialog" data-newvoz-dialog="edit-<?= h($line['id']) ?>" aria-labelledby="newvoz-edit-title-<?= h($line['id']) ?>">
                    <div class="newvoz-dialog-heading">
                        <div><span class="eyebrow">ATUALIZAÇÃO NEWVOZ</span><h2 id="newvoz-edit-title-<?= h($line['id']) ?>">Editar linha <?= h($line['phone_number']) ?></h2></div>
                        <button class="button button-secondary" type="button" data-newvoz-close>Fechar</button>
                    </div>
                    <form class="form-grid newvoz-dialog-form" action="/newvoz/<?= h($line['id']) ?>" method="post">
                        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                        <?php $renderFields($line); ?>
                        <div class="form-actions form-wide">
                            <button class="button button-quiet" type="button" data-newvoz-close>Cancelar</button>
                            <button class="button button-primary" type="submit">Salvar alterações</button>
                        </div>
                    </form>
                </dialog>
                <?php endif; ?>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
