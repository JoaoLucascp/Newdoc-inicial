<?php

use NewDoc\Csrf;

$recordGrid = [
    'prefix' => 'trunk',
    'key' => 'trunk',
    'anchor' => 'troncos',
    'title' => 'Troncos',
    'icon' => $sectionIcons['trunks'],
    'singular' => 'tronco',
    'plural' => 'troncos',
    'count_singular' => 'tronco',
    'count_plural' => 'troncos',
    'empty_text' => 'Nenhum tronco cadastrado.',
    'new_label' => 'Novo tronco',
    'of' => 'do tronco',
    'of_new' => 'do novo tronco',
    'select_all_label' => 'Selecionar todos os troncos exibidos',
    'select_attr' => 'data-trunk-select',
    'select_all_attr' => 'data-trunk-select-all',
    'dirty_attr' => '',
    'row_form_attr' => 'data-trunk-row-form',
    'table_class' => 'trunks-table',
    'toolbar_class' => 'trunks-toolbar',
    'panel_class' => 'trunks-panel',
    'panel_attrs' => 'data-trunks-panel',
    'toggle_attr' => 'data-trunk-toggle',
    'save_attr' => 'data-trunk-save',
    'delete_form_attr' => 'data-trunk-delete-form',
    'selection_status_attr' => 'data-trunk-selection-status',
    'feedback_attr' => 'data-trunk-feedback',
    'template_attr' => 'data-trunk-row-template',
    'rows_id' => 'trunk-rows',
    'delete_form_id' => 'trunk-delete-form',
    'delete_url' => '/newsic/' . (int) $instance['id'] . '/troncos/excluir',
    'section_value' => 'trunks',
    'select_cell_class' => '',
    'colgroup' => false,
    'rows_data_attr' => '',
    'notes_columns' => ['ddrs', 'notes'],
    'columns' => ['pilot_number', 'trunk_type', 'carrier', 'receives_calls', 'channel_quantity', 'ddrs', 'status', 'notes'],
    'fields' => $section['fields'],
    'records' => $section['records'],
];
?>
<link rel="stylesheet" href="/assets/newsic-trunks.css?v=1.1">
<script src="/assets/newsic-record-grid.js?v=1" defer></script>
<script src="/assets/newsic-record-delete.js?v=1" defer></script>
<?php require __DIR__ . '/_record_grid.php'; ?>
