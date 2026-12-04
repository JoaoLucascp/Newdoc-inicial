<?php
$fieldsByName = [];
foreach ($fields as $field) {
    $fieldsByName[$field['name']] = $field;
}
$fieldGroups = $section['field_groups'] ?? [];
if ($fieldGroups === []) {
    $fieldGroups = [['fields' => array_keys($fieldsByName)]];
}
?>
<?php foreach ($fieldGroups as $fieldGroup): ?>
    <?php if (isset($fieldGroup['title'])): ?>
        <section class="newsic-field-group form-wide" aria-labelledby="<?= h($prefix . '-group-' . $fieldGroup['key']) ?>">
            <header class="newsic-field-group-head">
                <h3 id="<?= h($prefix . '-group-' . $fieldGroup['key']) ?>"><?= h($fieldGroup['title']) ?></h3>
                <p><?= h($fieldGroup['subtitle']) ?></p>
            </header>
            <div class="newsic-field-group-grid <?= ($fieldGroup['columns'] ?? 3) === 1 ? 'is-single-column' : '' ?>">
    <?php endif; ?>
    <?php foreach ($fieldGroup['fields'] as $fieldName): ?>
        <?php if (isset($fieldsByName[$fieldName])): ?>
            <?php $field = $fieldsByName[$fieldName]; require __DIR__ . '/_field.php'; ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (isset($fieldGroup['title'])): ?>
            </div>
        </section>
    <?php endif; ?>
<?php endforeach; ?>
