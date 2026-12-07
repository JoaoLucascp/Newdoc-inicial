<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\PasswordPolicy;
use NewDoc\Response;
use NewDoc\View;
use PDO;

final class UserController
{
    private const ROLES = ['admin', 'technician', 'viewer'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        $users = $this->pdo
            ->query(
                'SELECT id, name, email, role, active, created_at, updated_at
                 FROM users
                 ORDER BY name COLLATE NOCASE, id'
            )
            ->fetchAll();

        return View::render('users/index', ['users' => $users]);
    }

    public function create(): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        return View::render('users/create', [
            'errors' => [],
            'old' => $this->emptyUser(),
        ]);
    }

    public function store(): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        $data = $this->input();
        $errors = $this->validate($data, null);

        if ($errors !== []) {
            return View::render('users/create', [
                'errors' => $errors,
                'old' => $data,
            ]);
        }

        $now = date('Y-m-d H:i:s');
        $statement = $this->pdo->prepare(
            'INSERT INTO users
                (name, email, password_hash, role, active, created_at, updated_at)
             VALUES
                (:name, :email, :password_hash, :role, 1, :created_at, :updated_at)'
        );
        $statement->execute([
            'name' => $data['name'],
            'email' => $data['email'],
            'password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
            'role' => $data['role'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $userId = (int) $this->pdo->lastInsertId();
        Audit::record($this->pdo, 'criacao', 'users', $userId, 'user');

        return Response::redirect('/usuarios');
    }

    public function edit(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        $user = $this->findUser($id);

        if ($user === null) {
            return View::render('errors/404', [], 404);
        }

        return View::render('users/edit', [
            'errors' => [],
            'user' => $user,
        ]);
    }

    public function update(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        $user = $this->findUser($id);

        if ($user === null) {
            return View::render('errors/404', [], 404);
        }

        $data = $this->profileInput();
        $errors = $this->validateProfile($data, $user);

        if ($errors !== []) {
            return View::render('users/edit', [
                'errors' => $errors,
                'user' => array_merge($user, $data),
            ]);
        }

        $statement = $this->pdo->prepare(
            'UPDATE users
             SET name = :name, email = :email, role = :role, active = :active, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'active' => $data['active'],
            'updated_at' => date('Y-m-d H:i:s'),
            'id' => $id,
        ]);

        Audit::record($this->pdo, 'alteracao', 'users', $id, 'profile');

        return Response::redirect('/usuarios');
    }

    public function resetPassword(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return View::render('errors/403', [], 403);
        }

        $user = $this->findUser($id);

        if ($user === null) {
            return View::render('errors/404', [], 404);
        }

        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        if (!PasswordPolicy::isValid($password)) {
            return View::render('users/password', [
                'errors' => ['A senha deve ter entre 6 e 12 caracteres. Não use espaços no início ou no fim.'],
                'user' => $user,
            ]);
        }

        $statement = $this->pdo->prepare(
            'UPDATE users
             SET password_hash = :password_hash, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
            'id' => $id,
        ]);

        Audit::record($this->pdo, 'alteracao', 'users', $id, 'password', null, true);

        return Response::redirect('/usuarios');
    }

    private function findUser(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, email, role, active, created_at, updated_at
             FROM users
             WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $user = $statement->fetch();

        return is_array($user) ? $user : null;
    }

    private function input(): array
    {
        return [
            'name' => trim((string) ($_POST['name'] ?? '')),
            'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
            'role' => (string) ($_POST['role'] ?? ''),
            'password' => is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
        ];
    }

    private function profileInput(): array
    {
        return [
            'name' => trim((string) ($_POST['name'] ?? '')),
            'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
            'role' => (string) ($_POST['role'] ?? ''),
            'active' => (int) ($_POST['active'] ?? 0) === 1 ? 1 : 0,
        ];
    }

    private function emptyUser(): array
    {
        return [
            'name' => '',
            'email' => '',
            'role' => 'viewer',
        ];
    }

    private function validate(array $data, ?array $currentUser): array
    {
        $errors = $this->validateProfile($data, $currentUser);

        if (!PasswordPolicy::isValid($data['password'])) {
            $errors[] = 'A senha deve ter entre 6 e 12 caracteres. Não use espaços no início ou no fim.';
        }

        return $errors;
    }

    private function validateProfile(array $data, ?array $currentUser): array
    {
        $errors = [];

        if (mb_strlen($data['name']) < 2 || mb_strlen($data['name']) > 160) {
            $errors[] = 'O nome deve ter entre 2 e 160 caracteres.';
        }

        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['email']) > 254) {
            $errors[] = 'Informe um e-mail válido com até 254 caracteres.';
        }

        if (!in_array($data['role'], self::ROLES, true)) {
            $errors[] = 'Selecione um perfil válido.';
        }

        $exceptUserId = $currentUser === null ? null : (int) $currentUser['id'];

        if ($this->emailExists($data['email'], $exceptUserId)) {
            $errors[] = 'Este e-mail já está cadastrado.';
        }

        if ($currentUser !== null && !$this->canChangeProfile($currentUser, $data)) {
            $errors[] = 'Não é possível remover ou desativar o último administrador ativo.';
        }

        return $errors;
    }

    private function emailExists(string $email, ?int $exceptUserId): bool
    {
        $sql = 'SELECT COUNT(*) FROM users WHERE email = :email';
        $parameters = ['email' => $email];

        if ($exceptUserId !== null) {
            $sql .= ' AND id <> :id';
            $parameters['id'] = $exceptUserId;
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn() > 0;
    }

    private function canChangeProfile(array $currentUser, array $data): bool
    {
        if ((string) $currentUser['role'] !== 'admin' || (int) $currentUser['active'] !== 1) {
            return true;
        }

        if ($data['role'] === 'admin' && $data['active'] === 1) {
            return true;
        }

        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM users
             WHERE role = :role AND active = 1 AND id <> :id'
        );
        $statement->execute([
            'role' => 'admin',
            'id' => (int) $currentUser['id'],
        ]);

        return (int) $statement->fetchColumn() > 0;
    }
}
