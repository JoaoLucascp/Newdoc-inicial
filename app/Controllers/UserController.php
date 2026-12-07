<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\Flash;
use NewDoc\PasswordPolicy;
use NewDoc\Permissions;
use NewDoc\Response;
use NewDoc\View;
use PDO;
use Throwable;

final class UserController
{
    public const ROLE_LABELS = [
        'admin' => 'Administrador',
        'technician' => 'Técnico',
        'viewer' => 'Consulta',
    ];

    private const PER_PAGE = 15;
    private const PASSWORD_MESSAGE = 'A senha deve ter entre 6 e 12 caracteres, sem espaços no início ou no fim.';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }

        return $this->renderIndex();
    }

    public function create(): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }

        return View::render('users/create', [
            'errors' => [],
            'old' => [
                'name' => '', 'email' => '', 'role' => 'viewer',
                'can_reveal_secrets' => 0, 'must_change_password' => 1,
            ],
            'matrix' => Permissions::preset('viewer'),
            'presets' => Permissions::presets(),
        ]);
    }

    public function store(): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }

        $data = [
            'name' => $this->text('name'),
            'email' => strtolower($this->text('email')),
            'role' => $this->text('role'),
            'can_reveal_secrets' => $this->flag('can_reveal_secrets'),
            'must_change_password' => $this->flag('must_change_password'),
        ];
        $matrix = Permissions::fromInput($_POST['perm'] ?? null);
        $errors = array_merge(
            $this->validateProfile($data, null),
            $this->validatePassword($this->rawPassword('password'), $this->rawPassword('password_confirmation'))
        );

        if ($errors !== []) {
            return View::render('users/create', [
                'errors' => $errors,
                'old' => $data,
                'matrix' => $matrix,
                'presets' => Permissions::presets(),
            ], 422);
        }

        $now = date('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash, role, active, can_reveal_secrets, must_change_password, created_at, updated_at)
                 VALUES (:name, :email, :password_hash, :role, 1, :reveal, :must_change, :created_at, :updated_at)'
            );
            $statement->execute([
                'name' => $data['name'],
                'email' => $data['email'],
                'password_hash' => password_hash($this->rawPassword('password'), PASSWORD_DEFAULT),
                'role' => $data['role'],
                'reveal' => $data['can_reveal_secrets'],
                'must_change' => $data['must_change_password'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userId = (int) $this->pdo->lastInsertId();
            Permissions::save($this->pdo, $userId, $matrix);
            Audit::record($this->pdo, 'criacao', 'users', $userId, 'user');
            Audit::record($this->pdo, 'criacao', 'users', $userId, 'permissions');
            foreach (['can_reveal_secrets', 'must_change_password'] as $flagField) {
                if ($data[$flagField] === 1) {
                    Audit::record($this->pdo, 'criacao', 'users', $userId, $flagField);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        Flash::success('Usuário criado com sucesso.');

        return Response::redirect('/usuarios');
    }

    public function edit(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $user = $this->findUser($id);
        if ($user === null) {
            return $this->notFound();
        }

        return View::render('users/edit', [
            'errors' => [],
            'user' => $user,
            'isSelf' => $this->isSelf($id),
            'matrix' => $this->currentMatrix($user),
            'presets' => Permissions::presets(),
        ]);
    }

    public function update(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $user = $this->findUser($id);
        if ($user === null) {
            return $this->notFound();
        }

        $data = [
            'name' => $this->text('name'),
            'email' => strtolower($this->text('email')),
            'role' => $this->text('role'),
            'active' => $this->flag('active'),
            'can_reveal_secrets' => $this->flag('can_reveal_secrets'),
            'must_change_password' => $this->flag('must_change_password'),
        ];
        $matrix = Permissions::fromInput($_POST['perm'] ?? null);
        $errors = $this->validateProfile($data, $user);
        if ($errors !== []) {
            return View::render('users/edit', [
                'errors' => $errors,
                'user' => array_merge($user, $data),
                'isSelf' => $this->isSelf($id),
                'matrix' => $matrix,
                'presets' => Permissions::presets(),
            ], 422);
        }

        $before = [
            'name' => (string) $user['name'],
            'email' => strtolower((string) $user['email']),
            'role' => (string) $user['role'],
            'active' => (int) $user['active'],
            'can_reveal_secrets' => (int) $user['can_reveal_secrets'],
            'must_change_password' => (int) $user['must_change_password'],
        ];
        $changed = [];
        foreach ($before as $field => $value) {
            if ($value !== $data[$field]) {
                $changed[] = $field;
            }
        }
        $changedModules = Permissions::changedModules($this->currentMatrix($user), $matrix);
        $hasPermissionRows = Permissions::load($this->pdo, $id) !== null;

        if ($changed !== [] || $changedModules !== [] || !$hasPermissionRows) {
            $this->pdo->beginTransaction();
            try {
                $statement = $this->pdo->prepare(
                    'UPDATE users
                     SET name = :name, email = :email, role = :role, active = :active,
                         can_reveal_secrets = :reveal, must_change_password = :must_change, updated_at = :updated_at
                     WHERE id = :id'
                );
                $statement->execute([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'role' => $data['role'],
                    'active' => $data['active'],
                    'reveal' => $data['can_reveal_secrets'],
                    'must_change' => $data['must_change_password'],
                    'updated_at' => date('Y-m-d H:i:s'),
                    'id' => $id,
                ]);
                Permissions::save($this->pdo, $id, $matrix);
                foreach ($changed as $field) {
                    Audit::record($this->pdo, 'alteracao', 'users', $id, $field);
                }
                foreach ($changedModules as $module) {
                    Audit::record($this->pdo, 'alteracao', 'users', $id, 'permissions:' . $module);
                }
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }

            if ($this->isSelf($id) && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
                $_SESSION['user']['name'] = $data['name'];
                $_SESSION['user']['email'] = $data['email'];
                $_SESSION['user']['role'] = $data['role'];
            }
        }

        Flash::success($changed === [] && $changedModules === [] ? 'Nenhuma alteração para salvar.' : 'Usuário atualizado com sucesso.');

        return Response::redirect(Auth::isAdmin() ? '/usuarios' : '/configuracoes');
    }

    public function toggleStatus(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $user = $this->findUser($id);
        if ($user === null) {
            return $this->notFound();
        }

        $target = (int) $user['active'] === 1 ? 0 : 1;
        if ($target === 0 && $this->isSelf($id)) {
            return $this->renderIndex(['Você não pode desativar o próprio usuário.'], 422);
        }
        if ($target === 0 && $this->isLastActiveAdmin($user)) {
            return $this->renderIndex(['Não é possível desativar o último administrador ativo.'], 422);
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('UPDATE users SET active = :active, updated_at = :updated_at WHERE id = :id');
            $statement->execute(['active' => $target, 'updated_at' => date('Y-m-d H:i:s'), 'id' => $id]);
            Audit::record($this->pdo, 'alteracao', 'users', $id, 'active');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        Flash::success($target === 1 ? 'Usuário ativado.' : 'Usuário desativado.');

        return Response::redirect('/usuarios');
    }

    public function passwordForm(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $user = $this->findUser($id);
        if ($user === null) {
            return $this->notFound();
        }

        return View::render('users/password', ['errors' => [], 'user' => $user, 'isSelf' => $this->isSelf($id)]);
    }

    public function resetPassword(int $id): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $user = $this->findUser($id);
        if ($user === null) {
            return $this->notFound();
        }

        $password = $this->rawPassword('password');
        $errors = $this->validatePassword($password, $this->rawPassword('password_confirmation'));
        if ($errors !== []) {
            return View::render('users/password', [
                'errors' => $errors,
                'user' => $user,
                'isSelf' => $this->isSelf($id),
            ], 422);
        }

        $this->pdo->beginTransaction();
        try {
            $mustChange = $this->flag('must_change_password');
            $statement = $this->pdo->prepare(
                'UPDATE users SET password_hash = :password_hash, must_change_password = :must_change, updated_at = :updated_at WHERE id = :id'
            );
            $statement->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'must_change' => $mustChange,
                'updated_at' => date('Y-m-d H:i:s'),
                'id' => $id,
            ]);
            Audit::record($this->pdo, 'alteracao', 'users', $id, 'password', null, true);
            if ($mustChange !== (int) $user['must_change_password']) {
                Audit::record($this->pdo, 'alteracao', 'users', $id, 'must_change_password');
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        Flash::success('Senha redefinida com sucesso.');

        return Response::redirect('/usuarios');
    }

    private function renderIndex(array $errors = [], int $status = 200): Response
    {
        $search = $this->query('q', 100);
        $role = $this->query('role', 20);
        if (!isset(self::ROLE_LABELS[$role])) {
            $role = '';
        }
        $state = $this->query('status', 10);
        if (!in_array($state, ['ativo', 'inativo'], true)) {
            $state = '';
        }
        $page = max(1, (int) $this->query('page', 6));

        $conditions = [];
        $params = [];
        if ($search !== '') {
            $conditions[] = "(u.name LIKE :search_name ESCAPE '\\' OR u.email LIKE :search_email ESCAPE '\\')";
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search) . '%';
            $params['search_name'] = $like;
            $params['search_email'] = $like;
        }
        if ($role !== '') {
            $conditions[] = 'u.role = :role';
            $params['role'] = $role;
        }
        if ($state !== '') {
            $conditions[] = 'u.active = :active';
            $params['active'] = $state === 'ativo' ? 1 : 0;
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM users u' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);

        $statement = $this->pdo->prepare(
            "SELECT u.id, u.name, u.email, u.role, u.active, u.must_change_password, u.created_at, u.updated_at,
                    (SELECT MAX(a.created_at) FROM audit_logs a
                      WHERE a.user_id = u.id AND a.action = 'login'
                        AND a.field_name = 'authentication_succeeded') AS last_login
             FROM users u" . $where . '
             ORDER BY u.active DESC, u.name COLLATE NOCASE, u.id
             LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', self::PER_PAGE, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * self::PER_PAGE, PDO::PARAM_INT);
        $statement->execute();

        $summary = $this->pdo->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(active = 1), 0) AS active_count,
                    COALESCE(SUM(active = 0), 0) AS inactive_count,
                    COALESCE(SUM(role = 'admin' AND active = 1), 0) AS admin_count
             FROM users"
        )->fetch();

        return View::render('users/index', [
            'users' => $statement->fetchAll(),
            'summary' => $summary,
            'filters' => ['q' => $search, 'role' => $role, 'status' => $state],
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'errors' => $errors,
            'currentUserId' => $this->currentUserId(),
        ], $status);
    }

    private function validateProfile(array $data, ?array $current): array
    {
        $errors = [];
        $nameLength = mb_strlen($data['name']);
        if ($nameLength < 2 || $nameLength > 160) {
            $errors[] = 'O nome deve ter entre 2 e 160 caracteres.';
        }
        if (mb_strlen($data['email']) > 254 || filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Informe um e-mail válido com até 254 caracteres.';
        }
        if (!isset(self::ROLE_LABELS[$data['role']])) {
            $errors[] = 'Selecione um perfil válido.';
        }
        if ($this->emailExists($data['email'], $current === null ? null : (int) $current['id'])) {
            $errors[] = 'Este e-mail já está cadastrado.';
        }
        if ($current !== null) {
            $active = $data['active'] ?? 1;
            if ($this->isSelf((int) $current['id']) && $active === 0) {
                $errors[] = 'Você não pode desativar o próprio usuário.';
            } elseif ($this->isLastActiveAdmin($current) && ($data['role'] !== 'admin' || $active !== 1)) {
                $errors[] = 'Não é possível remover o perfil de administrador ou desativar o último administrador ativo.';
            }
        }

        return $errors;
    }

    private function validatePassword(string $password, string $confirmation): array
    {
        if (!PasswordPolicy::isValid($password)) {
            return [self::PASSWORD_MESSAGE];
        }
        if (!hash_equals($password, $confirmation)) {
            return ['A confirmação da senha não confere.'];
        }

        return [];
    }

    private function emailExists(string $email, ?int $exceptUserId): bool
    {
        $sql = 'SELECT COUNT(*) FROM users WHERE email = :email';
        $params = ['email' => $email];
        if ($exceptUserId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $exceptUserId;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn() > 0;
    }

    private function isLastActiveAdmin(array $user): bool
    {
        if ((string) $user['role'] !== 'admin' || (int) $user['active'] !== 1) {
            return false;
        }
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> :id"
        );
        $statement->execute(['id' => (int) $user['id']]);

        return (int) $statement->fetchColumn() === 0;
    }

    private function findUser(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, email, role, active, can_reveal_secrets, must_change_password, created_at, updated_at
             FROM users WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $user = $statement->fetch();

        return is_array($user) ? $user : null;
    }

    private function currentMatrix(array $user): array
    {
        return Permissions::load($this->pdo, (int) $user['id']) ?? Permissions::legacy((string) $user['role']);
    }

    private function currentUserId(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    private function isSelf(int $id): bool
    {
        return $id === $this->currentUserId();
    }

    private function text(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim(mb_substr($value, 0, 500)) : '';
    }

    private function rawPassword(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    private function flag(string $key): int
    {
        $value = $_POST[$key] ?? '0';

        return is_scalar($value) && (string) $value === '1' ? 1 : 0;
    }

    private function query(string $key, int $max): string
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) ? trim(mb_substr($value, 0, $max)) : '';
    }

    private function forbidden(): Response
    {
        return View::render('errors/403', [], 403);
    }

    private function notFound(): Response
    {
        return View::render('errors/404', [], 404);
    }
}
