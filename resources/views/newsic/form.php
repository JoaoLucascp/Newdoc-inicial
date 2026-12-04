<?php

use NewDoc\Csrf;

$title = 'Nova instância Newsic';
$active = 'newsic';
$action = '/empresas/' . (int) $company['id'] . '/newsic';
$instanceFieldsLayout = 'page';
$instanceFormEditable = false;
$instanceFieldsValues = $instance;
$instanceFieldErrors = $errors;
?>
<div class="page-heading">
    <div><a class="back-link" href="/empresas/<?= h($company['id']) ?>/newsic">← Voltar</a>
        <span class="eyebrow">NEWSIC / IPBX · NOVO CADASTRO</span>
        <h1><?= h($title) ?></h1><p class="page-subtitle"><?= h($company['name']) ?> · empresa #<?= h($company['id']) ?></p></div>
</div>
<?php if (isset($errors['status'])): ?><div class="alert alert-error" role="alert"><?= h($errors['status']) ?></div><?php endif; ?>
<form action="<?= h($action) ?>" method="post" class="form-layout">
    <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
    <?php require __DIR__ . '/_instance_fields.php'; ?>
    <div class="form-actions form-wide">
        <a class="button button-quiet" href="/empresas/<?= h($company['id']) ?>/newsic">Cancelar</a>
        <button class="button button-primary" type="submit">Cadastrar instância</button>
    </div>
</form>
