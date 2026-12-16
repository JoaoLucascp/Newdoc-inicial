<?php

declare(strict_types=1);

namespace NewDoc;

use PDO;
use Throwable;

final class BackupRunHistory
{
    public static function record(
        string $status,
        string $source,
        string $startedAt,
        int $durationMs,
        ?string $filename = null,
        ?int $sizeBytes = null,
        ?string $errorMessage = null
    ): void {
        $pdo = Database::connection();
        $statement = $pdo->prepare(
            'INSERT INTO system_backup_runs
                (started_at, completed_at, status, filename, size_bytes, duration_ms, error_message, source_mode)
             VALUES
                (:started_at, :completed_at, :status, :filename, :size_bytes, :duration_ms, :error_message, :source_mode)'
        );
        $statement->execute([
            'started_at' => $startedAt,
            'completed_at' => date('Y-m-d H:i:s'),
            'status' => $status,
            'filename' => $filename,
            'size_bytes' => $sizeBytes,
            'duration_ms' => max(0, $durationMs),
            'error_message' => $errorMessage === null ? null : self::safeError($errorMessage),
            'source_mode' => in_array($source, ['manual', 'scheduled', 'cli', 'restore'], true) ? $source : 'cli',
        ]);
    }

    public static function safeError(string $message): string
    {
        // Não persistir caminhos absolutos, variáveis de ambiente, tokens ou conteúdo de exceções.
        $message = preg_replace('/[A-Za-z]:\\\\[^\s;]+|\/(?:[^\s;]+\/)+[^\s;]*/u', '[caminho]', $message) ?? '';
        $message = preg_replace('/(?i)(password|passwd|token|secret|api[_-]?key|credential|CREDENTIALS_KEY)\s*[=:]\s*[^\s,;]+/', '$1=[redigido]', $message) ?? '';
        $message = preg_replace('/[\r\n\t]+/', ' ', $message) ?? '';
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        return substr($message !== '' ? $message : 'Falha técnica sem detalhe seguro disponível.', 0, 500);
    }
}
