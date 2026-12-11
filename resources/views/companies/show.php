<?php

$title = $company['name'];
$active = 'companies';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'inexistente' => 'Sem contrato'];
$auditActionLabels = [
    'criacao' => 'Criação', 'alteracao' => 'Alteração', 'exclusao' => 'Exclusão',
    'consulta' => 'Consulta', 'importacao' => 'Importação', 'login' => 'Login',
    'logout' => 'Logout', 'acesso_negado' => 'Acesso negado',
];
$newsicStatus = null;
foreach ($newsicInstances as $newsicInstance) {
    if ($newsicInstance['status'] === 'ativo') {
        $newsicStatus = $newsicInstance;
        break;
    }
}
?>
<div class="page-heading">
    <div><a class="back-link" href="/empresas">← Voltar para empresas</a>
        <span class="eyebrow">FICHA DA EMPRESA · ID <?= h($company['id']) ?></span>
        <h1><?= h($company['name']) ?></h1>
        <?php if ($company['trade_name']): ?><p class="page-subtitle"><?= h($company['trade_name']) ?></p><?php endif; ?>
    </div>
    <div class="page-actions">
        <?php if ($canManage): ?><a class="button button-secondary" href="/empresas/<?= h($company['id']) ?>/editar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m16 4 4 4M4 20l4-.8L19 8a2.1 2.1 0 0 0-3-3L5 16z"/></svg> Editar empresa
        </a><?php endif; ?>
        <?php if ($canViewAudit): ?><a class="button button-secondary" href="/auditoria?<?= h(http_build_query(['company_id' => $company['id']])) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            Ver auditoria
        </a><?php endif; ?>
    </div>
