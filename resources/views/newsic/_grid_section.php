<?php

use NewDoc\Csrf;

$gridDefinitions = [
    'routings' => [
        'key' => 'routing',
        'anchor' => 'direcionamentos',
        'singular' => 'direcionamento',
        'plural' => 'direcionamentos',
        'delete_plural' => 'direcionamentos',
        'new' => 'Novo direcionamento',
        'empty' => 'Nenhum direcionamento cadastrado.',
        'of' => 'do direcionamento',
        'of_new' => 'do novo direcionamento',
        'columns' => ['number', 'name', 'forwarding', 'recording', 'destination', 'notes'],
    ],
    'ura_options' => [
        'key' => 'ura',
        'anchor' => 'ura',
        'singular' => 'opção',
        'plural' => 'opções',
        'delete_plural' => 'opções de URA',
        'new' => 'Nova opção',
        'empty' => 'Nenhuma opção cadastrada.',
        'of' => 'da opção',
        'of_new' => 'da nova opção',
        'columns' => ['ura_type', 'option', 'schedule', 'recording', 'destination', 'notes'],
    ],
];
$grid = $gridDefinitions[$section['type']];
$gridFields = [];
foreach ($section['fields'] as $gridField) {
    $gridFields[$gridField['name']] = $gridField;
}
$gridNewState = ($formState['section'] ?? null) === $section['type'] && ($formState['record_id'] ?? null) === null;
$gridCountLabel = (int) $section['record_count'] === 1 ? $grid['singular'] : $grid['plural'];
$gridRowsId = $grid['key'] . '-rows';
$gridDeleteFormId = $grid['key'] . '-delete-form';
$gridDeleteUrl = '/newsic/' . (int) $instance['id'] . '/' . $grid['anchor'] . '/excluir';

$renderGridControl = static function (array $field, mixed $value, string $formId, string $inputId, string $label): string {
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
    $max = isset($field['max']) ? ' maxlength="' . h((string) $field['max']) . '"' : '';
    if ($field['type'] === 'textarea') {
        return '<textarea class="form-input extension-inline-input extension-notes-input" ' . $attributes . ' rows="1"' . $max . '>' . h($value) . '</textarea>';
    }

    return '<input class="form-input extension-inline-input" type="text" ' . $attributes . ' value="' . h($value) . '"' . $max . '>';
};

$renderGridRow = static function (
    array $values,
    string $formId,
    string $idPrefix,
    string $recordId,
    string $rowClass,
    string $labelSuffix,
    bool $dirty
) use ($grid, $gridFields, $gridDeleteFormId, $renderGridControl, $instance, $section): string {
    $html = '<tr class="' . h($rowClass) . '">';
    $html .= $recordId !== ''
        ? '<td class="grid-select-cell"><input type="checkbox" data-grid-select form="' . h($gridDeleteFormId) . '" name="ids[]" value="' . h($recordId)
            . '" aria-label="Selecionar ' . h($grid['singular'] . ' ' . (string) ($values[$grid['columns'][0]] ?? '')) . '"></td>'
        : '<td class="grid-select-cell"></td>';
    foreach ($grid['columns'] as $index => $column) {
        $field = $gridFields[$column];
        $control = $renderGridControl(
            $field,
            $values[$column] ?? '',
            $formId,
            $idPrefix . '-' . $column,
            $field['label'] . ' ' . $labelSuffix
        );
        if ($index === 0) {
            $control = '<form id="' . h($formId) . '" class="extension-row-form" data-grid-row-form' . ($dirty ? ' data-grid-dirty="1"' : '')
                . ' action="/newsic/' . h((string) $instance['id']) . '/dados" method="post">'
                . '<input type="hidden" name="_csrf" value="' . h(Csrf::token()) . '">'
                . '<input type="hidden" name="section" value="' . h((string) $section['type']) . '">'
                . '<input type="hidden" name="record_id" value="' . h($recordId) . '">'
                . $control
                . '</form>';
        }
        $html .= '<td' . ($column === 'notes' ? ' class="extension-notes"' : '') . '>' . $control . '</td>';
    }

    return $html . '</tr>';
};
?>
<?php if (empty($gridAssetsLoaded)): ?>
    <?php $gridAssetsLoaded = true; ?>
    <link rel="stylesheet" href="/assets/newsic-grids.css?v=2">
    <script src="/assets/newsic-record-grid.js?v=1" defer></script>
    <script src="/assets/newsic-record-delete.js?v=1" defer></script>
