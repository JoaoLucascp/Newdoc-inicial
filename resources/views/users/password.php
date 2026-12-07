<?php /** @var array<string, mixed> $user @var array<int, string> $errors */ ?>
<div class="page">
    <div class="page-header">
        <div>
            <h1>Redefinir senha</h1>
            <p>Defina uma nova senha para <?= htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8') ?>.</p>
        </div>
        <a class="button-secondary" href="/usuarios">Voltar</a>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="/usuarios/<?= (int) $user['id'] ?>/senha" class="card">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">

        <label for="password">Nova senha</label>
        <input id="password" name="password" type="password" required>

        <button type="submit" class="button-primary">Redefinir senha</button>
    </form>
</div>
