<?php /** @var array<string, mixed> $user @var array<int, string> $errors */ ?>
<div class="page">
    <div class="page-header">
        <div>
            <h1>Editar usuário</h1>
            <p>Atualize nome, e-mail, perfil e situação de acesso.</p>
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

    <form method="post" action="/usuarios/<?= (int) $user['id'] ?>" class="card">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(NewDoc\Csrf::token(), ENT_QUOTES, 'UTF-8') ?>">

        <label for="name">Nome</label>
        <input id="name" name="name" type="text" value="<?= htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8') ?>" required>

        <label for="email">E-mail</label>
        <input id="email" name="email" type="email" value="<?= htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') ?>" required>

        <label for="role">Perfil</label>
        <select id="role" name="role" required>
            <?php foreach (['admin' => 'Administrador', 'technician' => 'Técnico', 'viewer' => 'Consulta'] as $value => $label): ?>
                <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= (string) $user['role'] === $value ? 'selected' : '' ?>>
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="active">Situação</label>
        <select id="active" name="active" required>
            <option value="1" <?= (int) $user['active'] === 1 ? 'selected' : '' ?>>Ativo</option>
            <option value="0" <?= (int) $user['active'] === 0 ? 'selected' : '' ?>>Inativo</option>
        </select>

        <button type="submit" class="button-primary">Salvar alterações</button>
    </form>

    <a class="button-secondary" href="/usuarios/<?= (int) $user['id'] ?>/senha">Redefinir senha</a>
</div>
