<?php

use NewDoc\Csrf;

$canAdd = $canAdd ?? ($canManage ?? false);
$canEdit = $canEdit ?? ($canManage ?? false);
$canDelete = $canDelete ?? ($canManage ?? false);

$recordGridFields = [];
foreach ($recordGrid['fields'] as $recordGridField) {
    $recordGridFields[$recordGridField['name']] = $recordGridField;
}
$recordGridNewState = ($formState['section'] ?? null) === $recordGrid['section_value'] && ($formState['record_id'] ?? null) === null;
$recordGridCountLabel = (int) $section['record_count'] === 1 ? $recordGrid['count_singular'] : $recordGrid['count_plural'];

$renderRecordGridControl = static function (array $field, mixed $value, string $formId, string $inputId, string $label): string {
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

$renderRecordGridRow = static function (
    array $values,
    string $formId,
    string $idPrefix,
    string $recordId,
    string $rowClass,
    string $labelSuffix,
    bool $dirty
) use ($recordGrid, $recordGridFields, $renderRecordGridControl, $instance, $section, $canEdit, $canDelete): string {
    $selectCell = $recordGrid['select_cell_class'] === ''
        ? '<td>'
        : '<td class="' . h($recordGrid['select_cell_class']) . '">';
    $html = '<tr class="' . h($rowClass) . '">';
    $html .= $recordId !== ''
        ? $selectCell . '<input type="checkbox" ' . $recordGrid['select_attr'] . ($canDelete ? '' : ' disabled hidden style="display:none"') . ' form="' . h($recordGrid['delete_form_id']) . '" name="ids[]" value="' . h($recordId) . '" aria-label="Selecionar ' . h($recordGrid['singular'] . ' ' . (string) ($values[$recordGrid['columns'][0]] ?? '')) . '"></td>'
        : $selectCell . '</td>';
    foreach ($recordGrid['columns'] as $index => $column) {
        $field = $recordGridFields[$column];
        $control = $renderRecordGridControl(
            $field,
            $values[$column] ?? '',
            $formId,
            $idPrefix . '-' . $column,
            $field['label'] . ' ' . $labelSuffix
        );
        $cellClass = in_array($column, $recordGrid['notes_columns'], true) ? ' class="extension-notes"' : '';
        if ($index === 0) {
            $dirtyAttribute = $recordGrid['dirty_attr'] !== '' && $dirty ? ' ' . $recordGrid['dirty_attr'] . '="1"' : '';
            $control = '<form id="' . h($formId) . '" class="extension-row-form" ' . $recordGrid['row_form_attr'] . $dirtyAttribute
                . ' action="/newsic/' . h((string) $instance['id']) . '/dados" method="post">'
                . '<input type="hidden" name="_csrf" value="' . h(Csrf::token()) . '">'
                . '<input type="hidden" name="section" value="' . h($recordGrid['section_value']) . '">'
                . '<input type="hidden" name="record_id" value="' . h($recordId) . '">'
                . $control
                . '</form>';
        }
        $html .= '<td' . $cellClass . '>' . $control . '</td>';
    }

    $html .= '</tr>';

    return ($recordId !== '' && !$canEdit) ? \NewDoc\Auth::disableControls($html) : $html;
};

$recordGridLabelSuffix = static fn (array $values): string => trim($recordGrid['of'] . ' ' . (string) ($values[$recordGrid['columns'][0]] ?? ''));
?>
<section class="panel newsic-card extensions-panel <?= h($recordGrid['panel_class']) ?>" id="<?= h($recordGrid['anchor']) ?>" <?= $recordGrid['panel_attrs'] ?>>
    <div class="panel-heading newsic-card-head extensions-card-head">
        <div class="newsic-card-title">
            <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $recordGrid['icon'] ?></svg></span>
            <div><h2><?= h($recordGrid['title']) ?></h2></div>
        </div>
        <?php if ($canManage): ?>
            <div class="extensions-toolbar <?= h($recordGrid['toolbar_class']) ?>">
                <button type="button" class="button button-primary" <?= $recordGrid['toggle_attr'] ?><?= $canAdd ? '' : ' disabled hidden style="display:none"' ?> aria-controls="<?= h($recordGrid['rows_id']) ?>"><?= h($recordGrid['new_label']) ?></button>
                <button type="button" class="button button-primary" <?= $recordGrid['save_attr'] ?><?= ($canAdd || $canEdit) ? '' : ' disabled hidden style="display:none"' ?>>Salvar</button>
                <form id="<?= h($recordGrid['delete_form_id']) ?>" <?= $recordGrid['delete_form_attr'] ?><?= $canDelete ? '' : ' hidden style="display:none"' ?> action="<?= h($recordGrid['delete_url']) ?>" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <button class="button button-secondary" type="submit" <?= ($section['records'] === [] || !$canDelete) ? 'disabled' : '' ?>>Excluir</button>
                    <span class="field-help" <?= $recordGrid['selection_status_attr'] ?> role="status" hidden>0 selecionado(s)</span>
                </form>
            </div>
        <?php endif; ?>
        <span class="newsic-card-count"><?= h($section['record_count']) ?> <?= h($recordGridCountLabel) ?></span>
    </div>
    <?php if ($canManage): ?>
        <?php if ($section['records'] === [] && !$recordGridNewState): ?><div class="empty-inline"><?= h($recordGrid['empty_text']) ?></div><?php endif; ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Lista de <?= h($recordGrid['plural']) ?>; role horizontalmente para ver todos os campos">
            <table class="data-table extensions-table <?= h($recordGrid['table_class']) ?>">
                <?php if ($recordGrid['colgroup']): ?><colgroup><col class="grid-col-select"><?php foreach ($recordGrid['columns'] as $recordGridColumn): ?><col class="grid-col-<?= h($recordGridColumn) ?>"><?php endforeach; ?></colgroup><?php endif; ?>
                <thead><tr><th scope="col"<?= $recordGrid['select_cell_class'] === '' ? '' : ' class="' . h($recordGrid['select_cell_class']) . '"' ?>><input type="checkbox" <?= $recordGrid['select_all_attr'] ?><?= $canDelete ? '' : ' disabled hidden style="display:none"' ?> aria-label="<?= h($recordGrid['select_all_label']) ?>"></th><?php foreach ($recordGrid['columns'] as $recordGridColumn): ?><th scope="col"><?= h($recordGridFields[$recordGridColumn]['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody id="<?= h($recordGrid['rows_id']) ?>"<?= $recordGrid['rows_data_attr'] ?>>
                    <?php foreach ($section['records'] as $record): ?>
                        <?php
                        $recordId = (int) $record['values']['id'];
                        $formStateMatches = ($formState['section'] ?? null) === $recordGrid['section_value']
                            && (int) ($formState['record_id'] ?? 0) === $recordId;
                        $rowValues = $formStateMatches
                            ? array_replace($record['values'], $formState['values'] ?? [])
                            : $record['values'];
                        ?>
                        <?= $renderRecordGridRow(
                            $rowValues,
                            $recordGrid['key'] . '-row-' . $recordId,
                            $recordGrid['key'] . '-' . $recordId,
                            (string) $recordId,
                            'extension-summary',
                            $recordGridLabelSuffix($rowValues),
                            $formStateMatches
                        ) ?>
                    <?php endforeach; ?>
                    <?php if ($recordGridNewState): ?>
                        <?= $renderRecordGridRow(
                            $formState['values'] ?? [],
                            $recordGrid['key'] . '-row-novo',
                            $recordGrid['key'] . '-novo',
                            '',
                            'extension-summary extension-new-row',
                            $recordGrid['of_new'],
                            true
                        ) ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <template <?= $recordGrid['template_attr'] ?>>
            <?= $renderRecordGridRow([], $recordGrid['key'] . '-row-__ROW__', $recordGrid['key'] . '-new-__ROW__', '', 'extension-summary extension-new-row', $recordGrid['of_new'], false) ?>
        </template>
        <div class="alert alert-error extension-save-feedback" <?= $recordGrid['feedback_attr'] ?> role="status" aria-live="polite" tabindex="-1" hidden></div>
    <?php else: ?>
        <div class="empty-inline"><?= (int) $section['record_count'] > 0 ? 'Dados técnicos restritos a técnicos e administradores.' : 'Nenhum registro cadastrado.' ?></div>
    <?php endif; ?>
</section>
