<?php

$title = 'Alterar senha';
$active = '';
$passwordLabel = 'Nova senha';
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">MINHA CONTA</span>
        <h1>Alterar senha</h1>
        <p class="page-subtitle"><?= $forced ? 'Defina uma nova senha para continuar usando o NewDOC.' : 'Informe a senha atual e escolha uma nova senha.' ?></p>
    </div>
</div>
<?php if ($forced): ?>
    <div class="notice notice-warning"><div>Sua senha é temporária. É necessário alterá-la antes de acessar o sistema.</div></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>
<form class="form-layout" method="post" action="/senha" autocomplete="off" data-password-form>
    <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
    <section class="panel form-section">
        <div class="panel-heading"><div><h2>Nova senha</h2><p>A senha atual é exigida para confirmar a sua identidade.</p></div></div>
        <div class="form-grid">
            <div class="form-field field-wide">
                <label for="current_password">Senha atual</label>
                <input class="form-input" id="current_password" name="current_password" type="password" required autocomplete="current-password" maxlength="64">
            </div>
            <?php require dirname(__DIR__) . '/users/_password_fields.php'; ?>
        </div>
    </section>
    <div class="form-actions">
        <?php if (!$forced): ?><a class="button button-quiet" href="/">Cancelar</a><?php endif; ?>
        <button class="button button-primary" type="submit">Alterar senha</button>
    </div>
</form>
<script src="/assets/users.js" defer></script>
