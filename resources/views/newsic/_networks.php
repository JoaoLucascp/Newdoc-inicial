<?php

use NewDoc\Csrf;

$canAdd = $canAdd ?? ($canManage ?? false);
$canEdit = $canEdit ?? ($canManage ?? false);
$canDelete = $canDelete ?? ($canManage ?? false);

$networkFields = [];
foreach ($section['fields'] as $networkField) {
    $networkFields[$networkField['name']] = $networkField;
}
$networkGroups = array_values(array_filter(
    $section['field_groups'] ?? [],
    static fn (array $group): bool => !empty($group['fields'])
));
$networkNewState = ($formState['section'] ?? null) === 'networks' && ($formState['record_id'] ?? null) === null;
$networkCountLabel = (int) $section['record_count'] === 1 ? 'rede' : 'redes';

$renderNetworkField = static function (array $field, mixed $value, string $formId, string $idPrefix, ?int $secretRecordId): string {
    $name = (string) $field['name'];
    $inputId = $idPrefix . '-' . $name;
    $common = 'id="' . h($inputId) . '" name="' . h($name) . '" form="' . h($formId) . '"';
    $max = isset($field['max']) ? ' maxlength="' . h((string) $field['max']) . '"' : '';

    if ($field['type'] === 'secret') {
        $control = '<div class="form-field extension-password-field">'
            . '<input class="form-input" ' . $common . ' type="password" autocomplete="new-password"'
            . ($secretRecordId !== null ? ' placeholder="********"' : '') . '>';
        if ($secretRecordId !== null) {
            $credentialStylesLoaded = true;
            $credentialTarget = 'newsic_network';
            $credentialId = $secretRecordId;
            $credentialInputId = $inputId;
            ob_start();
            require dirname(__DIR__) . '/partials/credential.php';
            $control .= '<form class="extension-credential-form"><input type="hidden" name="_csrf" value="' . h(Csrf::token()) . '">' . ob_get_clean() . '</form>';
        }
        $control .= '</div>';
    } elseif ($field['type'] === 'textarea') {
        $control = '<textarea class="form-input" ' . $common . ' rows="4"' . $max . '>' . h((string) $value) . '</textarea>';
    } else {
        $control = '<input class="form-input" type="text" ' . $common . ' value="' . h((string) $value) . '"' . $max . '>';
    }

    return '<div class="network-field">'
        . '<label class="network-label" for="' . h($inputId) . '">' . h((string) $field['label']) . '</label>'
        . $control
        . '</div>';
};

$renderNetworkRecord = static function (
    array $values,
    ?int $recordId,
    bool $hasPassword,
    string $formId,
    string $idPrefix,
    bool $isNew,
    bool $dirty = false
) use ($networkGroups, $networkFields, $renderNetworkField, $instance, $canEdit): string {
    $html = '<article class="network-record' . ($isNew ? ' network-record-new' : '') . '"' . ($isNew ? ' data-network-new' : '') . '>'
        . '<form id="' . h($formId) . '" class="network-row-form" data-network-row-form' . ($dirty ? ' data-network-dirty="1"' : '')
        . ' action="/newsic/' . h((string) $instance['id']) . '/dados" method="post">'
        . '<input type="hidden" name="_csrf" value="' . h(Csrf::token()) . '">'
        . '<input type="hidden" name="section" value="networks">'
        . '<input type="hidden" name="record_id" value="' . h((string) ($recordId ?? '')) . '">'
        . '</form>'
        . '<div class="network-groups">';
    foreach ($networkGroups as $group) {
        $headingId = $idPrefix . '-group-' . $group['key'];
        $html .= '<section class="network-group network-group-' . h((string) $group['key']) . '" aria-labelledby="' . h($headingId) . '">'
            . '<header class="network-group-head"><h3 id="' . h($headingId) . '">' . h((string) $group['title']) . '</h3>' . '</header>'
            . '<div class="network-group-fields' . (($group['columns'] ?? 2) === 1 ? ' is-single-column' : '') . '">';
        foreach ($group['fields'] as $fieldName) {
            if (!isset($networkFields[$fieldName])) {
                continue;
            }
            $field = $networkFields[$fieldName];
            $html .= $renderNetworkField(
                $field,
                $values[$fieldName] ?? '',
                $formId,
                $idPrefix,
                $field['type'] === 'secret' && $hasPassword ? $recordId : null
            );
        }
        $html .= '</div></section>';
    }

    $html .= '</div></article>';

    return ($recordId !== null && !$canEdit) ? \NewDoc\Auth::disableControls($html) : $html;
};
?>
<link rel="stylesheet" href="/assets/credentials.css?v=1">
<link rel="stylesheet" href="/assets/newsic-networks.css?v=5">
<script src="/assets/newsic-networks.js?v=3" defer></script>
<section class="panel newsic-card extensions-panel networks-panel" id="redes" data-networks-panel>
    <div class="panel-heading newsic-card-head extensions-card-head">
        <div class="newsic-card-title">
            <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $sectionIcons['networks'] ?></svg></span>
            <div><h2>Redes</h2></div>
        </div>
        <?php if ($canManage): ?>
            <div class="extensions-toolbar networks-toolbar">
                <button type="button" class="button button-primary" data-network-save<?= ($canAdd || $canEdit) ? '' : ' disabled hidden style="display:none"' ?>>Salvar</button>
            </div>
        <?php endif; ?>
        <span class="newsic-card-count"><?= h($section['record_count']) ?> <?= h($networkCountLabel) ?></span>
    </div>
    <?php if ($canManage): ?>
        <div class="network-records" id="network-records">
            <?php foreach ($section['records'] as $record): ?>
                <?php
                $recordId = (int) $record['values']['id'];
                $formStateMatches = ($formState['section'] ?? null) === 'networks'
                    && (int) ($formState['record_id'] ?? 0) === $recordId;
                $recordValues = $formStateMatches
                    ? array_replace($record['values'], $formState['values'] ?? [])
                    : $record['values'];
                ?>
                <?= $renderNetworkRecord(
                    $recordValues,
                    $recordId,
                    !empty($record['secret_fields']['device_password']),
                    'network-row-' . $recordId,
                    'network-' . $recordId,
                    false,
                    $formStateMatches
                ) ?>
            <?php endforeach; ?>
            <?php if (($section['records'] === [] || $networkNewState) && $canAdd): ?>
                <?= $renderNetworkRecord(
                    $networkNewState ? ($formState['values'] ?? []) : [],
                    null,
                    false,
                    'network-row-novo',
                    'network-novo',
                    true,
                    $networkNewState
                ) ?>
            <?php endif; ?>
        </div>
        <div class="alert alert-error extension-save-feedback" data-network-feedback role="status" aria-live="polite" tabindex="-1" hidden></div>
    <?php else: ?>
        <div class="empty-inline"><?= (int) $section['record_count'] > 0 ? 'Dados técnicos restritos a técnicos e administradores.' : 'Nenhum registro cadastrado.' ?></div>
    <?php endif; ?>
</section>
