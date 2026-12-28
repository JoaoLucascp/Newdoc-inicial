<?php

declare(strict_types=1);

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

use NewDoc\BackupService;
use NewDoc\CompanyImportPlanner;
use NewDoc\Database;

function canonicalCompanyCandidates(array $companies): array
{
    $candidates = [];
    foreach ($companies as $company) {
        $key = (string) ($company['normalized_key'] ?? '');
        $name = (string) ($company['name'] ?? '');
        $candidates[$key] = $name;
    }
    ksort($candidates, SORT_STRING);
    return $candidates;
}

function importUsage(): never
{
    fwrite(STDERR, "Uso: php bin/import-companies.php --manifest=caminho.json [--report=caminho.json] [--apply]\n");
    fwrite(STDERR, "Sem --apply, o comando opera em modo somente leitura. --apply cria backup antes de gravar.\n");
    exit(2);
}

function importPathHasSymlinkComponent(string $path): bool
{
    if (str_contains($path, "\0")) {
        return true;
    }

    $normalized = str_replace(['/', chr(92)], DIRECTORY_SEPARATOR, $path);
    if (DIRECTORY_SEPARATOR === chr(92)) {
        if (preg_match('/^[A-Za-z]:\\\\/', $normalized) !== 1) {
            return true;
        }
        $current = substr($normalized, 0, 3);
        $remaining = substr($normalized, 3);
    } else {
        if (!str_starts_with($normalized, DIRECTORY_SEPARATOR)) {
            $cwd = getcwd();
            if (!is_string($cwd)) {
                return true;
            }
            $normalized = $cwd . DIRECTORY_SEPARATOR . $normalized;
        }
        $current = DIRECTORY_SEPARATOR;
        $remaining = ltrim($normalized, DIRECTORY_SEPARATOR);
    }

    foreach (explode(DIRECTORY_SEPARATOR, $remaining) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            return true;
        }
        $current = $current === DIRECTORY_SEPARATOR
            ? $current . $segment
            : rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
        if (is_link($current)) {
            return true;
        }
    }

    return false;
}

/**
 * Reserve the output path before any database write. Exclusive creation prevents
 * overwriting an existing file and makes an invalid destination fail closed.
 *
 * @return array{path:string,handle:resource}
 */
function reserveImportReport(string $reportPath): array
{
    if ($reportPath === '' || str_contains($reportPath, "\0")) {
        throw new RuntimeException('Caminho do relatório inválido.');
    }

    $isAbsolute = str_starts_with($reportPath, DIRECTORY_SEPARATOR)
        || preg_match('/^[A-Za-z]:[\\\\\\\\]/', $reportPath) === 1;
    $absolutePath = $isAbsolute
        ? $reportPath
        : getcwd() . DIRECTORY_SEPARATOR . $reportPath;
    $directory = dirname($absolutePath);

    if (
        !is_dir($directory)
        || importPathHasSymlinkComponent($directory)
    ) {
        throw new RuntimeException('O diretório do relatório precisa existir e nenhum componente pode ser link simbólico ou traversal.');
    }

    $realDirectory = realpath($directory);
    if ($realDirectory === false || !is_dir($realDirectory) || !is_writable($realDirectory)) {
        throw new RuntimeException('O diretório do relatório precisa existir e ser gravável.');
    }

    $filename = basename($absolutePath);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        throw new RuntimeException('Nome do arquivo de relatório inválido.');
    }

    $target = $realDirectory . DIRECTORY_SEPARATOR . $filename;
    if (is_link($target) || file_exists($target)) {
        throw new RuntimeException('O relatório não pode preexistir nem ser um link simbólico.');
    }

    $handle = @fopen($target, 'x');
    if ($handle === false) {
        throw new RuntimeException('Não foi possível reservar o relatório sem sobrescrever um arquivo existente.');
    }

    return ['path' => $target, 'handle' => $handle];
}

