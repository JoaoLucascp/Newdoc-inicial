<?php
/** @var array $lines */
/** @var string $query */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
/** @var bool $canAdd */
?>
<div class="nv-page">
    <nav class="nv-crumbs" aria-label="Trilha de navegação">
        <a href="/">Início</a>
        <span aria-hidden="true">/</span>
        <span aria-current="page">Newvoz</span>
    </nav>
    <header class="nv-head">
        <div>
            <h1>Linhas Newvoz</h1>
            <p>Documentação de linhas fixas e informações contratuais.</p>
        </div>
        <?php if ($canAdd): ?>
        <a class="nv-btn nv-btn-primary" href="/empresas">Selecionar empresa</a>
        <?php endif; ?>
    </header>
    <form class="nv-search" method="get" action="/newvoz">
        <input class="nv-input" type="search" name="q" value="<?= htmlspecialchars($query, ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar por telefone, empresa ou operadora...">
        <button class="nv-btn nv-btn-primary" type="submit">Buscar</button>
    </form>
    <section class="nv-card">
        <div class="nv-card-head">
            <h2>Linhas encontradas</h2>
            <span class="nv-count"><?= $total ?> linha(s)</span>
        </div>
        <?php if ($lines === []): ?>
            <p class="nv-note">Nenhuma linha encontrada.</p>
        <?php else: ?>
        <div class="nv-table-wrap">
            <table class="nv-table">
                <thead>
                    <tr>
                        <th>Empresa</th>
                        <th>Telefone</th>
                        <th>Ramal</th>
                        <th>Operadora</th>
                        <th>Plano</th>
                        <th>Limite</th>
                        <th>Vencimento</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td><a href="/empresas/<?= (int) $line['company_id'] ?>/newvoz"><?= htmlspecialchars((string) $line['company_name'], ENT_QUOTES, 'UTF-8') ?></a></td>
                        <td><?= htmlspecialchars((string) $line['phone_number'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['extension'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['carrier'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($line['plan'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $line['minute_limit'] === null ? '' : (int) $line['minute_limit'] ?></td>
                        <td><?= htmlspecialchars((string) ($line['due_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="nv-status nv-status-<?= htmlspecialchars((string) $line['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $line['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
        <nav class="nv-pagination" aria-label="Paginação">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a class="nv-page-link<?= $i === $page ? ' active' : '' ?>" href="/newvoz?page=<?= $i ?>&q=<?= urlencode($query) ?>"><?= $i ?></a>
            <?php endfor; ?>
        </nav>
        <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
