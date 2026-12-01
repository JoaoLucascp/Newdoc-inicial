<?php

use NewDoc\Csrf;

$title = 'Nova Instância Newbot';
$active = 'newbot';
$companyId = (int) $company['id'];
$statusLabels = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção', 'pendente' => 'Pendente'];
$instanceStatuses = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção'];
$instanceValues = $instance;
$documents = $documents ?? [];
$errors = $errors ?? [];
$pendingChildren = $pendingChildren ?? [];
require __DIR__ . '/_spec.php';

$pending = [];
$secretLost = [];
foreach ($childSections as $type => $definition) {
    $rows = is_array($pendingChildren[$type] ?? null) ? array_values($pendingChildren[$type]) : [];
    foreach (array_slice($rows, 0, 50) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $values = [];
        foreach ($definition['fields'] as $name => $field) {
            $value = is_string($row[$name] ?? null) ? $row[$name] : '';
            if ($field['type'] === 'secret') {
                $secretLost[$type] = ($secretLost[$type] ?? false) || $value !== '';
                $value = '';
            }
            $values[$name] = $value;
        }
        $pending[$type][] = $values;
    }
}
$hiddenInputs = static function (string $type, int $index, array $values): string {
    $html = '<span data-nbc-hidden>';
    foreach ($values as $name => $value) {
        if ($value === '') {
            continue;
        }
        $html .= '<input type="hidden" form="nbi-instance-form" name="children[' . h($type) . '][' . $index . '][' . h($name) . ']" value="' . h($value) . '" data-nbc-field="' . h($name) . '">';
    }

    return $html . '</span>';
};
$actions = static function (string $hiddenHtml) use ($iconEdit, $iconTrash): string {
    return '<td class="nbi-actions-col"><div class="nbi-actions-cell">'
        . '<button class="nbi-icon nbi-icon-edit" type="button" data-nbc-edit aria-label="Editar registro" title="Editar registro">' . $iconEdit . '</button>'
        . '<button class="nbi-icon nbi-icon-danger" type="button" data-nbc-remove aria-label="Remover da lista" title="Remover da lista">' . $iconTrash . '</button>'
        . '</div>' . $hiddenHtml . '</td>';
};
?>
<link rel="stylesheet" href="/assets/newbot-form.css?v=2">
<link rel="stylesheet" href="/assets/newbot-instance.css?v=2">
<script src="/assets/newbot-form.js?v=2" defer></script>
<script src="/assets/newbot-instance.js?v=1" defer></script>
<script src="/assets/newbot-create.js?v=1" defer></script>
<div class="nb-page">
<nav class="nb-crumbs" aria-label="Trilha de navegação"><a href="/">Início</a><span aria-hidden="true">›</span><a href="/newbot">Newbot</a><span aria-hidden="true">›</span><a href="/empresas/<?= $companyId ?>/newbot">Instâncias</a><span aria-hidden="true">›</span><span aria-current="page">Nova Instância</span></nav>
<header class="nb-head"><div><h1><?= h($company['name']) ?></h1><p>Cadastre e gerencie a instância do Newbot.</p></div></header>

<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert">
        <strong>Não foi possível salvar a instância:</strong>
        <ul><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<form id="nbi-instance-form" action="/empresas/<?= $companyId ?>/newbot" method="post">
<input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
<section class="nb-card" aria-labelledby="nbi-data-title">
<div class="nb-card-head"><div class="nbi-head-main"><span class="nbi-title-icon" aria-hidden="true"><?= $iconDb ?></span><div><h2 id="nbi-data-title">Dados da Instância</h2><p>Identificação e situação operacional do robô.</p></div></div></div>
<div class="nb-grid">
<label class="nb-field" for="nbi-internal-id"><span>ID interno do Newdoc</span><input class="nb-input" id="nbi-internal-id" value="Gerado ao salvar" readonly></label>
<label class="nb-field" for="instance_name"><span>Nome da Instância</span><input class="nb-input" id="instance_name" name="instance_name" maxlength="160" value="<?= h($instanceValues['instance_name'] ?? '') ?>" placeholder="Digite o nome da instância..."></label>
<label class="nb-field" for="status"><span>Status <em>*</em></span><select class="nb-select" id="status" name="status" required><?php foreach ($instanceStatuses as $key => $label): ?><option value="<?= h($key) ?>" <?= ($instanceValues['status'] ?? 'ativo') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
<label class="nb-field" for="source_document_id"><span>Documento de Origem</span><select class="nb-select" id="source_document_id" name="source_document_id"><option value="">Sem vínculo</option><?php foreach ($documents as $document): ?><option value="<?= h($document['id']) ?>" <?= (string) ($instanceValues['source_document_id'] ?? '') === (string) $document['id'] ? 'selected' : '' ?>>#<?= h($document['id']) ?> · <?= h($document['original_filename']) ?><?= $document['company_id'] === null ? ' · sem empresa' : '' ?></option><?php endforeach; ?></select></label>
<label class="nb-field" for="instance_code"><span>ID da Instância</span><input class="nb-input" id="instance_code" name="instance_code" maxlength="160" value="<?= h($instanceValues['instance_code'] ?? '') ?>" placeholder="Ex.: newtel-comercial"></label>
<label class="nb-field" for="access_link"><span>Link de acesso</span><input class="nb-input" id="access_link" name="access_link" type="url" maxlength="500" value="<?= h($instanceValues['access_link'] ?? '') ?>" placeholder="https://"></label>
<label class="nb-field nb-wide" for="notes"><span>Observações</span><textarea class="nb-textarea" id="notes" name="notes" rows="3" maxlength="2000" data-nb-counter="nb-count" aria-describedby="nb-count"><?= h($instanceValues['notes'] ?? '') ?></textarea><small class="nb-counter" id="nb-count"><?= h((string) mb_strlen((string) ($instanceValues['notes'] ?? ''))) ?>/2000</small></label>
</div>
</section>
</form>

