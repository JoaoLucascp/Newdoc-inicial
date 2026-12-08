<?php

use NewDoc\Csrf;

$canAdd = $canAdd ?? ($canManage ?? false);
$canEdit = $canEdit ?? ($canManage ?? false);
$canDelete = $canDelete ?? ($canManage ?? false);

$extensionFields = $section['fields'];
$extensionTableFields = array_values(array_filter(
    $extensionFields,
    static fn (array $field): bool => $field['name'] !== 'status'
));
$extensionColumnLabels = [
    'extension_number' => 'Ramal',
    'registration_password' => 'Senha',
    'ip_address' => 'IP',
    'call_recording' => 'Gravação',
    'permission_lof' => 'LOF',
    'permission_loc' => 'LOC',
    'permission_ddf' => 'DDF',
    'permission_ddc' => 'DDC',
    'permission_srv' => 'SRV',
];
$permissionFields = ['permission_lof', 'permission_loc', 'permission_ddf', 'permission_ddc', 'permission_ddi', 'permission_srv'];
?>
<link rel="stylesheet" href="/assets/newsic-extensions.css?v=7">
<script src="/assets/newsic-extensions.js?v=7" defer></script>
<script src="/assets/newsic-extension-selection.js?v=2" defer></script>
<section class="panel newsic-card extensions-panel" id="ramais">
    <div class="panel-heading newsic-card-head extensions-card-head">
        <div class="newsic-card-title">
            <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M7 3h10a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M9 6h6M10 18h4"/></svg></span>
            <div><h2>Ramais</h2></div>
        </div>
        <?php if ($canManage): ?>
            <div class="extensions-toolbar">
                <button type="button" class="button button-primary" data-extension-toggle<?= $canAdd ? '' : ' disabled hidden style="display:none"' ?> aria-controls="extension-rows">Novo ramal</button>
                <button type="button" class="button button-primary" data-extension-save<?= ($canAdd || $canEdit) ? '' : ' disabled hidden style="display:none"' ?>>Salvar</button>
                <button class="button button-secondary" type="button" data-extension-batch-open<?= $canAdd ? '' : ' disabled hidden style="display:none"' ?> data-batch-url="/newsic/<?= h($instance['id']) ?>/ramais/lote">Cadastrar Lote</button>
                <form id="extension-delete-form" data-extension-delete-form<?= $canDelete ? '' : ' hidden style="display:none"' ?> action="/newsic/<?= h($instance['id']) ?>/ramais/excluir" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <button class="button button-secondary" type="submit" <?= ($section['records'] === [] || !$canDelete) ? 'disabled' : '' ?>>Excluir</button>
                    <span class="field-help" data-extension-selection-status role="status" hidden>0 selecionado(s)</span>
                </form>
            </div>
            <span class="newsic-card-count"><?= h($section['record_count']) ?> <?= (int) $section['record_count'] === 1 ? 'ramal' : 'ramais' ?></span>
        <?php endif; ?>
    </div>
    <?php if ($canManage): ?>
        <?php if ($section['records'] === []): ?><div class="empty-inline">Nenhum ramal cadastrado.</div><?php endif; ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Lista de ramais; role horizontalmente para ver todos os campos">
            <table class="data-table extensions-table">
                <thead><tr><th scope="col"><input type="checkbox" data-extension-select-all<?= $canDelete ? '' : ' disabled hidden style="display:none"' ?> aria-label="Selecionar todos os ramais exibidos"></th><?php foreach ($extensionTableFields as $extensionField): ?><th scope="col" title="<?= h($extensionField['label']) ?>"><?= h($extensionColumnLabels[$extensionField['name']] ?? $extensionField['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody id="extension-rows"><?php ob_start(); ?>
                    <?php foreach ($section['records'] as $record): ?>
                        <?php
                        $recordId = (int) $record['values']['id'];
                        $extensionValues = $record['values'];
                        $formStateMatches = ($formState['section'] ?? null) === 'extensions'
                            && (int) ($formState['record_id'] ?? 0) === $recordId;
                        $rowValues = $formStateMatches
                            ? array_replace($extensionValues, $formState['values'] ?? [])
                            : $extensionValues;
                        $rowFormId = 'extension-row-' . $recordId;
                        ?>
                        <tr class="extension-summary">
                            <td><input type="checkbox" data-extension-select<?= $canDelete ? '' : ' disabled hidden style="display:none"' ?> form="extension-delete-form" name="ids[]" value="<?= h($recordId) ?>" aria-label="Selecionar ramal <?= h($extensionValues['extension_number']) ?>"></td>
                            <?php foreach ($extensionTableFields as $extensionField): ?>
                                <?php
                                $extensionName = $extensionField['name'];
                                $extensionValue = $rowValues[$extensionName] ?? '';
                                $isPermissionField = in_array($extensionName, $permissionFields, true);
                                $inlineInputId = 'extension-' . $recordId . '-' . $extensionName;
                                $inlineLabel = $extensionField['label'] . ' do ramal ' . ($rowValues['extension_number'] ?? $extensionValues['extension_number']);
                                ?>
                                <td class="<?= $extensionField['type'] === 'secret' ? 'extension-secret' : ($extensionName === 'notes' ? 'extension-notes' : ($isPermissionField ? 'extension-permission-cell' : '')) ?>">
                                    <?php if ($extensionName === 'extension_number'): ?>
                                        <form id="<?= h($rowFormId) ?>" class="extension-row-form" data-extension-row-form action="/newsic/<?= h($instance['id']) ?>/dados" method="post">
                                            <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                            <input type="hidden" name="section" value="extensions">
                                            <input type="hidden" name="record_id" value="<?= h($recordId) ?>">
                                            <input type="hidden" name="status" value="<?= h($rowValues['status'] ?? 'ativo') ?>">
                                            <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="extension_number" maxlength="40" required value="<?= h($extensionValue) ?>" aria-label="<?= h($inlineLabel) ?>">
                                        </form>
                                    <?php elseif ($extensionField['type'] === 'secret'): ?>
                                        <?php $hasPassword = !empty($record['secret_fields'][$extensionName]); ?>
                                        <div class="form-field extension-password-field">
                                            <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" type="password" form="<?= h($rowFormId) ?>" autocomplete="new-password" placeholder="<?= $hasPassword ? '********' : '' ?>" aria-label="<?= h($inlineLabel) ?>">
                                            <?php if ($hasPassword): ?>
                                                <form class="extension-credential-form">
                                                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                                    <?php
                                                    $credentialTarget = 'newsic_extension';
                                                    $credentialId = $recordId;
                                                    $credentialInputId = $inlineInputId;
                                                    require dirname(__DIR__) . '/partials/credential.php';
                                                    ?>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($extensionField['type'] === 'checkbox' && $isPermissionField): ?>
                                        <?php $checked = (int) $extensionValue === 1; ?>
                                        <label class="extension-permission-control">
                                            <input class="extension-permission-checkbox" type="checkbox" name="<?= h($extensionName) ?>" value="1" form="<?= h($rowFormId) ?>" <?= $checked ? 'checked' : '' ?> aria-label="<?= h($inlineLabel) ?>">
                                            <span class="extension-permission-box" aria-hidden="true"></span>
                                        </label>
                                    <?php elseif ($extensionField['type'] === 'checkbox'): ?>
                                        <?php $checked = (int) $extensionValue === 1; ?>
                                        <label class="status-badge extension-inline-flag <?= $checked ? 'status-ativo' : 'status-muted' ?>">
                                            <input class="extension-inline-flag-input" type="checkbox" data-extension-flag name="<?= h($extensionName) ?>" value="1" form="<?= h($rowFormId) ?>" <?= $checked ? 'checked' : '' ?> aria-label="<?= h($inlineLabel) ?>">
                                            <span aria-hidden="true"></span>
                                            <span class="extension-inline-flag-value" data-extension-flag-value><?= $checked ? 'Sim' : 'Não' ?></span>
                                        </label>
                                    <?php elseif ($extensionField['type'] === 'textarea'): ?>
                                        <textarea class="form-input extension-inline-input extension-notes-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" form="<?= h($rowFormId) ?>" rows="1" maxlength="2000" aria-label="<?= h($inlineLabel) ?>"><?= h($extensionValue) ?></textarea>
                                    <?php else: ?>
                                        <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" form="<?= h($rowFormId) ?>" type="text" <?= isset($extensionField['max']) ? 'maxlength="' . h($extensionField['max']) . '"' : '' ?> value="<?= h($extensionValue) ?>" aria-label="<?= h($inlineLabel) ?>">
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php $extensionRowsHtml = (string) ob_get_clean(); echo $canEdit ? $extensionRowsHtml : \NewDoc\Auth::disableControls($extensionRowsHtml); ?></tbody>
            </table>
        </div>
        <template data-extension-row-template>
            <tr class="extension-summary extension-new-row">
                <td></td>
                <?php foreach ($extensionTableFields as $extensionField): ?>
                    <?php
                    $extensionName = $extensionField['name'];
                    $isPermissionField = in_array($extensionName, $permissionFields, true);
                    $inlineInputId = 'extension-new-__ROW__-' . $extensionName;
                    $inlineLabel = $extensionField['label'] . ' do novo ramal';
                    ?>
                    <td class="<?= $extensionField['type'] === 'secret' ? 'extension-secret' : ($extensionName === 'notes' ? 'extension-notes' : ($isPermissionField ? 'extension-permission-cell' : '')) ?>">
                        <?php if ($extensionName === 'extension_number'): ?>
                            <form id="extension-row-__ROW__" class="extension-row-form" data-extension-row-form action="/newsic/<?= h($instance['id']) ?>/dados" method="post">
                                <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                                <input type="hidden" name="section" value="extensions">
                                <input type="hidden" name="record_id" value="">
                                <input type="hidden" name="status" value="ativo">
                                <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="extension_number" maxlength="40" required aria-label="<?= h($inlineLabel) ?>">
                            </form>
                        <?php elseif ($extensionField['type'] === 'secret'): ?>
                            <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" type="password" form="extension-row-__ROW__" autocomplete="new-password" aria-label="<?= h($inlineLabel) ?>">
                        <?php elseif ($extensionField['type'] === 'checkbox' && $isPermissionField): ?>
                            <label class="extension-permission-control">
                                <input class="extension-permission-checkbox" type="checkbox" name="<?= h($extensionName) ?>" value="1" form="extension-row-__ROW__" aria-label="<?= h($inlineLabel) ?>">
                                <span class="extension-permission-box" aria-hidden="true"></span>
                            </label>
                        <?php elseif ($extensionField['type'] === 'checkbox'): ?>
                            <label class="status-badge extension-inline-flag status-muted">
                                <input class="extension-inline-flag-input" type="checkbox" data-extension-flag name="<?= h($extensionName) ?>" value="1" form="extension-row-__ROW__" aria-label="<?= h($inlineLabel) ?>">
                                <span aria-hidden="true"></span>
                                <span class="extension-inline-flag-value" data-extension-flag-value>Não</span>
                            </label>
                        <?php elseif ($extensionField['type'] === 'textarea'): ?>
                            <textarea class="form-input extension-inline-input extension-notes-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" form="extension-row-__ROW__" rows="1" maxlength="2000" aria-label="<?= h($inlineLabel) ?>"></textarea>
                        <?php else: ?>
                            <input class="form-input extension-inline-input" id="<?= h($inlineInputId) ?>" name="<?= h($extensionName) ?>" form="extension-row-__ROW__" type="text" <?= isset($extensionField['max']) ? 'maxlength="' . h($extensionField['max']) . '"' : '' ?> aria-label="<?= h($inlineLabel) ?>">
                        <?php endif; ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        </template>
        <div class="alert alert-error extension-save-feedback" data-extension-feedback role="status" aria-live="polite" tabindex="-1" hidden></div>
    <?php else: ?><div class="empty-inline">Dados técnicos restritos a técnicos e administradores.</div><?php endif; ?>
</section>
