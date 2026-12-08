<?php

use NewDoc\Csrf;

$canAdd = $canAdd ?? ($canManage ?? false);
$canEdit = $canEdit ?? ($canManage ?? false);
$canDelete = $canDelete ?? ($canManage ?? false);

$title = 'Newsic · ' . $instance['server_name'];
$active = 'newsic';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção'];
$typeLabels = ['virtual' => 'Virtual', 'cloud' => 'Cloud', 'fisico' => 'Físico'];
$tabs = [
    'server' => ['label' => 'Servidor e acessos', 'sections' => []],
    'extensions' => ['label' => 'Ramais', 'sections' => ['extensions']],
    'trunks-networks' => ['label' => 'Troncos e Rede', 'sections' => ['trunks', 'networks']],
    'routes-ura' => ['label' => 'Direcionamentos e URA', 'sections' => ['routings', 'ura_options']],
];
$sectionTabs = [
    'extensions' => 'extensions',
    'trunks' => 'trunks-networks',
    'networks' => 'trunks-networks',
    'routings' => 'routes-ura',
    'ura_options' => 'routes-ura',
];
$sectionViews = [
    'extensions' => '_extensions.php',
    'trunks' => '_trunks.php',
    'networks' => '_networks.php',
    'routings' => '_grid_section.php',
    'ura_options' => '_grid_section.php',
];
$sectionsByType = [];
foreach ($sections as $loadedSection) {
    $sectionsByType[$loadedSection['type']] = $loadedSection;
}
$activeTab = $sectionTabs[$formState['section'] ?? ''] ?? 'server';
$sectionIcons = [
    'trunks' => '<path d="M5 7h14M5 17h14"/><path d="m15 4 4 3-4 3M9 14l-4 3 4 3"/>',
    'ura_options' => '<circle cx="7" cy="7" r="1"/><circle cx="12" cy="7" r="1"/><circle cx="17" cy="7" r="1"/><circle cx="7" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="17" cy="12" r="1"/><path d="M8 17h8"/>',
    'routings' => '<path d="M4 7h10a3 3 0 0 1 0 6H8a3 3 0 0 0 0 6h12"/><path d="m17 16 3 3-3 3"/>',
    'networks' => '<circle cx="12" cy="5" r="2"/><circle cx="5" cy="18" r="2"/><circle cx="19" cy="18" r="2"/><path d="m11 7-5 9m7-9 5 9M7 18h10"/>',
];
?>
<link rel="stylesheet" href="/assets/newsic-show.css?v=4">
<script src="/assets/newsic-show.js?v=3" defer></script>
<div class="newsic-page">
<div class="page-heading">
    <div><a class="back-link" href="/empresas/<?= h($instance['company_id']) ?>/newsic">← Voltar às instâncias</a>
        <span class="eyebrow">NEWSIC / IPBX · <?= h($instance['company_name']) ?> · ID <?= h($instance['id']) ?></span>
        <h1><?= h($instance['server_name']) ?></h1>
        <p class="page-subtitle"><?= h($typeLabels[$instance['server_type']] ?? 'Tipo não informado') ?> · <?= h($instance['company_name']) ?></p>
    </div>
    <?php if ($canAdd || $canEdit || $canDelete): ?>
        <div class="form-actions">
            <a class="button button-secondary" href="/newsic/<?= h($instance['id']) ?>/exportar">Exportar</a>
        </div>
    <?php endif; ?>
</div>
<div class="newsic-tabs" role="tablist" aria-label="Seções do servidor Newsic"
     data-newsic-tabs data-instance-id="<?= h($instance['id']) ?>" data-active-tab="<?= h($activeTab) ?>"
     data-has-errors="<?= $errors !== [] ? 'true' : 'false' ?>">
    <?php foreach ($tabs as $tabKey => $tab): ?>
        <button class="newsic-tab" id="newsic-tab-<?= h($tabKey) ?>" type="button" role="tab"
                aria-controls="newsic-panel-<?= h($tabKey) ?>" aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
                tabindex="<?= $activeTab === $tabKey ? '0' : '-1' ?>" data-newsic-tab="<?= h($tabKey) ?>">
            <?= h($tab['label']) ?>
        </button>
    <?php endforeach; ?>
