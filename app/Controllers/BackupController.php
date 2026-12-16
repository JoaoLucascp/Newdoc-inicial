<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use DateTimeImmutable;
use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\BackupService;
use NewDoc\BackupRetention;
use NewDoc\BackupScheduler;
use NewDoc\Csrf;
use NewDoc\Config;
use NewDoc\Database;
use NewDoc\RestoreService;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use PDO;
use Throwable;

final class BackupController
{
    public function __construct(private ?PDO $pdo)
    {
    }

    public function settings(): Response
    {
        return View::render('settings');
    }

    public function index(): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }

        $schedule = $this->schedule();
        try {
            $backupDirectory = BackupService::directory();
        } catch (Throwable) {
            $backupDirectory = '';
        }

        return View::render('backup/index', [
            'backupSchedule' => $schedule,
            'backupDays' => $schedule['days'] ? explode(',', (string) $schedule['days']) : [],
            'backups' => $this->recentBackups(),
            'backupDirectory' => $backupDirectory,
            'backupDirectoryDefault' => Config::get('BACKUP_PATH', 'storage/backups') ?? 'storage/backups',
            'restoreDirectory' => $backupDirectory,
            'restoreBackups' => [],
            'restoreError' => null,
        ]);
    }

    public function create(): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }

        try {
            $backup = BackupService::create(true, 'manual');
            Audit::record($this->pdo, 'criacao', 'system_backups', null, 'manual_backup', null, false, null, $backup['filename']);
            Flash::success('Backup criado e verificado: ' . $backup['filename']);
        } catch (Throwable $exception) {
            error_log('[NewDOC][backup] ' . get_class($exception));
            Flash::error('Não foi possível concluir o backup. Verifique os logs do servidor.');
        }

        return Response::redirect('/configuracoes/backup');
    }

    public function listRestores(): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }

        $candidate = is_string($_POST['restore_path'] ?? null) ? $_POST['restore_path'] : '';
        $backups = [];
        $error = null;
        try {
            $candidate = RestoreService::validateSourceDirectory($candidate);
            $backups = RestoreService::listValidBackups($candidate);
            if ($backups === []) {
                $error = 'Nenhum backup íntegro e compatível foi encontrado nessa pasta.';
            }
        } catch (Throwable $exception) {
            $error = $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Não foi possível listar os backups dessa pasta.';
        }

        $schedule = $this->schedule();
        try {
            $backupDirectory = BackupService::directory();
        } catch (Throwable) {
            $backupDirectory = '';
        }

        return View::render('backup/index', [
            'backupSchedule' => $schedule,
            'backupDays' => $schedule['days'] ? explode(',', (string) $schedule['days']) : [],
            'backups' => $this->recentBackups(),
            'backupDirectory' => $backupDirectory,
            'backupDirectoryDefault' => Config::get('BACKUP_PATH', 'storage/backups') ?? 'storage/backups',
            'restoreDirectory' => $candidate,
            'restoreBackups' => $backups,
            'restoreError' => $error,
        ]);
    }

    public function restore(): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }
        if (($_POST['restore_confirmation'] ?? '') !== 'RESTAURAR') {
            Flash::error('Digite RESTAURAR para confirmar a operação.');
            return Response::redirect('/configuracoes/backup');
        }

        $directory = is_string($_POST['restore_path'] ?? null) ? $_POST['restore_path'] : '';
        $filename = is_string($_POST['restore_filename'] ?? null) ? $_POST['restore_filename'] : '';
        $activePdo = $this->pdo;
        try {
            $this->pdo = null;
            $result = RestoreService::restore(
                $directory,
                $filename,
                $activePdo,
                function () use (&$activePdo): void {
                    $activePdo = null;
                    Database::resetConnection();
                }
            );
            Flash::success(
                'Restauração concluída. Backup de segurança criado: ' . $result['pre_restore_backup']
            );
        } catch (Throwable $exception) {
            error_log('[NewDOC][restore] ' . get_class($exception));
            Flash::error($exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Não foi possível concluir a restauração. Verifique os logs do servidor.');
        }

        return Response::redirect('/configuracoes/backup');
    }

    public function saveDirectory(): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }

        $candidate = is_string($_POST['backup_path'] ?? null) ? $_POST['backup_path'] : '';
        try {
            $directory = BackupService::validateDirectory($candidate);
            $statement = $this->pdo->prepare(
                'UPDATE system_backup_settings SET backup_path = :path, updated_by = :user, updated_at = :updated WHERE id = 1'
            );
            $statement->execute([
                'path' => $directory,
                'user' => Auth::user()['id'] ?? null,
                'updated' => date('Y-m-d H:i:s'),
            ]);
            Audit::record($this->pdo, 'alteracao', 'system_backup_settings', 1, 'backup_path');
            Flash::success('Pasta de backup atualizada.');
        } catch (Throwable $exception) {
            error_log('[NewDOC][backup-path] ' . get_class($exception));
            Flash::error($exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Não foi possível salvar a pasta de backup.');
        }

        return Response::redirect('/configuracoes/backup');
    }

    public function saveSchedule(): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }

        $enabled = ($_POST['enabled'] ?? '') === '1' ? 1 : 0;
        $frequency = is_string($_POST['frequency'] ?? null) ? $_POST['frequency'] : '';
        $time = is_string($_POST['run_time'] ?? null) ? $_POST['run_time'] : '';
        $allowedDays = ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'];
        $daysInput = $_POST['days'] ?? [];
        $days = is_array($daysInput)
            ? array_values(array_unique(array_filter(
                $daysInput,
                static fn ($day): bool => is_string($day) && in_array($day, $allowedDays, true)
            )))
            : [];

        if (!in_array($frequency, ['daily', 'weekly'], true)
            || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $time) !== 1
            || ($frequency === 'weekly' && $enabled === 1 && $days === [])) {
            Flash::error('Programação inválida. Confira a periodicidade, os dias e o horário.');
            return Response::redirect('/configuracoes/backup');
        }

        $previousSchedule = $this->pdo->query('SELECT enabled, frequency, days, run_time, updated_by, updated_at FROM system_backup_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        sort($days);
        $daysValue = $frequency === 'weekly' ? implode(',', $days) : null;
        $statement = $this->pdo->prepare(
            'INSERT INTO system_backup_settings (id, enabled, frequency, days, run_time, updated_by, updated_at)
             VALUES (1, :enabled, :frequency, :days, :run_time, :updated_by, :updated_at)
             ON CONFLICT(id) DO UPDATE SET
                enabled = excluded.enabled,
                frequency = excluded.frequency,
                days = excluded.days,
                run_time = excluded.run_time,
                updated_by = excluded.updated_by,
                updated_at = excluded.updated_at'
        );
        $statement->execute([
            'enabled' => $enabled,
            'frequency' => $frequency,
            'days' => $daysValue,
            'run_time' => $time,
            'updated_by' => Auth::user()['id'] ?? null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Audit::record($this->pdo, 'alteracao', 'system_backup_settings', 1, 'schedule');

        $schedulerResult = BackupScheduler::apply([
            'enabled' => $enabled,
            'frequency' => $frequency,
            'days' => $daysValue,
            'run_time' => $time,
        ]);
        Audit::record(
            $this->pdo,
            'alteracao',
            'system_backup_settings',
            1,
            'scheduler_status',
            null,
            false,
            null,
            $schedulerResult['success'] ? 'success' : 'failure'
        );
        if ($schedulerResult['success']) {
            Flash::success($schedulerResult['message']);
        } else {
            if (is_array($previousSchedule)) {
                $restore = $this->pdo->prepare(
                    'UPDATE system_backup_settings
                     SET enabled = :enabled, frequency = :frequency, days = :days, run_time = :run_time,
                         updated_by = :updated_by, updated_at = :updated_at
                     WHERE id = 1'
                );
                $restore->execute($previousSchedule);
            } else {
                $this->pdo->exec('DELETE FROM system_backup_settings WHERE id = 1');
            }
            Flash::error('Não foi possível ' . ($enabled === 1 ? 'ativar' : 'desativar') . ' automaticamente no servidor. ' . $schedulerResult['message']);
            error_log('[NewDOC][backup-scheduler] Falha ao aplicar programação no Agendador do Windows.');
        }

        return Response::redirect('/configuracoes/backup');
    }

    public function download(string $filename): Response
    {
        if (!Auth::isAdmin()) {
            return $this->forbidden();
        }
        $path = $this->backupFilePath($filename);
        if ($path === null) {
            return View::render('errors/404', [], 404);
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return View::render('errors/404', [], 404);
        }
        Audit::record($this->pdo, 'consulta', 'system_backups', null, 'download', null, false, null, $filename);

        return new Response(200, $content, [
            'Content-Type' => 'application/vnd.sqlite3',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($content),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function delete(string $filename): Response
    {
        if (!$this->isAdminPost()) {
            return $this->forbidden();
        }
        if (($_POST['confirm_delete'] ?? '') !== '1') {
            Flash::error('Confirme a exclusão do backup selecionado.');
            return Response::redirect('/configuracoes/backup');
        }

        $path = $this->backupFilePath($filename);
        if ($path === null) {
            Flash::error('O backup selecionado não foi encontrado.');
            return Response::redirect('/configuracoes/backup');
        }

        try {
            BackupRetention::deletePair(dirname($path), $filename, 'delete');
            Flash::success('Backup e documentos associados excluídos.');
        } catch (Throwable $exception) {
            error_log('[NewDOC][backup-delete] ' . get_class($exception));
            Flash::error($exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Não foi possível excluir o backup. Nenhum arquivo foi removido sem auditoria.');
        }

        return Response::redirect('/configuracoes/backup');
    }

    private function schedule(): array
    {
        return $this->pdo->query(
            'SELECT enabled, frequency, days, run_time FROM system_backup_settings WHERE id = 1'
        )->fetch() ?: ['enabled' => 0, 'frequency' => 'daily', 'days' => '', 'run_time' => '02:00'];
    }

    private function backupFilePath(string $filename): ?string
    {
        if (preg_match('/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite$/', $filename) !== 1) {
            return null;
        }
        try {
            $directory = BackupService::directory();
        } catch (Throwable) {
            return null;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (is_link($path) || !is_file($path) || realpath(dirname($path)) !== realpath($directory)) {
            return null;
        }
        return $path;
    }

    private function recentBackups(): array
    {
        try {
            $directory = BackupService::directory();
        } catch (Throwable) {
            return [];
        }
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [] as $path) {
            $filename = basename($path);
            if (is_link($path) || !is_file($path)
                || preg_match('/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite$/', $filename) !== 1) {
                continue;
            }
            $files[] = [
                'filename' => $filename,
                'created_at' => DateTimeImmutable::createFromFormat('!Ymd-His', substr($filename, 7, 15))?->format('d/m/Y H:i:s') ?? 'Data indisponível',
                'size' => (int) filesize($path),
            ];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));
        return array_slice($files, 0, 50);
    }

    private function isAdminPost(): bool
    {
        return Auth::isAdmin()
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && Csrf::verify(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null);
    }

    private function forbidden(): Response
    {
        return View::render('errors/403', [], 403);
    }
}
