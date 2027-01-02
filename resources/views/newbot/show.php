<?php

use NewDoc\Auth;
use NewDoc\Csrf;

$canAdd = $canAdd ?? ($canManage ?? false);
$canEdit = $canEdit ?? ($canManage ?? false);
$canDelete = $canDelete ?? ($canManage ?? false);

$title = 'Newbot';
$active = 'newbot';
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção', 'pendente' => 'Pendente'];
$instanceStatuses = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção'];
$instanceId = (int) $instance['id'];
$companyId = (int) $instance['company_id'];
$instanceValues = $instance;
if (($formState['section'] ?? null) === 'instance') {
    $instanceValues = array_replace($instance, $formState['values'] ?? []);
}
$documents = $documents ?? [];
$byType = [];
foreach ($sections as $item) {
    $byType[$item['type']] = $item;
}
require __DIR__ . '/_spec.php';
$accessLink = (string) ($instanceValues['access_link'] ?? '');
$accessLinkValid = $accessLink !== '' && preg_match('#^https?://#i', $accessLink) === 1;
$tabs = [
    'overview' => ['label' => 'Visão geral e instância', 'sections' => []],
    'channels' => ['label' => 'Canais e autenticação', 'sections' => ['channels', 'authentications']],
    'team' => ['label' => 'Equipe e acessos', 'sections' => ['administrators', 'supervisors', 'responsibles', 'attendants']],
    'integrations' => ['label' => 'Integrações', 'sections' => ['integrations']],
];
$sectionTabs = [
    'instance' => 'overview',
    'channels' => 'channels',
    'authentications' => 'channels',
    'administrators' => 'team',
    'supervisors' => 'team',
    'responsibles' => 'team',
    'attendants' => 'team',
    'integrations' => 'integrations',
];
$activeTab = $sectionTabs[$formState['section'] ?? ''] ?? 'overview';
$newbotReveal = Auth::can('newbot', 'view') && Auth::canRevealSecrets();
?>
<link rel="stylesheet" href="/assets/newbot-form.css?v=2">
<link rel="stylesheet" href="/assets/newbot-instance.css?v=25">
<script src="/assets/newbot-form.js?v=2" defer></script>
<script src="/assets/newbot-instance.js?v=17" defer></script>
<div class="nb-page">
<nav class="nb-crumbs" aria-label="Trilha de navegação"><a href="/">Início</a><span aria-hidden="true">›</span><a href="/newbot">Newbot</a><span aria-hidden="true">›</span><a href="/empresas/<?= $companyId ?>/newbot">Instâncias</a><span aria-hidden="true">›</span><span aria-current="page"><?= h($instance['instance_name'] ?: 'Instância #' . $instanceId) ?></span></nav>
<header class="nb-head"><div><h1><?= h($instance['company_name']) ?></h1><p>Cadastre e gerencie a instância do Newbot.</p></div></header>

<div class="nbi-tabs" role="tablist" aria-label="Seções da instância"
     data-nbi-tabs data-instance-id="<?= $instanceId ?>" data-active-tab="<?= h($activeTab) ?>"
     data-has-errors="<?= $errors !== [] ? 'true' : 'false' ?>">
    <?php foreach ($tabs as $tabKey => $tab): ?>
        <button class="nbi-tab" id="nbi-tab-<?= h($tabKey) ?>" type="button" role="tab"
                aria-controls="nbi-panel-<?= h($tabKey) ?>" aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
                tabindex="<?= $activeTab === $tabKey ? '0' : '-1' ?>" data-nbi-tab="<?= h($tabKey) ?>">
            <?= h($tab['label']) ?>
        </button>
    <?php endforeach; ?>
</div>

