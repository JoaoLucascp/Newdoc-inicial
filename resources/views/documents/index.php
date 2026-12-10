<?php

use NewDoc\\Csrf;

$title = 'Documentos';
$active = 'documents';
$statusLabels = ['pendente' => 'Pendente', 'em_analise' => 'Em análise', 'validado' => 'Validado', 'historico' => 'Histórico', 'descartado' => 'Descartado'];
?>
<div class="page-heading">
    <div><a class="back-link" href="/empresas">← Voltar para empresas</a><span class="eyebrow">ACERVO DE ORIGINAIS · EMPRESA</span><h1>Documentos</h1>
        <p class="page-subtitle">Arquivos vinculados a <?= h($companyName) ?>. Nenhum dado é importado automaticamente.</p></div>
    <?php if ($canManage): ?><a class="button button-primary" href="/documentos/novo?company_id=<?= h($companyId) ?>"><span class="button-plus">+</span> Registrar documento</a><?php endif; ?>
</div>
<div class="notice notice-info"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
    <span><strong>Proteção de arquivos:</strong> originais enviados são criptografados antes de serem gravados. O conteúdo não é exibido nem analisado nesta fase.</span>
</div>
<section class="panel">
    <form class="filter-bar" action="/documentos" method="get">
        <input type="hidden" name="company_id" value="<?= h($companyId) ?>">
        <label class="sr-only" for="doc-status">Situação</label>
        <select class="form-select filter-select" id="doc-status" name="status"><option value="">Todas as situações</option>
            <?php foreach ($statuses as $item): ?><option value="<?= h($item) ?>" <?= $status === $item ? 'selected' : '' ?>><?= h($statusLabels[$item]) ?></option><?php endforeach; ?>
        </select>
        <button class="button button-secondary" type="submit">Filtrar</button>
        <?php if ($canDelete && $documents !== []): ?>
            <button class="icon-button document-delete-toggle" type="button" data-document-delete-toggle aria-label="Selecionar documentos para excluir" title="Excluir documentos">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m-9 0 1 13h10l1-13M10 11v5m4-5v5"/></svg>
            </button>
        <?php endif; ?>
    </form>
    <?php if ($canDelete): ?>
        <form id="document-delete-form" action="/documentos/excluir" method="post" hidden>
            <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
            <input type="hidden" name="company_id" value="<?= h($companyId) ?>">
        </form>
        <div class="document-delete-toolbar" data-document-delete-actions hidden>
            <span><strong data-document-delete-count>0</strong> documento(s) selecionado(s)</span>
            <div>
                <button class="button button-quiet" type="button" data-document-delete-cancel>Cancelar</button>
                <button class="button button-primary" type="submit" form="document-delete-form" data-document-delete-confirm disabled>Excluir selecionados</button>
            </div>
        </div>
    <?php endif; ?>
    <div class="list-meta"><span><strong><?= h($total) ?></strong> <?= $total === 1 ? 'documento' : 'documentos' ?> · <?= h($companyName) ?></span>
        <span>O status “Validado” não importa o conteúdo.</span></div>
    <?php if ($documents === []): ?>
        <div class="empty-state compact-empty"><span class="empty-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg></span>
            <strong>Nenhum documento vinculado</strong><p>Registre um documento original para esta empresa. Ele será armazenado criptografado e ficará pendente para revisão.</p>
            <?php if ($canManage): ?><a class="button button-secondary" href="/documentos/novo?company_id=<?= h($companyId) ?>">Registrar documento</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Documento</th><th>Status</th><th>Hash SHA-256</th><th>Registrado em</th><th>Arquivo</th><?php if ($canManage): ?><th>Atualizar</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($documents as $document): ?>
                <tr>
                    <td><div class="document-name-cell">
                        <?php if ($canDelete): ?><input class="document-select-checkbox" type="checkbox" name="document_ids[]" value="<?= h($document['id']) ?>" form="document-delete-form" data-document-select hidden aria-label="Selecionar <?= h($document['original_filename']) ?>"><?php endif; ?>
                        <span><span class="table-primary-link"><?= h($document['original_filename']) ?></span>
                            <small><?= h(number_format((int) $document['file_size_bytes'] / 1024, 1, ',', '.')) ?> KB<?= (int) $document['is_current'] === 1 ? ' · Vigente' : ' · Não vigente' ?></small></span>
                    </div></td>
                    <td><span class="status-badge status-<?= h($document['source_status']) ?>"><span></span><?= h($statusLabels[$document['source_status']] ?? $document['source_status']) ?></span></td>
                    <td><code class="hash-cell" title="<?= h($document['file_hash_sha256']) ?>"><?= h(substr($document['file_hash_sha256'], 0, 12)) ?>…</code></td>
                    <td><?= h(date('d/m/Y', strtotime($document['created_at']))) ?></td>
                    <td><?php $fileExtension = \NewDoc\DocumentFileTypes::extensionOf((string) $document['original_filename']); ?>
                        <?php if (!\NewDoc\DocumentFileTypes::isAllowed($fileExtension)): ?><small>Formato não suportado para abrir ou baixar.</small>
                        <?php elseif (\NewDoc\DocumentFileTypes::requiresSecretsPermission($fileExtension) && !\NewDoc\Auth::canRevealSecrets()): ?><small>Requer a permissão de revelar credenciais.</small>
                        <?php else: ?>
                            <?php if (\NewDoc\DocumentFileTypes::opensInBrowser($fileExtension)): ?><a class="button button-quiet" href="/documentos/<?= h($document['id']) ?>/abrir" target="_blank" rel="noopener">Abrir</a><?php endif; ?>
                            <a class="button button-secondary" href="/documentos/<?= h($document['id']) ?>/baixar">Baixar</a>
                            <?php if (in_array($fileExtension, ['xlsx', 'xls', 'docx', 'doc'], true)): ?><form action="/documentos/<?= h($document['id']) ?>/aplicativo" method="post" class="inline-status-form" data-helper-launch><input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>"><button class="button button-quiet" type="submit">Abrir no aplicativo</button></form><?php endif; ?>
                            <?php $openHint = \NewDoc\DocumentFileTypes::openHint($fileExtension); ?>
                            <?php if ($openHint !== ''): ?><small><?= h($openHint) ?></small><?php endif; ?>
                        <?php endif; ?></td>
                    <?php if ($canManage): ?><td><form action="/documentos/<?= h($document['id']) ?>/status" method="post" class="inline-status-form">
                        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                        <input type="hidden" name="company_id" value="<?= h($companyId) ?>">
                        <label class="sr-only" for="status-<?= h($document['id']) ?>">Status do documento</label>
                        <select id="status-<?= h($document['id']) ?>" class="form-select compact-select" name="source_status">
                            <?php foreach ($statuses as $item): ?><option value="<?= h($item) ?>" <?= $document['source_status'] === $item ? 'selected' : '' ?>><?= h($statusLabels[$item]) ?></option><?php endforeach; ?>
                        </select><button class="icon-button save-status" type="submit" title="Salvar status" aria-label="Salvar status">✓</button>
                    </form></td><?php endif; ?>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if ($pages > 1): ?><nav class="pagination" aria-label="Paginação">
            <span>Página <?= h($page) ?> de <?= h($pages) ?></span><div>
                <?php $pageParams = ['status' => $status, 'company_id' => $companyId]; ?>
                <?php if ($page > 1): ?><a class="button button-quiet" href="/documentos?<?= h(http_build_query($pageParams + ['page' => $page - 1])) ?>">Anterior</a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="button button-quiet" href="/documentos?<?= h(http_build_query($pageParams + ['page' => $page + 1])) ?>">Próxima</a><?php endif; ?>
            </div>
        </nav><?php endif; ?>
    <?php endif; ?>
</section>
<link rel="stylesheet" href="/assets/helper-launch.css">
<link rel="stylesheet" href="/assets/document-delete.css">
<dialog class="helper-dialog" id="helper-dialog" aria-labelledby="helper-dialog-title">
    <div class="helper-dialog-box">
        <div class="helper-dialog-head">
            <h2 id="helper-dialog-title">Abrindo no aplicativo…</h2>
            <button type="button" class="icon-button" data-helper-close aria-label="Fechar">×</button>
        </div>
        <p id="helper-dialog-message"></p>
        <p class="helper-dialog-file"><strong id="helper-dialog-file"></strong></p>
        <p class="field-help">Na primeira vez em cada computador, o helper pede e-mail e senha uma única vez para parear a máquina. Depois disso, ele apenas confere se você está logado aqui e autorizado a abrir o arquivo.</p>
        <div class="helper-dialog-actions">
            <a class="button button-primary" id="helper-dialog-retry" href="#" hidden>Tentar de novo</a>
            <button type="button" class="button button-quiet" data-helper-close>Fechar</button>
        </div>
    </div>
</dialog>
<script src="/assets/helper-launch.js" defer></script>
<script src="/assets/document-delete.js" defer></script>