<?php foreach ($layout as $group): ?>
<div class="nbi-row nbi-row-<?= count($group) ?>">
<?php foreach ($group as $type): ?>
    <?php
    $spec = $tables[$type];
    $rows = $pending[$type] ?? [];
    ?>
    <section class="nbi-card" aria-labelledby="nbi-title-<?= h($type) ?>" data-nbc-section="<?= h($type) ?>">
        <div class="nbi-card-head">
            <h2 id="nbi-title-<?= h($type) ?>"><span class="nbi-title-icon" aria-hidden="true"><?= $titleIcons[$type] ?? '' ?></span><?= h($spec['title']) ?></h2>
            <button class="nbi-add" type="button" data-nbc-add><?= $iconPlus ?><?= h($spec['add']) ?></button>
        </div>
        <?php if (!empty($secretLost[$type])): ?>
            <div class="nbi-note">Por segurança, as senhas não são preservadas quando a validação falha. Edite o registro e digite a senha novamente.</div>
        <?php endif; ?>
        <div class="nbi-table-wrap">
            <table class="nbi-table">
                <thead>
                    <tr>
                        <?php foreach ($spec['columns'] as $column): ?><th data-nbc-col="<?= h($column['name']) ?>" data-kind="<?= h($column['kind'] ?? 'text') ?>"><?= h($column['label']) ?></th><?php endforeach; ?>
                        <th class="nbi-actions-col">Ações</th>
                    </tr>
                </thead>
                <tbody data-nbc-rows>
                    <tr data-nbc-empty<?= $rows === [] ? '' : ' hidden' ?>><td class="nbi-note" colspan="<?= count($spec['columns']) + 1 ?>">Nenhum registro adicionado. Os registros são gravados ao salvar a instância.</td></tr>
                    <?php foreach ($rows as $index => $values): ?>
                        <tr data-nbc-row>
                            <?php foreach ($spec['columns'] as $column): ?><td><?= $cell(['values' => $values, 'secret_fields' => []], $column) ?></td><?php endforeach; ?>
                            <?= $actions($hiddenInputs($type, (int) $index, $values)) ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endforeach; ?>
</div>
<?php endforeach; ?>

<div class="nb-actions nbi-sticky">
    <a class="nb-btn nb-btn-quiet" href="/empresas/<?= $companyId ?>/newbot">Voltar</a>
    <button class="nb-btn nb-btn-primary" type="submit" form="nbi-instance-form"><?= $iconSave ?>Salvar Instância</button>
</div>

<template id="nbc-actions"><?= $actions('<span data-nbc-hidden></span>') ?></template>

<?php foreach ($layout as $group): ?>
    <?php foreach ($group as $type): ?>
        <?php
        $spec = $tables[$type];
        $definition = $childSections[$type];
        ?>
        <dialog class="nbi-dialog" id="nbc-dialog-<?= h($type) ?>" aria-labelledby="nbc-title-<?= h($type) ?>">
            <form class="nbi-dialog-form" data-nbc-form="<?= h($type) ?>">
                <div class="nbi-dialog-head"><h2 id="nbc-title-<?= h($type) ?>" data-nbc-title data-singular="<?= h($spec['singular']) ?>">Adicionar <?= h($spec['singular']) ?></h2></div>
                <div class="nbi-dialog-body">
                    <?php
                    $fields = array_map(
                        static fn (string $name, array $field): array => ['name' => $name] + $field,
                        array_keys($definition['fields']),
                        array_values($definition['fields'])
                    );
                    $values = [];
                    $secretFields = [];
                    $prefix = 'new-' . $type;
                    require __DIR__ . '/_fields.php';
                    ?>
                </div>
                <div class="nbi-dialog-foot">
                    <button class="nb-btn nb-btn-quiet" type="button" data-dialog-close>Cancelar</button>
                    <button class="nb-btn nb-btn-primary" type="submit" data-nbc-submit>Adicionar</button>
                </div>
            </form>
        </dialog>
    <?php endforeach; ?>
<?php endforeach; ?>
</div>