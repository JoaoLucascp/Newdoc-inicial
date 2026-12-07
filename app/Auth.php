<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use Throwable;

require_once __DIR__ . '/Permissions.php';

final class Auth
{
    public static function user(): ?array
    {
        $user = $_SESSION['user'] ?? null;

        return is_array($user) ? $user : null;
    }

    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? null) === 'admin';
    }

    public static function can(string $module, string $action): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        $permissions = $user['permissions'] ?? null;
        if (is_array($permissions)) {
            return ($permissions[$module][$action] ?? false) === true;
        }

        return Permissions::legacy((string) ($user['role'] ?? ''))[$module][$action] ?? false;
    }

    public static function canWrite(string $module): bool
    {
        return self::can($module, 'add') || self::can($module, 'edit') || self::can($module, 'delete');
    }

    /** Verificação ampla: o usuário pode gravar em algum módulo. A checagem por módulo/ação fica no RouteGuard. */
    public static function canManage(): bool
    {
        foreach (array_keys(Permissions::MODULES) as $module) {
            if (self::canWrite($module)) {
                return true;
            }
        }

        return false;
    }

    public static function canRevealSecrets(): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        if (array_key_exists('can_reveal_secrets', $user)) {
            return $user['can_reveal_secrets'] === true;
        }

        return in_array($user['role'] ?? null, ['admin', 'technician'], true);
    }

    public static function mustChangePassword(): bool
    {
        return (self::user()['must_change_password'] ?? false) === true;
    }

    /**
     * Recarrega papel, status e permissões do banco. Só atua em sessões criadas pelo login
     * (marcadas com "synced"); retorna false quando o usuário deve ser desconectado.
     */
    public static function refresh(PDO $pdo, bool $initial = false): bool
    {
        $session = $_SESSION['user'] ?? null;
        if (!is_array($session) || !isset($session['id'])) {
            return true;
        }
        if (!$initial && empty($session['synced'])) {
            return true;
        }

        try {
            $statement = $pdo->prepare(
                'SELECT name, email, role, active, can_reveal_secrets, must_change_password FROM users WHERE id = :id'
            );
            $statement->execute(['id' => (int) $session['id']]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return $initial;
            }
            if ((int) $row['active'] !== 1) {
                return false;
            }
            $permissions = Permissions::load($pdo, (int) $session['id']);
        } catch (Throwable) {
            return true;
        }

        $refreshed = [
            'id' => (int) $session['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'can_reveal_secrets' => $permissions === null
                ? in_array($row['role'], ['admin', 'technician'], true)
                : (int) $row['can_reveal_secrets'] === 1,
            'must_change_password' => (int) $row['must_change_password'] === 1,
            'synced' => true,
        ];
        if ($permissions !== null) {
            $refreshed['permissions'] = $permissions;
        }
        $_SESSION['user'] = $refreshed;

        return true;
    }
}
