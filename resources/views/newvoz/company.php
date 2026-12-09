<?php

use NewDoc\Csrf;

$title = 'Newvoz · ' . $company['name'];
$active = 'companies';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'cancelado' => 'Cancelado'];
$statusClasses = ['ativo' => 'status-ativo', 'inativo' => 'status-inativo', 'cancelado' => 'status-muted'];
$base = '/empresas/' . (int) $company['id'] . '/newvoz';
$param = static fn (string $key): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
$editing = null;
$deleting = null;
foreach ($lines as $candidate) {
    if ($canEdit && (string) $candidate['id'] === $param('editar')) {
        $editing = $candidate;
    }
    if ($canDelete && (string) $candidate['id'] === $param('excluir')) {
        $deleting = $candidate;
    }
}
$creating = $canAdd && $param('nova') !== '';
$formLine = $editing ?? [];
$formAction = $editing !== null ? '/newvoz/' . (int) $editing['id'] : $base;
?>
<div class="page-heading">
    <div><a class="back-link" href="/empresas/<?= h($company['id']) ?>">← Voltar à empresa</a>
        <span class="eyebrow">NEWVOZ · EMPRESA #<?= h($company['id']) ?></span>
        <h1><?= h($company['name']) ?></h1><p class="page-subtitle">Linhas telefônicas e informações contratuais.</p></div>
    <?php if ($canAdd): ?><a class="button button-primary" href="<?= h($base) ?>?nova=1">Adicionar linha</a><?php endif; ?>
</div>
<?php if ($creating || $editing !== null): ?>
<section class="panel">
    <div class="panel-heading"><div><h2><?= $editing !== null ? 'Editar linha' : 'Nova linha' ?></h2><p>Somente o número telefônico é obrigatório.</p></div></div>
    <form class="form-grid" action="<?= h($formAction) ?>" method="post">
        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
        <label class="form-field">Número telefônico *
            <input class="form-input" name="phone_number" required maxlength="40" value="<?= h($formLine['phone_number'] ?? '') ?>"></label>
        <label class="form-field">Ramal
            <input class="form-input" name="extension" maxlength="40" value="<?= h($formLine['extension'] ?? '') ?>"></label>
        <label class="form-field">Operadora
            <input class="form-input" name="carrier" maxlength="120" value="<?= h($formLine['carrier'] ?? '') ?>"></label>
        <label class="form-field">Plano
            <input class="form-input" name="plan" maxlength="160" value="<?= h($formLine['plan'] ?? '') ?>"></label>
        <label class="form-field">Limite de minutos
            <input class="form-input" name="minute_limit" type="number" min="0" value="<?= h($formLine['minute_limit'] ?? '') ?>"></label>
        <label class="form-field">Vencimento
            <input class="form-input" name="due_date" type="date" value="<?= h($formLine['due_date'] ?? '') ?>"></label>
        <label class="form-field">Status
            <select class="form-select" name="status">
                <?php foreach ($statusLabels as $value => $label): ?>
                    <option value="<?= h($value) ?>"<?= ($formLine['status'] ?? 'ativo') === $value ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select></label>
        <label class="form-field form-wide">Observações
            <textarea class="form-input" name="notes" rows="3" maxlength="2000"><?= h($formLine['notes'] ?? '') ?></textarea></label>
        <div class="form-actions form-wide">
            <a class="button button-quiet" href="<?= h($base) ?>">Cancelar</a>
            <button class="button button-primary" type="submit">Salvar</button>
        </div>
    </form>
</section>
<?php endif; ?>
<?php if ($deleting !== null): ?>
<section class="panel">
    <div class="panel-heading"><div><h2>Excluir linha</h2><p>Confirme a exclusão da linha <?= h($deleting['phone_number']) ?>. Esta ação não pode ser desfeita.</p></div></div>
    <form class="form-grid" action="/newvoz/<?= h($deleting['id']) ?>/excluir" method="post">
        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
        <div class="form-actions form-wide">
            <a class="button button-quiet" href="<?= h($base) ?>">Cancelar</a>
            <button class="button button-primary" type="submit">Excluir definitivamente</button>
        </div>
    </form>
</section>
<?php endif; ?>
<section class="panel">
    <div class="panel-heading"><div><h2>Linhas Newvoz</h2><p>Linhas ativas, inativas e canceladas desta empresa.</p></div></div>
    <?php if ($lines === []): ?>
        <div class="empty-state compact-empty"><strong>Nenhuma linha cadastrada</strong>
            <p>Cadastre as linhas telefônicas contratadas por esta empresa.</p>
            <?php if ($canAdd): ?><a class="button button-secondary" href="<?= h($base) ?>?nova=1">Cadastrar linha</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="list-meta"><span><strong><?= h(count($lines)) ?></strong> <?= count($lines) === 1 ? 'linha' : 'linhas' ?></span></div>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Telefone</th><th>Ramal</th><th>Operadora</th><th>Plano</th><th>Limite</th><th>Vencimento</th><th>Status</th><?php if ($canEdit || $canDelete): ?><th></th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($lines as $line): ?>
                <tr>
                    <td><strong><?= h($line['phone_number']) ?></strong></td>
                    <td><?= h($line['extension'] ?: '—') ?></td>
                    <td><?= h($line['carrier'] ?: '—') ?></td>
                    <td><?= h($line['plan'] ?: '—') ?></td>
                    <td><?= $line['minute_limit'] === null ? '—' : h($line['minute_limit']) ?></td>
                    <td><?= $line['due_date'] ? h(date('d/m/Y', strtotime((string) $line['due_date']))) : '—' ?></td>
                    <td><span class="status-badge <?= h($statusClasses[$line['status']] ?? 'status-muted') ?>"><span></span><?= h($statusLabels[$line['status']] ?? $line['status']) ?></span></td>
                    <?php if ($canEdit || $canDelete): ?>
                    <td>
                        <?php if ($canEdit): ?><a class="button button-quiet" href="<?= h($base) ?>?editar=<?= h($line['id']) ?>">Editar</a><?php endif; ?>
                        <?php if ($canDelete): ?><a class="button button-quiet" href="<?= h($base) ?>?excluir=<?= h($line['id']) ?>">Excluir</a><?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>

