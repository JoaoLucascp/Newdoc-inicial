<?php

declare(strict_types=1);

namespace NewDoc;

use RuntimeException;

final class RestoreLock
{
    /** @return resource */
    public static function acquireShared()
    {
        return self::acquire(LOCK_SH);
    }

    /** @return resource */
    public static function acquireExclusive()
    {
        return self::acquire(LOCK_EX);
    }

    public static function release(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /** @return resource */
    private static function acquire(int $mode)
    {
        $configured = Config::get('RESTORE_LOCK_PATH', 'storage/restore.lock') ?? 'storage/restore.lock';
        $absolute = str_starts_with($configured, DIRECTORY_SEPARATOR)
            || (strlen($configured) >= 3
                && ctype_alpha($configured[0])
                && $configured[1] === ':'
                && in_array($configured[2], ['\\', '/'], true));
        $path = $absolute
            ? $configured
            : NEWDOC_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $configured);
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o controle de acesso à restauração.');
        }
        if (is_link($directory) || is_link($path)) {
            throw new RuntimeException('O arquivo de controle da restauração não passou na validação de segurança.');
        }

        $handle = @fopen($path, 'c');
        if (!is_resource($handle)) {
            throw new RuntimeException('Não foi possível abrir o controle de acesso à restauração.');
        }
        if (!@flock($handle, $mode)) {
            @fclose($handle);
            throw new RuntimeException('Não foi possível obter o bloqueio operacional do banco de dados.');
        }
        @chmod($path, 0600);

        return $handle;
    }
}
