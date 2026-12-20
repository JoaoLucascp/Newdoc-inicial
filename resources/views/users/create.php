<?php

$title = 'Novo usuário';
$active = 'settings';
$roleLabels = \\NewDoc\\Controllers\\UserController::ROLE_LABELS;
$passwordLabel = 'Senha temporária';
$revealChecked = (int) $old['can_reveal_secrets'] === 1;
$mustChangeChecked = (int) $old['must_change_password'] === 1;
$initial = strtoupper(substr(trim((string) ($old['name'] ?? 'N')) ?: 'N', 0, 1));
$roleClass = 'role-' . ($old['role'] ?? 'viewer');
?>
<a class="back-link" href="/usuarios">← Voltar para usuários</a>
<div class="user-editor-banner">
    <span class="user-editor-avatar"><?= h($initial) ?></span>
    <div class="user-editor-heading">
        <span class="eyebrow">CONFIGURAÇÕES · ACESSOS</span>
        <h1>Novo usuário</h1>
        <p>Configure a identidade, o perfil e as permissões de acesso.</p>
    </div>
    <span class="status-badge <?= h($roleClass) ?>"><?= h($roleLabels[$old['role']] ?? 'Consulta') ?></span>
</div>
<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>
<form class="form-layout user-editor-form" method="post" action="/usuarios" autocomplete="off" data-password-form>
    <input type="hidden" name="_csrf" value="<?= h(\\NewDoc\\Csrf::token()) ?>">
    <div class="user-editor-grid">
        <section class="panel form-section user-editor-card">
            <div class="panel-heading"><div><h2>Identificação e perfil</h2><p>Dados básicos e tipo de acesso.</p></div></div>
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
                    <span class="field-help">O perfil aplica uma predefinição de permissões, que pode ser ajustada no próximo cartão.</span>
                </div>
            </div>
        </section>
        <?php require __DIR__ . '/_permissions.php'; ?>
    </div>
    <section class="panel form-section user-password-card">
        <div class="panel-heading"><div><h2>Senha inicial</h2><p>Defina uma senha temporária e confirme antes de criar a conta.</p></div></div>
        <div class="form-grid">
            <?php require __DIR__ . '/_password_fields.php'; ?>
        </div>
    </section>
    <div class="form-actions user-editor-actions">
        <a class="button button-quiet" href="/usuarios">Cancelar</a>
        <button class="button button-primary" type="submit">Criar usuário</button>
    </div>
</form>
<script src="/assets/users.js" defer></script>
