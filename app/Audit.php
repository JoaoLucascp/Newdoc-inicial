<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;

final class Audit
{
    public static function record(
        PDO $pdo,
        string $action,
        string $table,
        ?int $recordId = null,
        ?string $field = null,
        ?int $companyId = null,
        bool $sensitive = false,
        ?string $oldValue = null,
        ?string $newValue = null
    ): void {
        $sensitive = $sensitive || self::isSensitiveField($field);
        if ($sensitive) {
            $oldValue = null;
            $newValue = null;
        }
        $statement = $pdo->prepare(
            'INSERT INTO audit_logs
                (user_id, action, table_name, record_id, field_name, old_value, new_value,
                 sensitive_field, company_id, ip_address, user_agent, created_at)
             VALUES
                (:user_id, :action, :table_name, :record_id, :field_name, :old_value, :new_value,
                 :sensitive_field, :company_id, :ip_address, :user_agent, :created_at)'
        );
        $statement->execute([
            'user_id' => Auth::user()['id'] ?? null,
            'action' => $action,
            'table_name' => $table,
            'record_id' => $recordId,
            'field_name' => $field,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'sensitive_field' => $sensitive ? 1 : 0,
            'company_id' => $companyId,
            'ip_address' => self::clientIp(),
            'user_agent' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function isSensitiveField(?string $field): bool
    {
        return $field !== null
            && preg_match('/(?:password|passwd|token|secret|api[_-]?key|credential|private[_-]?key|access[_-]?key)/i', $field) === 1;
    }

    public static function clientIp(): ?string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }
}
