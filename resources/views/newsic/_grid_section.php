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
$gridRowsId = $grid['key'] . '-rows';
$gridDeleteFormId = $grid['key'] . '-delete-form';
$gridDeleteUrl = '/newsic/' . (int) $instance['id'] . '/' . $grid['anchor'] . '/excluir';

$recordGrid = [
    'prefix' => 'grid',
    'key' => $grid['key'],
    'anchor' => $grid['anchor'],
    'title' => $section['label'],
    'icon' => $sectionIcons[$section['type']] ?? '',
    'singular' => $grid['singular'],
    'plural' => $grid['plural'],
    'count_singular' => $grid['singular'],
    'count_plural' => $grid['plural'],
    'empty_text' => $grid['empty'],
    'new_label' => $grid['new'],
    'of' => $grid['of'],
    'of_new' => $grid['of_new'],
    'select_all_label' => 'Selecionar todos os registros exibidos',
    'select_attr' => 'data-grid-select',
    'select_all_attr' => 'data-grid-select-all',
    'dirty_attr' => 'data-grid-dirty',
    'row_form_attr' => 'data-grid-row-form',
    'table_class' => 'grid-table ' . $grid['key'] . '-table',
    'toolbar_class' => 'grid-toolbar',
    'panel_class' => 'grid-panel ' . $grid['key'] . '-panel',
    'panel_attrs' => 'data-grid-panel="' . h($section['type']) . '" data-grid-plural="' . h($grid['delete_plural']) . '"',
    'toggle_attr' => 'data-grid-toggle',
    'save_attr' => 'data-grid-save',
    'delete_form_attr' => 'data-grid-delete-form',
    'selection_status_attr' => 'data-grid-selection-status',
    'feedback_attr' => 'data-grid-feedback',
    'template_attr' => 'data-grid-row-template',
    'rows_id' => $gridRowsId,
    'delete_form_id' => $gridDeleteFormId,
    'delete_url' => $gridDeleteUrl,
    'section_value' => $section['type'],
    'select_cell_class' => 'grid-select-cell',
    'colgroup' => true,
    'rows_data_attr' => ' data-grid-rows',
    'notes_columns' => ['notes'],
    'columns' => $grid['columns'],
    'fields' => $section['fields'],
    'records' => $section['records'],
];

if (empty($gridAssetsLoaded)) {
    $gridAssetsLoaded = true;
    echo '<link rel="stylesheet" href="/assets/newsic-grids.css?v=2">' . "\n";
    echo '<script src="/assets/newsic-record-grid.js?v=1" defer></script>' . "\n";
    echo '<script src="/assets/newsic-record-delete.js?v=1" defer></script>' . "\n";
}

require __DIR__ . '/_record_grid.php';
