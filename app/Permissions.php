<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;

final class Permissions
{
    public const MODULES = [
        'companies' => 'Empresas',
        'newsic' => 'Newsic',
        'newbot' => 'Newbot',
        'newvoz' => 'Newvoz',
        'documents' => 'Documentos',
        'audit' => 'Auditoria',
    ];

    public const ACTIONS = [
        'view' => 'Visualizar',
        'add' => 'Adicionar',
        'edit' => 'Editar',
        'delete' => 'Excluir',
    ];

    public static function actionsFor(string $module): array
    {
        return $module === 'audit' ? ['view'] : array_keys(self::ACTIONS);
    }

    public static function emptyMatrix(): array
    {
        $matrix = [];
        foreach (array_keys(self::MODULES) as $module) {
            $matrix[$module] = ['view' => false, 'add' => false, 'edit' => false, 'delete' => false];
        }

        return $matrix;
    }

    /** Predefinição exibida no formulário ao escolher o perfil. */
    public static function preset(string $role): array
    {
        $matrix = self::emptyMatrix();
        foreach (array_keys(self::MODULES) as $module) {
            if ($module === 'audit') {
                $matrix[$module]['view'] = in_array($role, ['admin', 'technician'], true);
                continue;
            }
            $matrix[$module]['view'] = true;
            $matrix[$module]['add'] = in_array($role, ['admin', 'technician'], true);
            $matrix[$module]['edit'] = in_array($role, ['admin', 'technician'], true);
            $matrix[$module]['delete'] = $role === 'admin';
        }

        return $matrix;
    }

    public static function presets(): array
    {
        $presets = [];
        foreach (['admin', 'technician', 'viewer'] as $role) {
            $presets[$role] = [
                'permissions' => self::preset($role),
                'reveal' => in_array($role, ['admin', 'technician'], true),
            ];
        }

        return $presets;
    }

    /** Comportamento anterior à matriz: usado para sessões e usuários sem registros de permissão. */
    public static function legacy(string $role): array
    {
        $matrix = self::emptyMatrix();
        $writer = in_array($role, ['admin', 'technician'], true);
        foreach (array_keys(self::MODULES) as $module) {
            if ($module === 'audit') {
                $matrix[$module]['view'] = $writer;
                continue;
            }
            $matrix[$module] = ['view' => true, 'add' => $writer, 'edit' => $writer, 'delete' => $writer];
        }

        return $matrix;
    }

    public static function fromInput(mixed $input): array
    {
        $matrix = self::emptyMatrix();
        if (!is_array($input)) {
            return $matrix;
        }
        foreach (array_keys(self::MODULES) as $module) {
            $row = $input[$module] ?? null;
            if (!is_array($row)) {
                continue;
            }
            foreach (self::actionsFor($module) as $action) {
                $value = $row[$action] ?? '0';
                $matrix[$module][$action] = is_scalar($value) && (string) $value === '1';
            }
            if ($matrix[$module]['add'] || $matrix[$module]['edit'] || $matrix[$module]['delete']) {
                $matrix[$module]['view'] = true;
            }
        }

        return $matrix;
    }

    public static function load(PDO $pdo, int $userId): ?array
    {
        $statement = $pdo->prepare(
            'SELECT module, can_view, can_add, can_edit, can_delete FROM user_permissions WHERE user_id = :id'
        );
        $statement->execute(['id' => $userId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $matrix = self::emptyMatrix();
        foreach ($rows as $row) {
            $module = (string) $row['module'];
            if (!isset(self::MODULES[$module])) {
                continue;
            }
            $matrix[$module] = [
                'view' => (int) $row['can_view'] === 1,
                'add' => (int) $row['can_add'] === 1,
                'edit' => (int) $row['can_edit'] === 1,
                'delete' => (int) $row['can_delete'] === 1,
            ];
        }

        return $matrix;
    }

    public static function save(PDO $pdo, int $userId, array $matrix): void
    {
        $pdo->prepare('DELETE FROM user_permissions WHERE user_id = :id')->execute(['id' => $userId]);
        $insert = $pdo->prepare(
            'INSERT INTO user_permissions (user_id, module, can_view, can_add, can_edit, can_delete, updated_at)
             VALUES (:user_id, :module, :can_view, :can_add, :can_edit, :can_delete, :updated_at)'
        );
        $now = date('Y-m-d H:i:s');
        foreach (array_keys(self::MODULES) as $module) {
            $row = $matrix[$module] ?? [];
            $insert->execute([
                'user_id' => $userId,
                'module' => $module,
                'can_view' => !empty($row['view']) ? 1 : 0,
                'can_add' => !empty($row['add']) ? 1 : 0,
                'can_edit' => !empty($row['edit']) ? 1 : 0,
                'can_delete' => !empty($row['delete']) ? 1 : 0,
                'updated_at' => $now,
            ]);
        }
    }

    /** @return list<string> módulos cujas permissões diferem */
    public static function changedModules(array $before, array $after): array
    {
        $changed = [];
        foreach (array_keys(self::MODULES) as $module) {
            foreach (array_keys(self::ACTIONS) as $action) {
                if ((bool) ($before[$module][$action] ?? false) !== (bool) ($after[$module][$action] ?? false)) {
                    $changed[] = $module;
                    break;
                }
            }
        }

        return $changed;
    }
}
