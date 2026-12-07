<?php

$title = 'Redefinir senha';
$active = 'settings';
$passwordLabel = 'Nova senha';
$initialsParts = preg_split('/\s+/u', trim((string) $user['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
$initialsText = '';
foreach (array_slice($initialsParts, 0, 2) as $part) {
    $initialsText .= mb_strtoupper(mb_substr($part, 0, 1));
}
?>
<a class="back-link" href="/usuarios">← Voltar para usuários</a>
<div class="page-heading">
    <div>
        <span class="eyebrow">CONFIGURAÇÕES · ACESSOS</span>
        <h1>Redefinir senha</h1>
        <p class="page-subtitle">Defina manualmente uma nova senha. A anterior deixa de funcionar imediatamente.</p>
    </div>
</div>
<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:16px">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>
<form class="form-layout" method="post" action="/usuarios/<?= h($user['id']) ?>/senha" autocomplete="off" data-password-form>
    <input type="hidden" name="_csrf" value="<?= h(\NewDoc\Csrf::token()) ?>">
    <section class="panel form-section">
        <div class="panel-heading">
            <div class="um-user">
                <span class="um-avatar" aria-hidden="true"><?= h($initialsText !== '' ? $initialsText : '?') ?></span>
                <span>
                    <span class="um-user-name"><?= h($user['name']) ?><?php if ($isSelf): ?><span class="um-you">Você</span><?php endif; ?></span>
                    <span class="um-user-email"><?= h($user['email']) ?></span>
                </span>
            </div>
        </div>
        <div class="form-grid">
            <?php require __DIR__ . '/_password_fields.php'; ?>
            <div class="form-field field-wide">
                <label class="um-option">
                    <input type="checkbox" name="must_change_password" value="1" checked>
                    <span><strong>Exigir alteração de senha no próximo login</strong>
                        <small>Recomendado quando a senha definida aqui é temporária.</small></span>
                </label>
            </div>
        </div>
    </section>
    <div class="form-actions">
        <a class="button button-quiet" href="/usuarios">Cancelar</a>
        <button class="button button-primary" type="submit">Redefinir senha</button>
    </div>
</form>
<script src="/assets/users.js" defer></script>
