<?php /** @var array<string, string> $old @var array<int, string> $errors */ ?>
<div class="page">
    <div class="page-header">
        <div>
            <h1>Novo usuário</h1>
            <p>Crie um acesso para administrador, técnico ou consulta.</p>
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

    <form method="post" action="/usuarios" class="card">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">

        <label for="name">Nome</label>
        <input id="name" name="name" type="text" value="<?= htmlspecialchars((string) $old['name'], ENT_QUOTES, 'UTF-8') ?>" required>

        <label for="email">E-mail</label>
        <input id="email" name="email" type="email" value="<?= htmlspecialchars((string) $old['email'], ENT_QUOTES, 'UTF-8') ?>" required>

        <label for="role">Perfil</label>
        <select id="role" name="role" required>
            <?php foreach (['admin' => 'Administrador', 'technician' => 'Técnico', 'viewer' => 'Consulta'] as $value => $label): ?>
                <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= (string) $old['role'] === $value ? 'selected' : '' ?>>
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="password">Senha temporária</label>
        <input id="password" name="password" type="password" required>

        <button type="submit" class="button-primary">Criar usuário</button>
    </form>
</div>
