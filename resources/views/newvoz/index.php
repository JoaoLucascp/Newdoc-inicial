<?php

$title = 'Newvoz';
$active = 'newvoz';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'cancelado' => 'Cancelado'];
$statusClasses = ['ativo' => 'status-ativo', 'inativo' => 'status-inativo', 'cancelado' => 'status-muted'];
?>
<div class="page-heading">
    <div><span class="eyebrow">SERVIÇO DE TELEFONIA</span><h1>Newvoz</h1>
        <p class="page-subtitle">Consulte linhas telefônicas, operadoras, planos e vencimentos.</p></div>
    <?php if ($canAdd): ?><a class="button button-primary" href="/empresas">Selecionar empresa</a><?php endif; ?>
</div>
<section class="panel">
    <form class="filter-bar" action="/newvoz" method="get">
        <label class="filter-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
            <span class="sr-only">Buscar telefone, empresa ou operadora</span>
            <input type="search" name="q" value="<?= h($query) ?>" maxlength="160" placeholder="Telefone, empresa ou operadora">
        </label>
        <button class="button button-secondary" type="submit">Buscar</button>
        <?php if ($query !== ''): ?><a class="button button-quiet" href="/newvoz">Limpar</a><?php endif; ?>
    </form>
    <div class="list-meta"><span><strong><?= h($total) ?></strong> <?= $total === 1 ? 'linha' : 'linhas' ?></span></div>
    <?php if ($lines === []): ?>
        <div class="empty-state compact-empty"><strong>Nenhuma linha Newvoz encontrada</strong>
            <p>Cadastre uma empresa e adicione as linhas telefônicas correspondentes.</p>
            <?php if ($canAdd): ?><a class="button button-secondary" href="/empresas">Ver empresas</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Telefone</th><th>Empresa</th><th>Ramal</th><th>Operadora</th><th>Plano</th><th>Vencimento</th><th>Status</th><th></th></tr></thead>
            <tbody><?php foreach ($lines as $line): ?>
                <tr>
                    <td><a class="table-primary-link" href="/empresas/<?= h($line['company_id']) ?>/newvoz"><?= h($line['phone_number']) ?></a></td>
                    <td><a href="/empresas/<?= h($line['company_id']) ?>"><?= h($line['company_name']) ?></a></td>
                    <td><?= h($line['extension'] ?: '—') ?></td>
                    <td><?= h($line['carrier'] ?: '—') ?></td>
                    <td><?= h($line['plan'] ?: '—') ?></td>
                    <td><?= $line['due_date'] ? h(date('d/m/Y', strtotime((string) $line['due_date']))) : '—' ?></td>
                    <td><span class="status-badge <?= h($statusClasses[$line['status']] ?? 'status-muted') ?>"><span></span><?= h($statusLabels[$line['status']] ?? $line['status']) ?></span></td>
                    <td><a class="row-arrow" href="/empresas/<?= h($line['company_id']) ?>/newvoz" aria-label="Abrir linhas da empresa">→</a></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if ($pages > 1): ?><nav class="pagination" aria-label="Paginação">
            <span>Página <?= h($page) ?> de <?= h($pages) ?></span><div>
                <?php if ($page > 1): ?><a class="button button-quiet" href="/newvoz?<?= h(http_build_query(['q' => $query, 'page' => $page - 1])) ?>">Anterior</a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="button button-quiet" href="/newvoz?<?= h(http_build_query(['q' => $query, 'page' => $page + 1])) ?>">Próxima</a><?php endif; ?>
            </div>
        </nav><?php endif; ?>
    <?php endif; ?>
</section>

