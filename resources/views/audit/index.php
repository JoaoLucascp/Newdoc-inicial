<?php

$title = 'Auditoria';
$active = 'audit';
?>
<div class="page-heading">
    <div><span class="eyebrow">RASTREABILIDADE</span><h1>Auditoria</h1>
        <p class="page-subtitle">Histórico de ações por usuário, empresa, tabela, ação e período. Valores sensíveis são omitidos.</p></div>
</div>
<section class="panel">
    <form class="audit-filters" action="/auditoria" method="get" role="search">
        <label class="filter-search audit-query">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <span class="sr-only">Buscar na auditoria</span>
            <input type="search" name="q" value="<?= h($filters['q']) ?>" placeholder="Buscar por usuário, registro, campo ou empresa" maxlength="200">
        </label>
        <label class="audit-filter"><span>Usuário</span>
            <select name="user_id"><option value="">Todos</option>
                <?php foreach ($users as $user): ?><option value="<?= h($user['id']) ?>" <?= $filters['user_id'] === (string) $user['id'] ? 'selected' : '' ?>><?= h($user['name']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="audit-filter"><span>Empresa</span>
            <select name="company_id"><option value="">Todas</option>
                <?php foreach ($companies as $company): ?><option value="<?= h($company['id']) ?>" <?= $filters['company_id'] === (string) $company['id'] ? 'selected' : '' ?>><?= h($company['name']) ?> · #<?= h($company['id']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="audit-filter"><span>Tabela</span>
            <select name="table_name"><option value="">Todas</option>
                <?php foreach ($tables as $table): ?><option value="<?= h($table) ?>" <?= $filters['table_name'] === $table ? 'selected' : '' ?>><?= h($table) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="audit-filter"><span>Ação</span>
            <select name="action"><option value="">Todas</option>
                <?php foreach ($actionLabels as $value => $label): ?><option value="<?= h($value) ?>" <?= $filters['action'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="audit-filter"><span>De</span><input type="date" name="date_from" value="<?= h($filters['date_from']) ?>"></label>
        <label class="audit-filter"><span>Até</span><input type="date" name="date_to" value="<?= h($filters['date_to']) ?>"></label>
        <div class="audit-filter-actions">
            <button class="button button-secondary" type="submit">Aplicar filtros</button>
            <?php if ($filtered): ?><a class="button button-quiet" href="/auditoria">Limpar</a><?php endif; ?>
        </div>
    </form>
    <div class="list-meta"><span><strong><?= h($total) ?></strong> eventos registrados</span><span>Logs são somente leitura. Senhas, tokens e credenciais não são exibidos.</span></div>
    <?php if ($events === []): ?><div class="empty-state compact-empty"><strong>Nenhum evento encontrado</strong><p>Nenhum evento corresponde à busca ou aos filtros informados. Ajuste os filtros ou limpe a busca.</p></div>
    <?php else: ?><div class="table-wrap"><table class="data-table">
        <thead><tr><th>Data e hora</th><th>Usuário</th><th>Ação</th><th>Registro</th><th>Campo</th><th>Valores</th><th>Empresa</th><th>Origem</th></tr></thead>
        <tbody><?php foreach ($events as $event): ?><tr>
            <td><?= h(date('d/m/Y H:i:s', strtotime($event['created_at']))) ?></td>
            <td><?= h($event['user_name'] ?? 'Sistema') ?></td>
            <td><span class="action-tag"><?= h($actionLabels[$event['action']] ?? ucfirst($event['action'])) ?></span></td>
            <td><?= h($event['table_name']) ?><?= $event['record_id'] ? ' #' . h($event['record_id']) : '' ?></td>
            <td><?= h($event['sensitive_field'] ? $sensitiveLabel : ($event['field_name'] ?? '—')) ?></td>
            <td><?php if ($event['sensitive_field']): ?><span>Ocultos</span>
                <?php elseif ($event['old_value'] !== null || $event['new_value'] !== null): ?>
                    <?= h($event['old_value'] ?? '—') ?> → <?= h($event['new_value'] ?? '—') ?>
                <?php else: ?>—<?php endif; ?></td>
            <td><?php if ($event['company_id']): ?><a class="text-link" href="/empresas/<?= h($event['company_id']) ?>"><?= h($event['company_name']) ?> · #<?= h($event['company_id']) ?></a><?php else: ?>—<?php endif; ?></td>
            <td><?= h($event['ip_address'] ?? '—') ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($pages > 1): ?><nav class="pagination" aria-label="Paginação">
        <span>Página <?= h($page) ?> de <?= h($pages) ?></span><div>
            <?php if ($page > 1): ?><a class="button button-quiet" href="/auditoria?<?= h(http_build_query($filters + ['page' => $page - 1])) ?>">Anterior</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="button button-quiet" href="/auditoria?<?= h(http_build_query($filters + ['page' => $page + 1])) ?>">Próxima</a><?php endif; ?>
        </div>
    </nav><?php endif; ?>
    <?php endif; ?>
</section>