</div>

<?php foreach ($tabs as $tabKey => $tab): ?>
    <section class="newsic-tab-panel" id="newsic-panel-<?= h($tabKey) ?>" role="tabpanel"
             aria-labelledby="newsic-tab-<?= h($tabKey) ?>" tabindex="0" <?= $activeTab !== $tabKey ? 'hidden' : '' ?>>
        <?php if ($errors !== [] && $activeTab === $tabKey): ?>
            <div class="alert alert-error" role="alert">
                <strong>Não foi possível salvar as alterações:</strong>
                <ul><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <?php if ($tabKey === 'server'): ?>
            <section class="panel newsic-card">
                <div class="panel-heading newsic-card-head">
                    <div class="newsic-card-title">
                        <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="7" rx="2"/><rect x="4" y="14" width="16" height="7" rx="2"/><path d="M8 6h.01M8 17h.01M12 6h4M12 17h4"/></svg></span>
                        <div><h2>Dados do servidor Newsic</h2><p>Informações de acesso e configuração</p></div>
                    </div>
                    <?php if (!$canManage): ?><span class="status-badge status-<?= h($instance['status']) ?>"><span></span><?= h($statusLabels[$instance['status']] ?? $instance['status']) ?></span><?php endif; ?>
                </div>
                <?php if ($canManage): ?>
                    <form action="/newsic/<?= h($instance['id']) ?>" method="post" class="newsic-instance-edit-form">
                        <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                        <div class="newsic-instance-edit-fields">
                            <?php
                            $instanceFieldsValues = $serverFormValues;
                            $instanceFieldsLayout = 'inline';
                            $instanceFormEditable = true;
                            $instanceFieldErrors = $serverFieldErrors;
                            ob_start();
                            require __DIR__ . '/_instance_fields.php';
                            $instanceFieldsHtml = (string) ob_get_clean();
                            echo $canEdit ? $instanceFieldsHtml : \NewDoc\Auth::disableControls($instanceFieldsHtml);
                            ?>
                        </div>
                        <div class="form-actions">
                            <button class="button button-primary" type="submit"<?= $canEdit ? '' : ' disabled hidden' ?>>Salvar alterações</button>
                        </div>
                    </form>
                <?php else: ?>
                    <dl class="detail-list">
                        <div><dt>Versão do servidor Newsic</dt><dd><?= h($instance['software_version'] ?: '—') ?></dd></div>
                        <div><dt>Documentos importados</dt><dd><?= $instance['source_document_id'] ? 'Documento #' . h($instance['source_document_id']) : 'Não vinculado' ?></dd></div>
                        <div class="detail-wide"><dt>Informações de acesso</dt><dd>Restritas a técnicos e administradores.</dd></div>
                    </dl>
                <?php endif; ?>
                <div class="detail-meta">
                    <span>Criada em <?= h(date('d/m/Y H:i', strtotime($instance['created_at']))) ?></span>
                    <span>Última atualização em <?= h(date('d/m/Y H:i', strtotime($instance['updated_at']))) ?></span>
                </div>
            </section>
            <div class="notice notice-info"><span>
                <strong>Credenciais protegidas:</strong> técnicos e administradores podem consultar as senhas pelo olho. A consulta é auditada sem registrar o valor da senha. Apague o campo da senha desejada e salve para removê-la; uma máscara inalterada mantém a credencial.
            </span></div>
        <?php else: ?>
            <?php foreach ($tab['sections'] as $sectionType): ?>
                <?php $section = $sectionsByType[$sectionType] ?? null; ?>
                <?php if ($section === null || !isset($sectionViews[$section['type']])) { continue; } ?>
                <?php require __DIR__ . '/' . $sectionViews[$section['type']]; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
