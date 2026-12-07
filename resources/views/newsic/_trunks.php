<?php

use NewDoc\Csrf;

$trunkFieldsByName = [];
foreach ($section['fields'] as $trunkField) {
    $trunkFieldsByName[$trunkField['name']] = $trunkField;
}
$trunkColumns = ['pilot_number', 'trunk_type', 'carrier', 'receives_calls', 'channel_quantity', 'ddrs', 'status', 'notes'];
$trunkNewState = ($formState['section'] ?? null) === 'trunks' && ($formState['record_id'] ?? null) === null;
$trunkCountLabel = (int) $section['record_count'] === 1 ? 'tronco' : 'troncos';

$renderTrunkControl = static function (array $field, mixed $value, string $formId, string $inputId, string $label): string {
    $name = (string) $field['name'];
    $attributes = 'id="' . h($inputId) . '" name="' . h($name) . '" form="' . h($formId) . '" aria-label="' . h($label) . '"';
    if ($value === null || $value === '') {
        $value = $field['default'] ?? '';
    }
    $value = (string) $value;
    if ($field['type'] === 'select') {
        $html = '<select class="form-select extension-inline-input" ' . $attributes . '>';
        if (!isset($field['default'])) {
            $html .= '<option value="">Não informado</option>';
        }
        foreach ($field['options'] as $optionValue => $optionLabel) {
            $selected = $value === (string) $optionValue ? ' selected' : '';
            $html .= '<option value="' . h((string) $optionValue) . '"' . $selected . '>' . h((string) $optionLabel) . '</option>';
        }

        return $html . '</select>';
    }
    if ($field['type'] === 'textarea') {
        $max = isset($field['max']) ? ' maxlength="' . h((string) $field['max']) . '"' : '';

        return '<textarea class="form-input extension-inline-input extension-notes-input" ' . $attributes . ' rows="1"' . $max . '>' . h($value) . '</textarea>';
    }
    $type = $field['type'] === 'number' ? 'number' : 'text';
    $extra = '';
    if (isset($field['max'])) {
        $extra .= ' maxlength="' . h((string) $field['max']) . '"';
    }
    if (isset($field['min'])) {
        $extra .= ' min="' . h((string) $field['min']) . '"';
    }
    if (!empty($field['required'])) {
        $extra .= ' required';
    }

    return '<input class="form-input extension-inline-input" type="' . $type . '" ' . $attributes . ' value="' . h($value) . '"' . $extra . '>';
};

