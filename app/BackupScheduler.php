<?php

declare(strict_types=1);

namespace NewDoc;

use RuntimeException;
use Throwable;

/**
 * Registra e verifica a tarefa do Agendador do Windows.
 * O executor substituível permite testar sem chamar o sistema operacional.
 */
final class BackupScheduler
{
    private static $executor = null;

    public static function setExecutorForTests(?callable $executor): void
    {
        self::$executor = $executor;
    }

    public static function apply(array $schedule): array
    {
        if (PHP_OS_FAMILY !== 'Windows' && self::$executor === null) {
            return ['success' => false, 'message' => 'O Agendador de Tarefas está disponível somente no Windows.'];
        }

        $taskName = 'NewDOC Backup';
        $enabled = (int) ($schedule['enabled'] ?? 0) === 1;

        try {
            if ($enabled) {
                $frequency = ($schedule['frequency'] ?? '') === 'weekly' ? 'WEEKLY' : 'DAILY';
                $time = (string) ($schedule['run_time'] ?? '');
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $time) !== 1) {
                    throw new RuntimeException('Horário inválido para registrar a tarefa.');
                }

                $php = Config::get('PHP_CLI_BINARY', PHP_BINARY) ?? PHP_BINARY;
                if (strtolower(basename($php)) === 'php-cgi.exe') {
                    $php = dirname($php) . DIRECTORY_SEPARATOR . 'php.exe';
                }
                if (!is_file($php)) {
                    throw new RuntimeException('O executável PHP CLI não foi encontrado. Configure PHP_CLI_BINARY com o caminho de php.exe.');
                }
                $script = NEWDOC_ROOT . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'backup.php';
                if (!is_file($script)) {
                    throw new RuntimeException('O script de backup não foi encontrado no servidor.');
                }

                $taskRun = escapeshellarg($php) . ' ' . escapeshellarg($script);
                $args = ['/Create', '/TN', $taskName, '/TR', $taskRun, '/SC', $frequency];
                if ($frequency === 'WEEKLY') {
                    $days = $schedule['days'] ?? [];
                    if (is_string($days)) {
                        $days = array_filter(explode(',', $days));
                    }
                    $allowed = ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'];
                    $days = array_values(array_unique(array_filter($days, static fn ($day): bool => is_string($day) && in_array($day, $allowed, true))));
                    if ($days === []) {
                        throw new RuntimeException('Selecione ao menos um dia para a programação semanal.');
                    }
                    $args[] = '/D';
                    $args[] = implode(',', $days);
                }
                array_push($args, '/ST', $time, '/F');
                // Sem /RU e /RL: a tarefa é registrada no contexto da identidade
                // que executa o PHP/serviço web, sem solicitar SYSTEM ou elevação.
                [$output, $exitCode] = self::execute($args);
                if ($exitCode !== 0) {
                    $detail = implode(' ', $output);
                    if (stripos($detail, 'acesso negado') !== false || stripos($detail, 'access is denied') !== false) {
                        return ['success' => false, 'message' => 'Acesso negado ao registrar a tarefa no contexto do serviço web. Se já existir uma tarefa "NewDOC Backup" criada anteriormente como SYSTEM/HIGHEST, remova-a ou recrie-a uma única vez no Agendador de Tarefas como Administrador. Depois, salve a programação novamente; as novas tarefas serão executadas pela conta do serviço web.'];
                    }
                    return ['success' => false, 'message' => self::friendlyError($output, 'O Windows recusou a criação da tarefa no contexto da conta do serviço web.')];
                }
            } else {
                [$output, $exitCode] = self::execute(['/Change', '/TN', $taskName, '/DISABLE']);
                if ($exitCode !== 0) {
                    $message = implode(' ', $output);
                    if (stripos($message, 'cannot find') !== false || stripos($message, 'não foi possível localizar') !== false || stripos($message, 'não existe') !== false) {
                        return ['success' => true, 'message' => 'Programação desativada. Não havia tarefa registrada no Windows.'];
                    }
                    return ['success' => false, 'message' => self::friendlyError($output, 'O Windows não permitiu desativar a tarefa. Verifique as permissões da conta do serviço.')];
                }
            }

            [$queryOutput, $queryCode] = self::execute(['/Query', '/TN', $taskName, '/XML']);
            if ($queryCode !== 0) {
                return ['success' => false, 'message' => 'O Windows recebeu a solicitação, mas não foi possível confirmar o estado real da tarefa. Verifique o Agendador de Tarefas e as permissões do serviço.'];
            }
            $xml = implode("\n", $queryOutput);
            $isEnabled = preg_match('/<Enabled>\\s*true\\s*<\\/Enabled>/i', $xml) === 1;
            if ($isEnabled !== $enabled) {
                return ['success' => false, 'message' => 'O estado confirmado da tarefa no Windows não corresponde à configuração salva. Verifique o Agendador de Tarefas.'];
            }

            if ($enabled) {
                $frequencyText = $frequency === 'WEEKLY' ? 'semanal' : 'diária';
                return ['success' => true, 'message' => 'Backup automático ativado no servidor: execução ' . $frequencyText . ' às ' . $time . '.'];
            }
            return ['success' => true, 'message' => 'Backup automático desativado no servidor.'];
        } catch (Throwable $exception) {
            return ['success' => false, 'message' => self::friendlyError([$exception->getMessage()], 'Não foi possível configurar a tarefa no servidor.')];
        }
    }

    private static function execute(array $arguments): array
    {
        $command = 'schtasks.exe';
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg((string) $argument);
        }

        if (self::$executor !== null) {
            $result = (self::$executor)($command, $arguments);
            return [is_array($result['output'] ?? null) ? $result['output'] : [], (int) ($result['code'] ?? 1)];
        }

        $output = [];
        $exitCode = 1;
        exec($command . ' 2>&1', $output, $exitCode);
        return [$output, $exitCode];
    }

    private static function friendlyError(array $output, string $fallback): string
    {
        $detail = trim(implode(' ', $output));
        if ($detail === '') {
            return $fallback;
        }
        $detail = preg_replace('/[\r\n\t]+/', ' ', $detail) ?? '';
        $detail = preg_replace('/\s+/', ' ', $detail) ?? '';
        return substr($detail, 0, 240);
    }
}
