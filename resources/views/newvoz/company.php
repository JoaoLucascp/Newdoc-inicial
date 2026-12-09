<?php
/** @var array $company */
/** @var array $lines */
/** @var bool $canView */
/** @var bool $canAdd */
/** @var bool $canEdit */
/** @var bool $canDelete */
?>
<div class="nv-page">
    <nav class="nv-crumbs" aria-label="Trilha de navegação">
        <a href="/">Início</a>
        <span aria-hidden="true">/</span>
        <a href="/empresas">Empresas</a>
        <span aria-hidden="true">/</span>
        <a href="/empresas/<?= (int) $company['id'] ?>"><?= htmlspecialchars((string) $company['name'], ENT_QUOTES, 'UTF-8') ?></a>
        <span aria-hidden="true">/</span>
        <span aria-current="page">Newvoz</span>
    </nav>
    <header class="nv-head">
        <div>
            <h1>Linhas Newvoz</h1>
            <p>Documentação de linhas fixas e informações contratuais de <?= htmlspecialchars((string) $company['name'], ENT_QUOTES, 'UTF-8') ?>.</p>
        </div>
        <?php if ($canAdd): ?>
        <button class="nv-add" type="button" data-dialog-open="nv-new-line">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            Adicionar linha
        </button>
        <?php endif; ?>
    </header>
    <section class="nv-card" aria-labelledby="nv-lines-title">
        <div class="nv-card-head">
            <h2 id="nv-lines-title">Linhas cadastradas</h2>
            <span class="nv-count"><?= count($lines) ?> linha(s)</span>
        </div>
        <?php if ($lines === []): ?>
            <p class="nv-note">Nenhuma linha cadastrada.</p>
        <?php else: ?>
        <div class="nv-table-wrap">
            <table class="nv-table">
                <thead>
                    <tr>
                        <th>Telefone</th>
                        <th>Ramal</th>
                        <th>Operadora</th>
                        <th>Plano</th>
                        <th>Limite</th>
                        <th>Vencimento</th>
                        <th>Status</th>
                        <?php if ($canEdit || $canDelete): ?><th class="nv-actions-col">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $line['phone_number'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['extension'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['carrier'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['plan'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $line['minute_limit'] === null ? '' : (int) $line['minute_limit'] ?></td>
                        <td><?= htmlspecialchars((string) ($line['due_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="nv-status nv-status-<?= htmlspecialchars((string) $line['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $line['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                        <?php if ($canEdit || $canDelete): ?>
                        <td class="nv-actions-col">
                            <div class="nv-actions-cell">
                                <?php if ($canEdit): ?>
                                <button class="nv-icon nv-icon-edit" type="button" data-dialog-open="nv-edit-line-<?= (int) $line['id'] ?>" aria-label="Editar linha" title="Editar linha">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                </button>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                <form class="nv-inline" action="/newvoz/<?= (int) $line['id'] ?>/excluir" method="post" data-confirm="Excluir esta linha permanentemente? Esta ação não pode ser desfeita.">
                                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <button class="nv-icon nv-icon-danger" type="submit" aria-label="Excluir linha" title="Excluir linha">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/></svg>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php if ($canAdd): ?>
    <dialog id="nv-new-line" class="nv-dialog">
        <form method="post" action="/empresas/<?= (int) $company['id'] ?>/newvoz">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">
            <h2>Nova linha</h2>
            <label class="nv-field"><span>Número telefônico *</span><input class="nv-input" name="phone_number" required maxlength="40"></label>
            <label class="nv-field"><span>Ramal</span><input class="nv-input" name="extension" maxlength="40"></label>
            <label class="nv-field"><span>Operadora</span><input class="nv-input" name="carrier" maxlength="120"></label>
            <label class="nv-field"><span>Plano</span><input class="nv-input" name="plan" maxlength="160"></label>
            <label class="nv-field"><span>Limite de minutos</span><input class="nv-input" name="minute_limit" type="number" min="0"></label>
            <label class="nv-field"><span>Vencimento</span><input class="nv-input" name="due_date" type="date"></label>
            <label class="nv-field"><span>Status</span>
                <select class="nv-select" name="status">
                    <option value="ativo">Ativo</option>
                    <option value="inativo">Inativo</option>
                    <option value="cancelado">Cancelado</option>
                </select>
            </label>
            <label class="nv-field nv-wide"><span>Observações</span><textarea class="nv-textarea" name="notes" rows="3" maxlength="2000"></textarea></label>
            <div class="nv-dialog-actions">
                <button type="button" class="nv-btn nv-btn-quiet" data-dialog-close>Cancelar</button>
                <button type="submit" class="nv-btn nv-btn-primary">Salvar linha</button>
            </div>
        </form>
    </dialog>
    <?php endif; ?>
    <?php if ($canEdit): ?>
    <?php foreach ($lines as $line): ?>
    <dialog id="nv-edit-line-<?= (int) $line['id'] ?>" class="nv-dialog">
        <form method="post" action="/newvoz/<?= (int) $line['id'] ?>">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">
            <h2>Editar linha</h2>
            <label class="nv-field"><span>Número telefônico *</span><input class="nv-input" name="phone_number" required maxlength="40" value="<?= htmlspecialchars((string) $line['phone_number'], ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="nv-field"><span>Ramal</span><input class="nv-input" name="extension" maxlength="40" value="<?= htmlspecialchars((string) ($line['extension'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="nv-field"><span>Operadora</span><input class="nv-input" name="carrier" maxlength="120" value="<?= htmlspecialchars((string) ($line['carrier'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="nv-field"><span>Plano</span><input class="nv-input" name="plan" maxlength="160" value="<?= htmlspecialchars((string) ($line['plan'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="nv-field"><span>Limite de minutos</span><input class="nv-input" name="minute_limit" type="number" min="0" value="<?= $line['minute_limit'] === null ? '' : (int) $line['minute_limit'] ?>"></label>
            <label class="nv-field"><span>Vencimento</span><input class="nv-input" name="due_date" type="date" value="<?= htmlspecialchars((string) ($line['due_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="nv-field"><span>Status</span>
                <select class="nv-select" name="status">
                    <?php foreach (['ativo', 'inativo', 'cancelado'] as $status): ?>
                    <option value="<?= $status ?>" <?= $line['status'] === $status ? 'selected' : '' ?>><?= ucfirst($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="nv-field nv-wide"><span>Observações</span><textarea class="nv-textarea" name="notes" rows="3" maxlength="2000"><?= htmlspecialchars((string) ($line['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea></label>
            <div class="nv-dialog-actions">
                <button type="button" class="nv-btn nv-btn-quiet" data-dialog-close>Cancelar</button>
                <button type="submit" class="nv-btn nv-btn-primary">Salvar alterações</button>
            </div>
        </form>
    </dialog>
    <?php endforeach; ?>
    <?php endif; ?>
</div>