$renderTrunkRow = static function (
    array $values,
    string $formId,
    string $idPrefix,
    string $recordId,
    string $rowClass,
    string $labelSuffix
) use ($trunkColumns, $trunkFieldsByName, $renderTrunkControl, $instance): string {
    $html = '<tr class="' . h($rowClass) . '">';
    $html .= $recordId !== ''
        ? '<td><input type="checkbox" data-trunk-select form="trunk-delete-form" name="ids[]" value="' . h($recordId) . '" aria-label="Selecionar tronco ' . h((string) ($values['pilot_number'] ?? '')) . '"></td>'
        : '<td></td>';
    foreach ($trunkColumns as $column) {
        $field = $trunkFieldsByName[$column];
        $control = $renderTrunkControl(
            $field,
            $values[$column] ?? '',
            $formId,
            $idPrefix . '-' . $column,
            $field['label'] . ' ' . $labelSuffix
        );
        $cellClass = in_array($column, ['ddrs', 'notes'], true) ? ' class="extension-notes"' : '';
        if ($column === 'pilot_number') {
            $control = '<form id="' . h($formId) . '" class="extension-row-form" data-trunk-row-form action="/newsic/' . h((string) $instance['id']) . '/dados" method="post">'
                . '<input type="hidden" name="_csrf" value="' . h(Csrf::token()) . '">'
                . '<input type="hidden" name="section" value="trunks">'
                . '<input type="hidden" name="record_id" value="' . h($recordId) . '">'
                . $control
                . '</form>';
        }
        $html .= '<td' . $cellClass . '>' . $control . '</td>';
    }

    return $html . '</tr>';
};
?>
<link rel="stylesheet" href="/assets/newsic-trunks.css?v=1.1">
<script src="/assets/newsic-record-grid.js?v=1" defer></script>
<script src="/assets/newsic-record-delete.js?v=1" defer></script>
<section class="panel newsic-card extensions-panel trunks-panel" id="troncos" data-trunks-panel>
    <div class="panel-heading newsic-card-head extensions-card-head">
        <div class="newsic-card-title">
            <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $sectionIcons['trunks'] ?></svg></span>
            <div><h2>Troncos</h2></div>
        </div>
        <?php if ($canManage): ?>
            <div class="extensions-toolbar trunks-toolbar">
                <button type="button" class="button button-primary" data-trunk-toggle aria-controls="trunk-rows">Novo tronco</button>
                <button type="button" class="button button-primary" data-trunk-save>Salvar</button>
                <form id="trunk-delete-form" data-trunk-delete-form action="/newsic/<?= h($instance['id']) ?>/troncos/excluir" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <button class="button button-secondary" type="submit" <?= $section['records'] === [] ? 'disabled' : '' ?>>Excluir</button>
                    <span class="field-help" data-trunk-selection-status role="status" hidden>0 selecionado(s)</span>
                </form>
            </div>
        <?php endif; ?>
        <span class="newsic-card-count"><?= h($section['record_count']) ?> <?= h($trunkCountLabel) ?></span>
    </div>
    <?php if ($canManage): ?>
        <?php if ($section['records'] === [] && !$trunkNewState): ?><div class="empty-inline">Nenhum tronco cadastrado.</div><?php endif; ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Lista de troncos; role horizontalmente para ver todos os campos">
            <table class="data-table extensions-table trunks-table">
                <thead><tr><th scope="col"><input type="checkbox" data-trunk-select-all aria-label="Selecionar todos os troncos exibidos"></th><?php foreach ($trunkColumns as $trunkColumn): ?><th scope="col"><?= h($trunkFieldsByName[$trunkColumn]['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody id="trunk-rows">
                    <?php foreach ($section['records'] as $record): ?>
                        <?php
                        $recordId = (int) $record['values']['id'];
                        $formStateMatches = ($formState['section'] ?? null) === 'trunks'
                            && (int) ($formState['record_id'] ?? 0) === $recordId;
                        $rowValues = $formStateMatches
                            ? array_replace($record['values'], $formState['values'] ?? [])
                            : $record['values'];
                        ?>
                        <?= $renderTrunkRow(
                            $rowValues,
                            'trunk-row-' . $recordId,
                            'trunk-' . $recordId,
                            (string) $recordId,
                            'extension-summary',
                            'do tronco ' . (string) ($rowValues['pilot_number'] ?? '')
                        ) ?>
                    <?php endforeach; ?>
                    <?php if ($trunkNewState): ?>
                        <?= $renderTrunkRow(
                            $formState['values'] ?? [],
                            'trunk-row-novo',
                            'trunk-novo',
                            '',
                            'extension-summary extension-new-row',
                            'do novo tronco'
                        ) ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <template data-trunk-row-template>
            <?= $renderTrunkRow([], 'trunk-row-__ROW__', 'trunk-new-__ROW__', '', 'extension-summary extension-new-row', 'do novo tronco') ?>
        </template>
        <div class="alert alert-error extension-save-feedback" data-trunk-feedback role="status" aria-live="polite" tabindex="-1" hidden></div>
    <?php else: ?>
        <div class="empty-inline"><?= (int) $section['record_count'] > 0 ? 'Dados técnicos restritos a técnicos e administradores.' : 'Nenhum registro cadastrado.' ?></div>
    <?php endif; ?>
</section>
