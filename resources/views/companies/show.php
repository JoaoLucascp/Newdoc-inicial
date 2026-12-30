<?php

use NewDoc\Csrf;
use NewDoc\CompanySpreadsheetSchema;

$title = $company['name'];
$active = 'companies';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'inexistente' => 'Sem contrato'];
$spreadsheetLabels = CompanySpreadsheetSchema::sectionLabels();
$canExportSpreadsheet = in_array(true, $spreadsheetExportPermissions, true);
$canImportSpreadsheet = in_array(true, $spreadsheetImportPermissions, true);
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
        <?php if ($canImportSpreadsheet): ?>
            <button class="icon-button company-spreadsheet-action" type="button" data-company-dialog-open="import"
                    aria-label="Importar planilha da empresa" title="Importar planilha da empresa">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V3m0 0L7 8m5-5 5 5"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></svg>
            </button>
        <?php endif; ?>
        <?php if ($canExportSpreadsheet): ?>
            <button class="icon-button company-spreadsheet-action" type="button" data-company-dialog-open="export"
                    aria-label="Exportar planilha da empresa" title="Exportar planilha da empresa">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v13m0 0 5-5m-5 5-5-5"/><path d="M4 17v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
            </button>
        <?php endif; ?>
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

<?php if ($canImportSpreadsheet): ?>
<dialog class="company-sheet-dialog" data-company-dialog="import" aria-labelledby="company-sheet-import-title">
    <div class="company-sheet-dialog-heading">
        <div><span class="eyebrow">PLANILHA OFICIAL</span><h2 id="company-sheet-import-title">Importar dados</h2></div>
        <button class="icon-button" type="button" data-company-dialog-close aria-label="Fechar importação" title="Fechar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <p class="company-sheet-help">A importação funciona somente com o modelo oficial baixado do NewDOC. Não use planilhas criadas manualmente ou modelos de terceiros.</p>
    <p class="company-sheet-help">Cada subtipo tem uma aba própria. Nas abas de registros filhos, use a coluna <strong>Referência da instância</strong> para vincular cada linha à instância Newsic ou Newbot. Para atualizar, mantenha o <strong>ID do registro</strong>; para criar uma instância, informe uma referência iniciada por <code>novo-</code> na aba de instâncias e repita-a nas abas filhas correspondentes.</p>
    <a class="button button-secondary company-sheet-model" href="/empresas/<?= h($company['id']) ?>/planilha/modelo">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v13m0 0 5-5m-5 5-5-5"/><path d="M4 17v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
        Baixar modelo oficial
    </a>
    <form class="company-sheet-form" action="/empresas/<?= h($company['id']) ?>/planilha/importar" method="post" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="confirm_import" value="1">
        <fieldset>
            <legend>Abas que serão importadas</legend>
            <label class="company-sheet-option company-sheet-option-all">
                <input type="checkbox" data-company-select-all="import">
                <span><strong>Tudo</strong><small>Selecionar ou desmarcar todas as abas disponíveis</small></span>
            </label>
            <?php foreach ($spreadsheetLabels as $key => $label): ?>
                <?php if (!empty($spreadsheetImportPermissions[$key])): ?>
                    <label class="company-sheet-option">
                        <input type="checkbox" name="sections[]" value="<?= h($key) ?>" data-company-section="import">
                        <span><?= h($label) ?></span>
                    </label>
                <?php endif; ?>
            <?php endforeach; ?>
        </fieldset>
        <label class="company-sheet-file">Enviar arquivo local (.xlsx)
            <input type="file" name="spreadsheet" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
        </label>
        <div class="company-sheet-note">
            Campos vazios preservam o valor atual. Para limpar um campo opcional intencionalmente, use <code>[[LIMPAR]]</code>.
            Instâncias e registros filhos ausentes na planilha nunca são excluídos automaticamente.
        </div>
        <div class="company-sheet-actions">
            <button class="button button-quiet" type="button" data-company-dialog-close>Cancelar</button>
            <button class="button button-primary" type="submit">Enviar arquivo local</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($canExportSpreadsheet): ?>
<dialog class="company-sheet-dialog" data-company-dialog="export" aria-labelledby="company-sheet-export-title">
    <div class="company-sheet-dialog-heading">
        <div><span class="eyebrow">PLANILHA XLSX</span><h2 id="company-sheet-export-title">Exportar dados</h2></div>
        <button class="icon-button" type="button" data-company-dialog-close aria-label="Fechar exportação" title="Fechar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <form class="company-sheet-form" action="/empresas/<?= h($company['id']) ?>/planilha/exportar" method="post" data-company-export-form data-filename="empresa-<?= h($company['id']) ?>-newdoc.xlsx">
        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
        <fieldset>
            <legend>Abas que serão exportadas</legend>
            <label class="company-sheet-option company-sheet-option-all">
                <input type="checkbox" data-company-select-all="export" checked>
                <span><strong>Tudo</strong><small>Selecionar ou desmarcar todas as abas disponíveis</small></span>
            </label>
            <?php foreach ($spreadsheetLabels as $key => $label): ?>
                <?php if (!empty($spreadsheetExportPermissions[$key])): ?>
                    <label class="company-sheet-option">
                        <input type="checkbox" name="sections[]" value="<?= h($key) ?>" data-company-section="export" checked>
                        <span><?= h($label) ?></span>
                    </label>
                <?php endif; ?>
            <?php endforeach; ?>
        </fieldset>
        <p class="company-sheet-note">O download normal segue a pasta e as preferências definidas no navegador. Em navegadores compatíveis, em contexto seguro, o NewDOC oferecerá a janela nativa para escolher o local do arquivo; em HTTP comum, essa escolha não pode ser forçada pelo site.</p>
        <p class="company-sheet-status" data-company-export-status role="status" aria-live="polite"></p>
        <div class="company-sheet-actions">
            <button class="button button-quiet" type="button" data-company-dialog-close>Cancelar</button>
            <button class="button button-primary" type="submit">Baixar XLSX</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<link rel="stylesheet" href="/assets/company-spreadsheet.css">
<script src="/assets/company-spreadsheet.js" defer></script>
</div>