$manifestPath = null;
$reportPath = null;
$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--manifest=')) {
        $manifestPath = substr($argument, 11);
    } elseif (str_starts_with($argument, '--report=')) {
        $reportPath = substr($argument, 9);
    } elseif ($argument === '--apply') {
        $apply = true;
    } else {
        importUsage();
    }
}
if (!is_string($manifestPath) || $manifestPath === '' || !is_file($manifestPath) || is_link($manifestPath)) {
    importUsage();
}

$reportReservation = null;
$reportCompleted = false;

try {
    $rawManifest = file_get_contents($manifestPath);
    if (!is_string($rawManifest)) {
        throw new RuntimeException('Não foi possível ler o manifesto.');
    }
    $manifest = json_decode($rawManifest, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest)) {
        throw new RuntimeException('O manifesto precisa conter um objeto JSON.');
    }

    // Validate and exclusively reserve the report before backup or database writes.
    if ($reportPath !== null) {
        $reportReservation = reserveImportReport($reportPath);
    }

    $databasePath = Database::path();
    if (!is_file($databasePath) || is_link($databasePath)) {
        throw new RuntimeException('Banco SQLite não encontrado ou caminho inválido.');
    }

    $readOnly = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $existing = $readOnly->query('SELECT id, name FROM companies ORDER BY id')->fetchAll();
    $plan = CompanyImportPlanner::build($manifest, $existing);
    $readOnly = null;

    if ($apply) {
        if ($plan['ambiguous'] !== []) {
            throw new RuntimeException('Aplicação bloqueada: existem chaves ambíguas no banco. Revise o relatório antes de tentar novamente.');
        }
        if ($plan['create'] !== []) {
            $backup = BackupService::create(false, 'cli');
            $pdo = Database::connection();
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $recheck = $pdo->query('SELECT id, name FROM companies ORDER BY id')->fetchAll();
                $freshPlan = CompanyImportPlanner::build($manifest, $recheck);
                if (
                    $freshPlan['ambiguous'] !== []
                    || canonicalCompanyCandidates($freshPlan['create']) !== canonicalCompanyCandidates($plan['create'])
                ) {
                    throw new RuntimeException('O cadastro de empresas mudou após o dry-run. Gere um novo relatório.');
                }

                $now = date('Y-m-d H:i:s');
                $insert = $pdo->prepare(
                    "INSERT INTO companies (name, contract_status, created_at, updated_at)
                     VALUES (:name, 'inexistente', :created_at, :updated_at)"
                );
                foreach ($freshPlan['create'] as $company) {
                    $insert->execute([
                        'name' => $company['name'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                $pdo->exec('COMMIT');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                } else {
                    try {
                        $pdo->exec('ROLLBACK');
                    } catch (Throwable) {
                    }
                }
                throw $exception;
            }
            $plan['applied'] = count($freshPlan['create']);
            $plan['backup'] = basename($backup['path']);
        } else {
            $plan['applied'] = 0;
            $plan['backup'] = null;
        }
    } else {
        $plan['mode'] = 'dry-run';
        $plan['database_modified'] = false;
    }

    $json = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (is_array($reportReservation)) {
        $handle = $reportReservation['handle'];
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Não foi possível bloquear o arquivo do relatório.');
        }
        $written = fwrite($handle, $json);
        if ($written !== strlen($json) || !fflush($handle)) {
            throw new RuntimeException('Não foi possível gravar o relatório completo.');
        }
        fclose($handle);
        @chmod($reportReservation['path'], 0600);
        $reportCompleted = true;
    }
    fwrite(STDOUT, $json);
} catch (Throwable $exception) {
    if (is_array($reportReservation)) {
        if (is_resource($reportReservation['handle'])) {
            fclose($reportReservation['handle']);
        }
        if (!$reportCompleted && is_file($reportReservation['path'])) {
            @unlink($reportReservation['path']);
        }
    }
    fwrite(STDERR, 'Falha na importação de empresas: ' . get_class($exception) . PHP_EOL);
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
