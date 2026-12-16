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

                $taskRun = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --scheduled';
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
            // Em Task Scheduler 1.2, <Enabled> é opcional e o padrão é true.
            // Só considerar desabilitada quando o XML declarar false explicitamente.
            $isEnabled = preg_match('/<Enabled>\\s*false\\s*<\\/Enabled>/i', $xml) !== 1;
            $taskDetails = self::parseTaskDetails($xml);
            if ($isEnabled !== $enabled) {
                return ['success' => false, 'message' => 'O estado confirmado da tarefa no Windows não corresponde à configuração salva. Verifique o Agendador de Tarefas.'];
            }
            if ($enabled) {
                $expectedTime = self::normalizeTime((string) ($schedule['run_time'] ?? ''));
                $expectedFrequency = strtolower((string) ($schedule['frequency'] ?? 'daily'));
                $expectedDays = self::normalizeDays($schedule['days'] ?? []);
                if ($taskDetails['time'] !== $expectedTime
                    || $taskDetails['frequency'] !== $expectedFrequency
                    || ($expectedFrequency === 'weekly' && $taskDetails['days'] !== $expectedDays)) {
                    // O XML do schtasks é independente do idioma do Windows. A consulta
                    // detalhada textual é usada como fallback para versões/locales que
                    // não retornem os nós esperados no XML.
                    [$listOutput, $listCode] = self::execute(['/Query', '/TN', $taskName, '/V', '/FO', 'LIST']);
                    $localized = $listCode === 0 ? self::parseTaskDetails(implode("\n", $listOutput)) : [];
                    $taskDetails = [
                        'time' => $localized['time'] ?? $taskDetails['time'],
                        'frequency' => $localized['frequency'] ?? $taskDetails['frequency'],
                        'days' => $localized['days'] ?? $taskDetails['days'],
                    ];
                }
                if ($taskDetails['time'] !== $expectedTime
                    || $taskDetails['frequency'] !== $expectedFrequency
                    || ($expectedFrequency === 'weekly' && $taskDetails['days'] !== $expectedDays)) {
                    return ['success' => false, 'message' => 'O estado confirmado da tarefa no Windows não corresponde ao horário ou à frequência salvos. Verifique o Agendador de Tarefas.'];
                }
                $frequencyText = $expectedFrequency === 'weekly' ? 'semanal' : 'diária';
                return ['success' => true, 'message' => 'Backup automático ativado no servidor: execução ' . $frequencyText . ' às ' . $expectedTime . '.'];
            }
            return ['success' => true, 'message' => 'Backup automático desativado no servidor.'];
        } catch (Throwable $exception) {
            return ['success' => false, 'message' => self::friendlyError([$exception->getMessage()], 'Não foi possível configurar a tarefa no servidor.')];
        }
    }

    /**
     * Interpreta os detalhes do schtasks em XML ou no formato LIST localizado.
     * Aceita rótulos pt-BR/en-US e converte dias/horários para formato canônico.
     */
    public static function parseTaskDetails(string $raw): array
    {
        $details = ['time' => null, 'frequency' => null, 'days' => [], 'enabled' => null, 'status' => null];
        if (preg_match('/<StartBoundary>[^T]*T([0-2]?[0-9]:[0-5][0-9])(?::[0-5][0-9])?/i', $raw, $match)) {
            $details['time'] = self::normalizeTime($match[1]);
        }
        if (preg_match('/<ScheduleByWeek\\b/i', $raw)) $details['frequency'] = 'weekly';
        elseif (preg_match('/<ScheduleByDay\\b/i', $raw)) $details['frequency'] = 'daily';
        $xmlDays = [];
        foreach (['Monday'=>'MON','Tuesday'=>'TUE','Wednesday'=>'WED','Thursday'=>'THU','Friday'=>'FRI','Saturday'=>'SAT','Sunday'=>'SUN'] as $node=>$day) {
            if (preg_match('/<' . $node . '\\s*\\/>/i', $raw)) $xmlDays[] = $day;
        }
        if ($xmlDays) $details['days'] = $xmlDays;

        // Normalização explícita: iconv/TRANSLIT pode falhar ou variar entre builds
        // do PHP no Windows, deixando rótulos com acentos fora do regex ASCII.
        $normalized = strtr($raw, [
            'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','Á'=>'A','À'=>'A','Ã'=>'A','Â'=>'A',
            'é'=>'e','ê'=>'e','É'=>'E','Ê'=>'E','í'=>'i','Í'=>'I',
            'ó'=>'o','ô'=>'o','õ'=>'o','Ó'=>'O','Ô'=>'O','Õ'=>'O',
            'ú'=>'u','ü'=>'u','Ú'=>'U','Ü'=>'U','ç'=>'c','Ç'=>'C',
        ]);
        $normalized = strtolower($normalized);
        $lines = preg_split('/\\r?\\n/', $normalized) ?: [];
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) continue;
            [$label, $value] = array_map('trim', explode(':', $line, 2));
            $label = preg_replace('/[^a-z0-9 ]/', '', $label) ?? $label;
            if (in_array($label, ['start time', 'hora de inicio', 'hora inicio'], true)) {
                if (preg_match('/([0-2]?[0-9]:[0-5][0-9](?::[0-5][0-9])?\\s*(?:am|pm)?)/i', $value, $m)) $details['time'] = self::normalizeTime($m[1]);
            } elseif (in_array($label, ['schedule type', 'schedule type details', 'agendar tipo', 'agendar tipo', 'tipo de agendamento', 'tipo de agenda'], true)) {
                $details['frequency'] = self::normalizeFrequency($value);
            } elseif (str_contains($label, 'agendar') || str_contains($label, 'schedule type')) {
                $details['frequency'] = self::normalizeFrequency($value);
            } elseif (in_array($label, ['days', 'dias', 'dias da semana'], true)) {
                $details['days'] = self::normalizeDays($value);
            } elseif (in_array($label, ['status', 'task status', 'estado', 'estado da tarefa'], true)) {
                $details['status'] = trim($value);
                $details['enabled'] = (bool) preg_match('/\\b(ready|running|pronto|em execucao|habilitado|ativado|enabled)\\b/i', $value);
            }
        }
        return $details;
    }

    private static function normalizeTime(string $time): ?string
    {
        if (!preg_match('/^([0-2]?[0-9]):([0-5][0-9])(?::[0-5][0-9])?\\s*(AM|PM)?$/i', trim($time), $m)) return null;
        $hour = (int) $m[1];
        $meridiem = strtoupper($m[3] ?? '');
        if ($meridiem === 'PM' && $hour < 12) $hour += 12;
        if ($meridiem === 'AM' && $hour === 12) $hour = 0;
        if ($hour > 23) return null;
        return sprintf('%02d:%02d', $hour, (int) $m[2]);
    }

    private static function normalizeFrequency(string $frequency): ?string
    {
        // Não depender da configuração regional/locale do PHP no Windows.
        $value = strtolower(trim($frequency));
        $value = strtr($value, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a',
            'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
        if (str_contains($value, 'week') || str_contains($value, 'seman')) return 'weekly';
        if (str_contains($value, 'day') || str_contains($value, 'diar') || str_contains($value, 'diario')) return 'daily';
        return null;
    }

    private static function normalizeDays(array|string $days): array
    {
        $map = ['MON'=>'MON','SEG'=>'MON','MONDAY'=>'MON','TUE'=>'TUE','TER'=>'TUE','TUESDAY'=>'TUE',
            'WED'=>'WED','QUA'=>'WED','WEDNESDAY'=>'WED','THU'=>'THU','QUI'=>'THU','THURSDAY'=>'THU',
            'FRI'=>'FRI','SEX'=>'FRI','FRIDAY'=>'FRI','SAT'=>'SAT','SAB'=>'SAT','SATURDAY'=>'SAT',
            'SUN'=>'SUN','DOM'=>'SUN','SUNDAY'=>'SUN'];
        if (is_string($days)) $days = preg_split('/[,;\\s]+/', strtoupper($days), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $result = [];
        foreach ($days as $day) {
            $key = strtoupper(trim((string) $day));
            if (isset($map[$key])) $result[] = $map[$key];
        }
        $order = ['MON','TUE','WED','THU','FRI','SAT','SUN'];
        $result = array_values(array_unique($result));
        usort($result, static fn ($a,$b) => array_search($a,$order,true) <=> array_search($b,$order,true));
        return $result;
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
