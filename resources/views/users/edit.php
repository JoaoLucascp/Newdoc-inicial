<?php

$title = 'Editar usuário';
$active = 'settings';
$roleLabels = \\NewDoc\\Controllers\\UserController::ROLE_LABELS;
$revealChecked = (int) $user['can_reveal_secrets'] === 1;
$mustChangeChecked = (int) $user['must_change_password'] === 1;
$initial = strtoupper(substr(trim((string) ($user['name'] ?? 'U')) ?: 'U', 0, 1));
$roleClass = 'role-' . ($user['role'] ?? 'viewer');
?>
<a class="back-link" href="/usuarios">← Voltar para usuários</a>
<div class="user-editor-banner">
    <span class="user-editor-avatar"><?= h($initial) ?></span>
    <div class="user-editor-heading">
        <span class="eyebrow">CONFIGURAÇÕES · ACESSOS</span>
        <h1><?= h($user['name']) ?></h1>
        <p>Edite os dados, o perfil e as permissões desta conta.</p>
    </div>
    <div class="user-editor-banner-actions">
        <span class="status-badge <?= h($roleClass) ?>"><?= h($roleLabels[$user['role']] ?? 'Consulta') ?></span>
        <a class="button button-secondary" href="/usuarios/<?= h($user['id']) ?>/senha">Redefinir senha</a>
    </div>
</div>
<?php if ($isSelf): ?>
    <div class="notice notice-info">
        <div>Você está editando o seu próprio usuário. Não é possível desativá-lo, e o perfil de administrador só pode ser removido se existir outro administrador ativo.</div>
    </div>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>
<form class="form-layout user-editor-form" method="post" action="/usuarios/<?= h($user['id']) ?>" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= h(\\NewDoc\\Csrf::token()) ?>">
    <div class="user-editor-grid">
        <section class="panel form-section user-editor-card">
            <div class="panel-heading"><div><h2>Dados e perfil</h2><p>Identificação, tipo de acesso e situação.</p></div></div>
            <div class="form-grid">
                <div class="form-field">
                    <label for="name">Nome</label>
                    <input class="form-input" id="name" name="name" type="text" required maxlength="160" value="<?= h($user['name']) ?>">
                </div>
                <div class="form-field">
                    <label for="email">E-mail</label>
                    <input class="form-input" id="email" name="email" type="email" required maxlength="254" value="<?= h($user['email']) ?>">
                </div>
                <div class="form-field">
                    <label for="role">Perfil</label>
                    <select class="form-select" id="role" name="role" required>
                        <?php foreach ($roleLabels as $key => $label): ?>
                            <option value="<?= h($key) ?>" <?= (string) $user['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field-help">Alterar o perfil reaplica a predefinição das permissões abaixo.</span>
                </div>
                <div class="form-field">
                    <label for="active">Situação</label>
                    <?php if ($isSelf): ?><input type="hidden" name="active" value="1"><?php endif; ?>
                    <select class="form-select" id="active" name="active" <?= $isSelf ? 'disabled' : '' ?>>
                        <option value="1" <?= (int) $user['active'] === 1 ? 'selected' : '' ?>>Ativo</option>
                        <option value="0" <?= (int) $user['active'] === 0 ? 'selected' : '' ?>>Inativo</option>
                    </select>
                </div>
            </div>
        </section>
        <?php require __DIR__ . '/_permissions.php'; ?>
    </div>
    <div class="form-actions user-editor-actions">
        <a class="button button-quiet" href="/usuarios">Cancelar</a>
        <button class="button button-primary" type="submit">Salvar alterações</button>
    </div>
</form>
<script src="/assets/users.js" defer></script>
