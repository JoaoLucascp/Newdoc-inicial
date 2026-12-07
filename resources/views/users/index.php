<?php

use NewDoc\Controllers\UserController;

$title = 'Usuários';
$active = 'settings';
$roleLabels = UserController::ROLE_LABELS;
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $letters = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $letters .= mb_strtoupper(mb_substr($part, 0, 1));
    }

    return $letters !== '' ? $letters : '?';
};
$formatDate = static fn (string $value): string => date('d/m/Y H:i', (int) strtotime($value));
$queryParams = array_filter(
    ['q' => $filters['q'], 'role' => $filters['role'], 'status' => $filters['status']],
    static fn (string $value): bool => $value !== ''
);
?>
<a class="back-link" href="/configuracoes">← Voltar para configurações</a>
<div class="page-heading">
    <div>
        <span class="eyebrow">CONFIGURAÇÕES · ACESSOS</span>
        <h1>Usuários</h1>
        <p class="page-subtitle">Controle quem acessa o NewDOC e com qual perfil.</p>
    </div>
    <div class="page-actions">
        <a class="button button-primary" href="/usuarios/novo"><span class="button-plus">+</span> Novo usuário</a>
    </div>
</div>

<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="um-summary">
    <div class="um-stat">
        <span class="metric-icon icon-blue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
        <div><strong data-stat="total"><?= h($summary['total']) ?></strong><span class="um-stat-label">Total de usuários</span></div>
    </div>
    <div class="um-stat">
        <span class="metric-icon icon-green"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg></span>
        <div><strong data-stat="active"><?= h($summary['active_count']) ?></strong><span class="um-stat-label">Ativos</span></div>
    </div>
    <div class="um-stat">
        <span class="metric-icon icon-amber"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/></svg></span>
        <div><strong data-stat="inactive"><?= h($summary['inactive_count']) ?></strong><span class="um-stat-label">Inativos</span></div>
    </div>
    <div class="um-stat">
        <span class="metric-icon icon-purple"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/></svg></span>
        <div><strong data-stat="admins"><?= h($summary['admin_count']) ?></strong><span class="um-stat-label">Administradores ativos</span></div>
    </div>
</div>

<section class="panel">
    <form class="filter-bar" action="/usuarios" method="get">
        <label class="filter-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
            <span class="sr-only">Buscar usuário</span>
            <input type="search" name="q" value="<?= h($filters['q']) ?>" maxlength="100" placeholder="Buscar por nome ou e-mail">
        </label>
        <label class="sr-only" for="filter-role">Perfil</label>
        <select class="form-select filter-select" id="filter-role" name="role">
            <option value="">Todos os perfis</option>
            <?php foreach ($roleLabels as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $filters['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="filter-status">Status</label>
        <select class="form-select filter-select" id="filter-status" name="status">
            <option value="">Todos os status</option>
            <option value="ativo" <?= $filters['status'] === 'ativo' ? 'selected' : '' ?>>Ativo</option>
            <option value="inativo" <?= $filters['status'] === 'inativo' ? 'selected' : '' ?>>Inativo</option>
        </select>
        <button class="button button-secondary" type="submit">Filtrar</button>
        <?php if ($queryParams !== []): ?><a class="button button-quiet" href="/usuarios">Limpar</a><?php endif; ?>
    </form>
    <div class="list-meta">
        <span><strong><?= h($total) ?></strong> <?= $total === 1 ? 'usuário encontrado' : 'usuários encontrados' ?></span>
        <span>O último administrador ativo não pode ser desativado nem rebaixado.</span>
    </div>

    <?php if ($users === []): ?>
        <div class="empty-state compact-empty">
            <span class="empty-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg></span>
            <strong>Nenhum usuário encontrado</strong>
            <p>Ajuste a busca ou os filtros, ou cadastre um novo usuário.</p>
            <a class="button button-secondary" href="/usuarios/novo">Novo usuário</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr><th>Usuário</th><th>Perfil</th><th>Status</th><th>Último acesso</th><th>Atualizado</th><th><span class="sr-only">Ações</span></th></tr>
                </thead>
                <tbody>
                <?php foreach ($users as $row): ?>
                    <?php
                    $rowId = (int) $row['id'];
                    $isActive = (int) $row['active'] === 1;
                    $isSelf = $rowId === (int) $currentUserId;
                    ?>
                    <tr>
                        <td>
                            <div class="um-user">
                                <span class="um-avatar <?= $isActive ? '' : 'is-inactive' ?>" aria-hidden="true"><?= h($initials((string) $row['name'])) ?></span>
                                <span>
                                    <span class="um-user-name"><?= h($row['name']) ?><?php if ($isSelf): ?><span class="um-you">Você</span><?php endif; ?></span>
                                    <span class="um-user-email"><?= h($row['email']) ?></span>
                                </span>
                            </div>
                        </td>
                        <td><span class="status-badge role-<?= h($row['role']) ?>"><span></span><?= h($roleLabels[$row['role']] ?? $row['role']) ?></span></td>
                        <td>
                            <span class="status-badge status-<?= $isActive ? 'ativo' : 'inativo' ?>"><span></span><?= $isActive ? 'Ativo' : 'Inativo' ?></span>
                            <?php if ((int) $row['must_change_password'] === 1): ?><small>Troca de senha pendente</small><?php endif; ?>
                        </td>
                        <td><?= $row['last_login'] !== null ? h($formatDate((string) $row['last_login'])) : 'Nunca acessou' ?></td>
                        <td><?= h($formatDate((string) $row['updated_at'])) ?></td>
                        <td>
                            <div class="um-actions">
                                <a class="button button-secondary button-small" href="/usuarios/<?= h($rowId) ?>/editar">Editar</a>
                                <a class="button button-secondary button-small" href="/usuarios/<?= h($rowId) ?>/senha">Redefinir senha</a>
                                <form method="post" action="/usuarios/<?= h($rowId) ?>/status">
                                    <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
                                    <button class="button button-small <?= $isActive ? 'button-danger-quiet' : 'button-success-quiet' ?>" type="submit"
                                        <?= $isSelf && $isActive ? 'disabled title="Você não pode desativar o próprio usuário"' : '' ?>><?= $isActive ? 'Desativar' : 'Ativar' ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <nav class="pagination" aria-label="Paginação">
                <span>Página <?= h($page) ?> de <?= h($pages) ?></span>
                <div>
                    <?php if ($page > 1): ?><a class="button button-quiet" href="/usuarios?<?= h(http_build_query($queryParams + ['page' => $page - 1])) ?>">Anterior</a><?php endif; ?>
                    <?php if ($page < $pages): ?><a class="button button-quiet" href="/usuarios?<?= h(http_build_query($queryParams + ['page' => $page + 1])) ?>">Próxima</a><?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
