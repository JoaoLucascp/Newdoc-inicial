<?php

$title = 'Novo usuário';
$active = 'settings';
$roleLabels = \NewDoc\Controllers\UserController::ROLE_LABELS;
$passwordLabel = 'Senha temporária';
$revealChecked = (int) $old['can_reveal_secrets'] === 1;
$mustChangeChecked = (int) $old['must_change_password'] === 1;
?>
<a class="back-link" href="/usuarios">← Voltar para usuários</a>
<div class="page-heading">
    <div>
        <span class="eyebrow">CONFIGURAÇÕES · ACESSOS</span>
        <h1>Novo usuário</h1>
        <p class="page-subtitle">Defina os dados de acesso, o perfil e as permissões. A senha é guardada somente como hash.</p>
    </div>
</div>
<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>
<form class="form-layout" method="post" action="/usuarios" autocomplete="off" data-password-form>
    <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
    <section class="panel form-section">
        <div class="panel-heading"><div><h2>Identificação e perfil</h2><p>Nome, e-mail de login e perfil base.</p></div></div>
        <div class="form-grid">
            <div class="form-field">
                <label for="name">Nome</label>
                <input class="form-input" id="name" name="name" type="text" required maxlength="160" value="<?= h($old['name']) ?>">
            </div>
            <div class="form-field">
                <label for="email">E-mail</label>
                <input class="form-input" id="email" name="email" type="email" required maxlength="254" value="<?= h($old['email']) ?>">
            </div>
            <div class="form-field field-wide">
                <label for="role">Perfil</label>
                <select class="form-select" id="role" name="role" required>
                    <?php foreach ($roleLabels as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= $old['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-help">O perfil define a predefinição das permissões abaixo e o acesso à gestão de usuários (somente Administrador).</span>
            </div>
        </div>
    </section>
    <?php require __DIR__ . '/_permissions.php'; ?>
    <section class="panel form-section">
        <div class="panel-heading"><div><h2>Senha</h2><p>Informe uma senha temporária e confirme.</p></div></div>
        <div class="form-grid">
            <?php require __DIR__ . '/_password_fields.php'; ?>
        </div>
    </section>
    <div class="form-actions">
        <a class="button button-quiet" href="/usuarios">Cancelar</a>
        <button class="button button-primary" type="submit">Criar usuário</button>
    </div>
</form>
<script src="/assets/users.js" defer></script>