<?php endif; ?>
<section class="panel newsic-card extensions-panel grid-panel <?= h($grid['key']) ?>-panel" id="<?= h($grid['anchor']) ?>" data-grid-panel="<?= h($section['type']) ?>" data-grid-plural="<?= h($grid['delete_plural']) ?>">
    <div class="panel-heading newsic-card-head extensions-card-head">
        <div class="newsic-card-title">
            <span class="newsic-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $sectionIcons[$section['type']] ?? '' ?></svg></span>
            <div><h2><?= h($section['label']) ?></h2></div>
        </div>
        <?php if ($canManage): ?>
            <div class="extensions-toolbar grid-toolbar">
                <button type="button" class="button button-primary" data-grid-toggle aria-controls="<?= h($gridRowsId) ?>"><?= h($grid['new']) ?></button>
                <button type="button" class="button button-primary" data-grid-save>Salvar</button>
                <form id="<?= h($gridDeleteFormId) ?>" data-grid-delete-form action="<?= h($gridDeleteUrl) ?>" method="post">
                    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <button class="button button-secondary" type="submit" <?= $section['records'] === [] ? 'disabled' : '' ?>>Excluir</button>
                    <span class="field-help" data-grid-selection-status role="status" hidden>0 selecionado(s)</span>
                </form>
            </div>
        <?php endif; ?>
        <span class="newsic-card-count"><?= h($section['record_count']) ?> <?= h($gridCountLabel) ?></span>
    </div>
    <?php if ($canManage): ?>
        <?php if ($section['records'] === [] && !$gridNewState): ?><div class="empty-inline"><?= h($grid['empty']) ?></div><?php endif; ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Lista de <?= h($grid['plural']) ?>; role horizontalmente para ver todos os campos">
            <table class="data-table extensions-table grid-table <?= h($grid['key']) ?>-table">
                <colgroup><col class="grid-col-select"><?php foreach ($grid['columns'] as $gridColumn): ?><col class="grid-col-<?= h($gridColumn) ?>"><?php endforeach; ?></colgroup>
                <thead><tr><th scope="col" class="grid-select-cell"><input type="checkbox" data-grid-select-all aria-label="Selecionar todos os registros exibidos"></th><?php foreach ($grid['columns'] as $gridColumn): ?><th scope="col"><?= h($gridFields[$gridColumn]['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody id="<?= h($gridRowsId) ?>" data-grid-rows>
                    <?php foreach ($section['records'] as $record): ?>
                        <?php
                        $recordId = (int) $record['values']['id'];
                        $formStateMatches = ($formState['section'] ?? null) === $section['type']
                            && (int) ($formState['record_id'] ?? 0) === $recordId;
                        $rowValues = $formStateMatches
                            ? array_replace($record['values'], $formState['values'] ?? [])
                            : $record['values'];
                        ?>
                        <?= $renderGridRow(
                            $rowValues,
                            $grid['key'] . '-row-' . $recordId,
                            $grid['key'] . '-' . $recordId,
                            (string) $recordId,
                            'extension-summary',
                            trim($grid['of'] . ' ' . (string) ($rowValues[$grid['columns'][0]] ?? '')),
                            $formStateMatches
                        ) ?>
                    <?php endforeach; ?>
                    <?php if ($gridNewState): ?>
                        <?= $renderGridRow(
                            $formState['values'] ?? [],
                            $grid['key'] . '-row-novo',
                            $grid['key'] . '-novo',
                            '',
                            'extension-summary extension-new-row',
                            $grid['of_new'],
                            true
                        ) ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <template data-grid-row-template>
            <?= $renderGridRow([], $grid['key'] . '-row-__ROW__', $grid['key'] . '-new-__ROW__', '', 'extension-summary extension-new-row', $grid['of_new'], false) ?>
        </template>
        <div class="alert alert-error extension-save-feedback" data-grid-feedback role="status" aria-live="polite" tabindex="-1" hidden></div>
    <?php else: ?>
        <div class="empty-inline"><?= (int) $section['record_count'] > 0 ? 'Dados técnicos restritos a técnicos e administradores.' : 'Nenhum registro cadastrado.' ?></div>
    <?php endif; ?>
</section>