<?php foreach ($tabs as $tabKey => $tab): ?>
    <section class="nbi-tab-panel" id="nbi-panel-<?= h($tabKey) ?>" role="tabpanel"
             aria-labelledby="nbi-tab-<?= h($tabKey) ?>" tabindex="0" <?= $activeTab !== $tabKey ? 'hidden' : '' ?>>
        <?php if ($errors !== []): ?>
            <div class="alert alert-error" role="alert">
                <strong>Não foi possível salvar as alterações:</strong>
                <ul><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <?php if ($tabKey === 'overview'): ?>
            <?php if ($canEdit): ?>
                <form id="nbi-instance-form" action="/newbot/<?= $instanceId ?>" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <section class="nb-card" aria-labelledby="nbi-data-title">
                        <div class="nb-card-head">
                            <div class="nbi-head-main"><span class="nbi-title-icon" aria-hidden="true"><?= $iconDb ?></span><div><h2 id="nbi-data-title">Dados da Instância</h2><p>Identificação e situação operacional do robô.</p></div></div>
                            <span class="nb-tag"><?= h($statusLabels[$instanceValues['status'] ?? ''] ?? $instanceValues['status'] ?? '') ?></span>
                        </div>
                        <div class="nb-grid">
                            <label class="nb-field" for="nbi-internal-id"><span>ID interno do Newdoc</span><input class="nb-input" id="nbi-internal-id" value="#<?= $instanceId ?>" readonly></label>
                            <label class="nb-field" for="instance_name"><span>Nome da Instância</span><input class="nb-input" id="instance_name" name="instance_name" maxlength="160" value="<?= h($instanceValues['instance_name'] ?? '') ?>" placeholder="Digite o nome da instância..."></label>
                            <label class="nb-field" for="status"><span>Status <em>*</em></span><select class="nb-select" id="status" name="status" required><?php foreach ($instanceStatuses as $key => $label): ?><option value="<?= h($key) ?>" <?= ($instanceValues['status'] ?? 'ativo') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                            <label class="nb-field" for="source_document_id"><span>Documento de Origem</span><select class="nb-select" id="source_document_id" name="source_document_id"><option value="">Sem vínculo</option><?php foreach ($documents as $document): ?><option value="<?= h($document['id']) ?>" <?= (string) ($instanceValues['source_document_id'] ?? '') === (string) $document['id'] ? 'selected' : '' ?>>#<?= h($document['id']) ?> · <?= h($document['original_filename']) ?><?= $document['company_id'] === null ? ' · sem empresa' : '' ?></option><?php endforeach; ?></select></label>
                            <label class="nb-field" for="instance_code"><span>ID da Instância</span><input class="nb-input" id="instance_code" name="instance_code" maxlength="160" value="<?= h($instanceValues['instance_code'] ?? '') ?>" placeholder="Ex.: newtel-comercial"></label>
                            <div class="nb-field"><label for="access_link"><span>Link de acesso</span></label><input class="nb-input" id="access_link" name="access_link" type="url" maxlength="500" value="<?= h($accessLink) ?>" placeholder="https://"><?php if ($accessLinkValid): ?><a class="nbi-open-link" href="<?= h($accessLink) ?>" target="_blank" rel="noopener noreferrer" aria-label="Abrir link de acesso" title="Abrir link de acesso"><?= $iconExternal ?> Abrir link</a><?php endif; ?></div>
                            <label class="nb-field nb-wide" for="notes"><span>Observações</span><textarea class="nb-textarea" id="notes" name="notes" rows="3" maxlength="2000" data-nb-counter="nb-count" aria-describedby="nb-count"><?= h($instanceValues['notes'] ?? '') ?></textarea><small class="nb-counter" id="nb-count"><?= h((string) mb_strlen((string) ($instanceValues['notes'] ?? ''))) ?>/2000</small></label>
                        </div>
                        <p class="nbi-meta">Criada em <?= h(date('d/m/Y H:i', strtotime($instance['created_at']))) ?> · Atualizada em <?= h(date('d/m/Y H:i', strtotime($instance['updated_at']))) ?></p>
                    </section>
                </form>
            <?php else: ?>
                <section class="nb-card">
                    <div class="nb-card-head"><div><h2>Dados da Instância</h2><p>Identificação e situação operacional do robô.</p></div><span class="nb-tag"><?= h($statusLabels[$instance['status']] ?? $instance['status']) ?></span></div>
                    <dl class="nbi-dl">
                        <div><dt>ID da instância</dt><dd><?= $instance['instance_code'] ? h($instance['instance_code']) : 'Não informado' ?></dd></div>
                        <div><dt>Link de acesso</dt><dd><?php if ($accessLinkValid): ?><a class="nbi-open-link" href="<?= h($accessLink) ?>" target="_blank" rel="noopener noreferrer"><?= h($accessLink) ?></a><?php else: ?>Não informado<?php endif; ?></dd></div>
                        <div><dt>Documento de origem</dt><dd><?= $instance['source_document_id'] ? 'Documento #' . h($instance['source_document_id']) : 'Não vinculado' ?></dd></div>
                        <?php if ($instance['notes']): ?><div><dt>Observações</dt><dd><?= nl2br(h($instance['notes'])) ?></dd></div><?php endif; ?>
                    </dl>
                </section>
            <?php endif; ?>
            <div class="nb-actions nbi-sticky">
                <a class="nb-btn nb-btn-quiet" href="/empresas/<?= $companyId ?>/newbot">Voltar</a>
                <?php if ($canEdit): ?>
                    <button class="nb-btn nb-btn-primary" type="submit" form="nbi-instance-form"><?= $iconSave ?>Salvar Instância</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="nbi-row">
                <?php foreach ($tab['sections'] as $type): ?>
                    <?php
                    if (!isset($byType[$type])) {
                        continue;
                    }
                    $section = $byType[$type];
                    $spec = $tables[$type];
                    ?>
                    <section class="nbi-card" aria-labelledby="nbi-title-<?= h($type) ?>">
                        <div class="nbi-card-head">
                            <h2 id="nbi-title-<?= h($type) ?>"><span class="nbi-title-icon" aria-hidden="true"><?= $titleIcons[$type] ?? '' ?></span><?= h($spec['title']) ?></h2>
                            <?php if ($canAdd): ?>
                                <button class="nbi-add" type="button" data-dialog-open="nbi-new-<?= h($type) ?>"><?= $iconPlus ?><?= h($spec['add']) ?></button>
                            <?php endif; ?>
                        </div>
                        <?php if (!$canManage): ?>
                            <div class="nbi-note"><?= (int) $section['record_count'] > 0 ? 'Dados técnicos restritos a técnicos e administradores.' : 'Nenhum registro cadastrado.' ?></div>
                        <?php else: ?>
                            <div class="nbi-table-wrap<?= (in_array($type, ['administrators', 'supervisors', 'responsibles', 'attendants', 'integrations'], true) || in_array($type, ['channels', 'authentications'], true)) ? ' nbi-team-grid-wrap' : '' ?>">
                                <table class="nbi-table<?= in_array($type, ['administrators', 'supervisors', 'responsibles', 'attendants', 'integrations'], true) ? ' nbi-team-table' : (in_array($type, ['channels', 'authentications'], true) ? ' nbi-channel-grid-table' : '') ?> <?= $type === 'supervisors' ? 'nbi-table-administrators' : 'nbi-table-' . h($type) ?>"<?= (in_array($type, ['administrators', 'supervisors', 'responsibles', 'attendants', 'integrations'], true) || in_array($type, ['channels', 'authentications'], true)) ? ' data-nbi-grid="true" data-grid-key="newbot-' . $instanceId . '-' . h($type) . '"' : '' ?>>
                                    <thead>
                                        <tr>
                                            <?php foreach ($spec['columns'] as $column): ?><th data-column="<?= h($column['name']) ?>" data-column-kind="<?= h($column['kind'] ?? 'text') ?>"><?= h($column['label']) ?></th><?php endforeach; ?>
                                            <th class="nbi-actions-col">Ações</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($section['records'] === []): ?>
                                            <tr><td class="nbi-note" colspan="<?= count($spec['columns']) + 1 ?>">Nenhum registro cadastrado.</td></tr>
                                        <?php endif; ?>
                                        <?php foreach ($section['records'] as $record): ?>
                                            <?php $recordId = (int) $record['values']['id']; ?>
                                            <tr data-grid-row>
                                                <?php foreach ($spec['columns'] as $column): ?>
                                                    <?php
                                                    $revealTarget = ['administrators' => 'newbot_administrator', 'supervisors' => 'newbot_supervisor', 'integrations' => 'newbot_integration'][$type] ?? null;
                                                    $columnValue = $record['values'][$column['name']] ?? null;
                                                    $cellTitle = ($column['kind'] ?? 'text') === 'text' && is_scalar($columnValue)
                                                        ? trim((string) $columnValue)
                                                        : '';
                                                    ?>
                                                    <td data-column="<?= h($column['name']) ?>" data-grid-cell<?= $cellTitle !== '' ? ' title="' . h($cellTitle) . '"' : '' ?>>
                                                    <?php if ($newbotReveal && in_array($type, ['attendants', 'integrations'], true) && ($column['kind'] ?? '') === 'secret' && !empty($record['secret_fields'][$column['name']])): ?>
                                                        <?php
                                                        $credentialTarget = $type === 'integrations' ? 'newbot_integration' : 'newbot_attendant';
                                                        $credentialId = $recordId;
                                                        ?>
                                                        <div class="nbi-admin-secret-value" data-nbi-admin-secret data-credential-url="<?= h('/credenciais/' . $credentialTarget . '/' . $credentialId . '/revelar') ?>">••••••••</div>
                                                        <form class="nbi-credential-form" hidden>
                                                            <input type="hidden" data-nbi-admin-secret-csrf value="<?= h(Csrf::token()) ?>">
                                                        </form>
                                                    <?php elseif ($newbotReveal && ($column['kind'] ?? '') === 'secret' && $revealTarget !== null && !empty($record['secret_fields'][$column['name']])): ?>
                                                        <?php
                                                        $credentialTarget = $revealTarget;
                                                        $credentialId = $recordId;
                                                        $credentialInputId = 'nbi-secret-' . $type . '-' . $recordId;
                                                        ?>
                                                        <div class="form-field nbi-secret-field">
                                                            <input class="form-input" id="<?= h($credentialInputId) ?>" type="password" form="nbi-sem-formulario" readonly autocomplete="off" placeholder="********" aria-label="Senha">
                                                            <form class="nbi-credential-form">
                                                                <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                                                <?php require dirname(__DIR__) . '/partials/credential.php'; ?>
                                                            </form>
                                                        </div>
                                                    <?php else: ?>
                                                        <?= $cell($record, $column) ?>
                                                    <?php endif; ?>
                                                    </td>
                                                <?php endforeach; ?>
                                                <td class="nbi-actions-col">
                                                    <div class="nbi-actions-cell">
                                                        <?php if ($canEdit): ?><button class="nbi-icon nbi-icon-edit" type="button" data-dialog-open="nbi-edit-<?= h($type) ?>-<?= h($recordId) ?>" aria-label="Editar registro" title="Editar registro"><?= $iconEdit ?></button><?php endif; ?>
                                                        <?php if ($canDelete): ?><form class="nbi-inline" action="/newbot/<?= $instanceId ?>/dados/excluir" method="post" data-confirm="Excluir este registro permanentemente? Esta ação não pode ser desfeita.">
                                                            <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                                            <input type="hidden" name="section" value="<?= h($type) ?>">
                                                            <input type="hidden" name="record_id" value="<?= h($recordId) ?>">
                                                            <button class="nbi-icon nbi-icon-danger" type="submit" aria-label="Excluir registro" title="Excluir registro"><?= $iconTrash ?></button>
                                                        </form><?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php if ($canManage): ?>
    <?php foreach ($byType as $type => $section): ?>
        <?php $spec = $tables[$type]; ?>
        <?php foreach ($section['records'] as $record): ?>
            <?php
            $recordId = (int) $record['values']['id'];
            $matches = ($formState['section'] ?? null) === $type && (int) ($formState['record_id'] ?? 0) === $recordId;
            $recordValues = $matches ? array_replace($record['values'], $formState['values'] ?? []) : $record['values'];
            ?>
            <dialog class="nbi-dialog" id="nbi-edit-<?= h($type) ?>-<?= h($recordId) ?>" aria-labelledby="nbi-edit-title-<?= h($type) ?>-<?= h($recordId) ?>" <?= $matches ? 'data-open' : '' ?>>
                <form class="nbi-dialog-form" action="/newbot/<?= $instanceId ?>/dados" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="section" value="<?= h($type) ?>">
                    <input type="hidden" name="record_id" value="<?= h($recordId) ?>">
                    <div class="nbi-dialog-head"><h2 id="nbi-edit-title-<?= h($type) ?>-<?= h($recordId) ?>">Editar <?= h($spec['singular']) ?></h2></div>
                    <?php if ($matches && $errors !== []): ?>
                        <ul class="nbi-errors"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                    <div class="nbi-dialog-body<?= $type === 'administrators' ? ' nbi-admin-dialog-body' : ($type === 'supervisors' ? ' nbi-supervisor-dialog-body' : ($type === 'attendants' ? ' nbi-attendant-dialog-body' : ($type === 'responsibles' ? ' nbi-responsible-dialog-body' : ($type === 'integrations' ? ' nbi-integration-dialog-body' : ($type === 'channels' ? ' nbi-channel-dialog-body' : ($type === 'authentications' ? ' nbi-authentication-dialog-body' : '')))))) ?>">
                        <?php
                        $fields = $section['fields'];
                        if ($type === 'administrators') {
                            $adminFieldOrder = ['name' => 0, 'login' => 1, 'email' => 2, 'password' => 3, 'notes' => 4];
                            usort($fields, static fn (array $a, array $b): int =>
                                ($adminFieldOrder[$a['name']] ?? 99) <=> ($adminFieldOrder[$b['name']] ?? 99)
                            );
                        } elseif ($type === 'integrations') {
                            $integrationFieldOrder = ['name' => 0, 'username' => 1, 'email' => 2, 'password' => 3, 'link' => 4, 'activation_date' => 5, 'status' => 6, 'notes' => 7];
                            usort($fields, static fn (array $a, array $b): int =>
                                ($integrationFieldOrder[$a['name']] ?? 99) <=> ($integrationFieldOrder[$b['name']] ?? 99)
                            );
                        } elseif ($type === 'channels') {
                            $channelFieldOrder = ['channel_name' => 0, 'external_id' => 1, 'plan' => 2, 'quantity' => 3, 'status' => 4, 'activation_date' => 5, 'activation_time' => 6, 'link' => 7, 'notes' => 8];
                            usort($fields, static fn (array $a, array $b): int =>
                                ($channelFieldOrder[$a['name']] ?? 99) <=> ($channelFieldOrder[$b['name']] ?? 99)
                            );
                        }
                        $values = $recordValues;
                        $secretFields = $record['secret_fields'];
                        $prefix = 'record-' . $type . '-' . $recordId;
                        require __DIR__ . '/_fields.php';
                        ?>
                    </div>
                    <div class="nbi-dialog-foot">
                        <button class="nb-btn nb-btn-quiet" type="button" data-dialog-close>Cancelar</button>
                        <button class="nb-btn nb-btn-primary" type="submit">Salvar</button>
                    </div>
                </form>
            </dialog>
        <?php endforeach; ?>
        <?php $newMatches = ($formState['section'] ?? null) === $type && ($formState['record_id'] ?? null) === null; ?>
        <dialog class="nbi-dialog" id="nbi-new-<?= h($type) ?>" aria-labelledby="nbi-new-title-<?= h($type) ?>" <?= $newMatches ? 'data-open' : '' ?>>
            <form class="nbi-dialog-form" action="/newbot/<?= $instanceId ?>/dados" method="post">
                <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                <input type="hidden" name="section" value="<?= h($type) ?>">
                <input type="hidden" name="record_id" value="">
                <div class="nbi-dialog-head"><h2 id="nbi-new-title-<?= h($type) ?>">Adicionar <?= h($spec['singular']) ?></h2></div>
                <?php if ($newMatches && $errors !== []): ?>
                    <ul class="nbi-errors"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
                <div class="nbi-dialog-body<?= $type === 'administrators' ? ' nbi-admin-dialog-body' : ($type === 'supervisors' ? ' nbi-supervisor-dialog-body' : ($type === 'attendants' ? ' nbi-attendant-dialog-body' : ($type === 'responsibles' ? ' nbi-responsible-dialog-body' : ($type === 'integrations' ? ' nbi-integration-dialog-body' : ($type === 'channels' ? ' nbi-channel-dialog-body' : ($type === 'authentications' ? ' nbi-authentication-dialog-body' : '')))))) ?>">
                    <?php
                    $fields = $section['fields'];
                    if ($type === 'administrators') {
                        $adminFieldOrder = ['name' => 0, 'login' => 1, 'email' => 2, 'password' => 3, 'notes' => 4];
                        usort($fields, static fn (array $a, array $b): int =>
                            ($adminFieldOrder[$a['name']] ?? 99) <=> ($adminFieldOrder[$b['name']] ?? 99)
                        );
                    } elseif ($type === 'integrations') {
                        $integrationFieldOrder = ['name' => 0, 'username' => 1, 'email' => 2, 'password' => 3, 'link' => 4, 'activation_date' => 5, 'status' => 6, 'notes' => 7];
                        usort($fields, static fn (array $a, array $b): int =>
                            ($integrationFieldOrder[$a['name']] ?? 99) <=> ($integrationFieldOrder[$b['name']] ?? 99)
                        );
                    } elseif ($type === 'channels') {
                        $channelFieldOrder = ['channel_name' => 0, 'external_id' => 1, 'plan' => 2, 'quantity' => 3, 'status' => 4, 'activation_date' => 5, 'activation_time' => 6, 'link' => 7, 'notes' => 8];
                        usort($fields, static fn (array $a, array $b): int =>
                            ($channelFieldOrder[$a['name']] ?? 99) <=> ($channelFieldOrder[$b['name']] ?? 99)
                        );
                    }
                    $values = $newMatches ? ($formState['values'] ?? []) : [];
                    $secretFields = [];
                    $prefix = 'new-' . $type;
                    require __DIR__ . '/_fields.php';
                    ?>
                </div>
                <div class="nbi-dialog-foot">
                    <button class="nb-btn nb-btn-quiet" type="button" data-dialog-close>Cancelar</button>
                    <button class="nb-btn nb-btn-primary" type="submit">Adicionar</button>
                </div>
            </form>
        </dialog>
    <?php endforeach; ?>
<?php endif; ?>

</div>