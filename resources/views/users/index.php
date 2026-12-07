<?php /** @var array<int, array<string, mixed>> $users */ ?>
<div class="page">
    <div class="page-header">
        <div>
            <h1>Usuários</h1>
            <p>Gerencie os acessos e perfis do NewDOC.</p>
        </div>
        <a class="button-primary" href="/usuarios/novo">Novo usuário</a>
    </div>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>Nome</th>
                    <th>E-mail</th>
                    <th>Perfil</th>
                    <th>Status</th>
                    <th>Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $user): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) $user['role'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= (int) $user['active'] === 1 ? 'Ativo' : 'Inativo' ?></td>
                        <td>
                            <a class="button-secondary" href="/usuarios/<?= (int) $user['id'] ?>/editar">Editar</a>
                            <a class="button-secondary" href="/usuarios/<?= (int) $user['id'] ?>/senha">Senha</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