</div>
<div class="detail-grid">
    <section class="panel detail-main">
        <div class="panel-heading"><div><h2>Informações cadastrais</h2><p>Dados de identificação e contato</p></div>
            <span class="status-badge status-<?= h($company['contract_status']) ?>"><span></span><?= h($statusLabels[$company['contract_status']] ?? 'Não informado') ?></span>
        </div>
        <dl class="detail-list">
            <div><dt>CNPJ</dt><dd><?= h($company['cnpj'] ?: 'Não informado') ?></dd></div>
            <div><dt>Responsável</dt><dd><?= h($company['responsible_name'] ?: 'Não informado') ?></dd></div>
            <div><dt>Telefone</dt><dd><?= h($company['responsible_phone'] ?: 'Não informado') ?></dd></div>
            <div><dt>E-mail</dt><dd><?= h($company['email'] ?: 'Não informado') ?></dd></div>
            <div class="detail-wide"><dt>Endereço</dt><dd><?= nl2br(h($company['address'] ?: 'Não informado')) ?></dd></div>
            <div><dt>Início do contrato</dt><dd><?= $company['contract_start_date'] ? h(date('d/m/Y', strtotime($company['contract_start_date']))) : '—' ?></dd></div>
            <div><dt>Fim do contrato</dt><dd><?= $company['contract_end_date'] ? h(date('d/m/Y', strtotime($company['contract_end_date']))) : '—' ?></dd></div>
            <?php if ($company['notes']): ?><div class="detail-wide"><dt>Observações</dt><dd><?= nl2br(h($company['notes'])) ?></dd></div><?php endif; ?>
        </dl>
        <div class="detail-meta"><span>Criada em <?= h(date('d/m/Y H:i', strtotime($company['created_at']))) ?></span>
            <span>Atualizada em <?= h(date('d/m/Y H:i', strtotime($company['updated_at']))) ?></span></div>
    </section>
    <aside class="detail-side">
        <section class="panel side-card">
            <div class="panel-heading"><div><h2>Serviços</h2><p>Módulos da empresa</p></div></div>
            <div class="future-module"><span class="module-icon icon-blue">N</span>
                <div class="module-info"><strong>Newsic / IPBX</strong><small><?= $newsicStatus ? h($newsicStatus['server_name']) : 'Configurações técnicas' ?></small></div>
                <div class="module-actions">
                    <?php if ($newsicStatus): ?><span class="status-badge status-ativo"><span></span>Ativo</span>
                    <?php elseif ($newsicInstances !== []): ?><span class="status-badge status-muted"><span></span>Histórico</span>
                    <?php else: ?><span class="status-badge status-muted"><span></span>Não cadastrado</span><?php endif; ?>
                    <a class="text-link" href="/empresas/<?= h($company['id']) ?>/newsic">Abrir</a>
                </div>
            </div>
            <div class="future-module"><span class="module-icon icon-purple">B</span>
                <div class="module-info"><strong>Newbot</strong><small>Instâncias, canais e integrações</small></div>
                <div class="module-actions">
                    <span class="status-badge <?= $newbotActive ? 'status-ativo' : 'status-muted' ?>"><span></span><?= $newbotActive ? 'Ativo' : 'Indisponível' ?></span>
                    <a class="text-link" href="/empresas/<?= h($company['id']) ?>/newbot">Abrir</a>
                </div>
            </div>
            <div class="future-module"><span class="module-icon icon-amber">V</span>
                <div class="module-info"><strong>Newvoz</strong><small>Linhas telefônicas e contratos</small></div>
                <div class="module-actions">
                    <span class="status-badge <?= $newvozActive ? 'status-ativo' : 'status-muted' ?>"><span></span><?= $newvozActive ? 'Ativo' : 'Sem linhas' ?></span>
                    <a class="text-link" href="/empresas/<?= h($company['id']) ?>/newvoz">Abrir</a>
                </div>
            </div>
        </section>
        <?php if ($canViewAudit): ?>
        <section class="panel side-card">
            <div class="panel-heading">
                <div><h2>Histórico de alterações</h2><p>Últimos eventos desta empresa</p></div>
                <a class="text-link" href="/auditoria?<?= h(http_build_query(['company_id' => $company['id']])) ?>">Ver todos</a>
            </div>
            <?php if ($auditEvents === []): ?><div class="empty-inline">Nenhum evento registrado.</div>
            <?php else: ?><div class="audit-history-list">
                <?php foreach ($auditEvents as $event): ?>
                <div class="audit-history-item">
                    <div><strong><?= h($auditActionLabels[$event['action']] ?? ucfirst($event['action'])) ?></strong>
                        <span><?= h($event['table_name']) ?><?= $event['record_id'] ? ' · #' . h($event['record_id']) : '' ?></span>
                        <?php if ($event['sensitive_field']): ?><small>Campo sensível alterado</small>
                        <?php elseif ($event['old_value'] !== null || $event['new_value'] !== null): ?>
                            <small><?= h($event['old_value'] ?? '—') ?> → <?= h($event['new_value'] ?? '—') ?></small>
                        <?php else: ?><small><?= h($event['field_name'] ?? 'Registro') ?></small><?php endif; ?>
                    </div>
                    <div class="audit-history-meta"><span><?= h($event['user_name'] ?? 'Sistema') ?></span>
                        <time datetime="<?= h($event['created_at']) ?>"><?= h(date('d/m/Y H:i', strtotime($event['created_at']))) ?></time>
                    </div>
                </div>
                <?php endforeach; ?>
            </div><?php endif; ?>
        </section>
        <?php endif; ?>
        <section class="panel side-card">
            <div class="panel-heading"><div><h2>Documentos</h2><p>Arquivos de origem vinculados</p></div><span><?php if (\NewDoc\Auth::can('documents', 'add')): ?><a class="text-link" href="/documentos/novo?company_id=<?= h($company['id']) ?>">Anexar</a> · <?php endif; ?><a class="text-link" href="/documentos?company_id=<?= h($company['id']) ?>">Ver todos</a></span></div>
            <?php if ($documents === []): ?><div class="empty-inline">Nenhum documento vinculado.</div>
            <?php else: ?><div class="mini-list">
                <?php foreach ($documents as $document): ?><a class="mini-list-item" href="/documentos?company_id=<?= h($company['id']) ?>">
                    <span class="mini-file"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg></span>
                    <span><strong><?= h($document['original_filename']) ?></strong><small><?= h(strtoupper($document['document_type'])) ?> · <?= h($document['source_status']) ?></small></span>
                </a><?php endforeach; ?>
            </div><?php endif; ?>
        </section>
    </aside>
</div>
