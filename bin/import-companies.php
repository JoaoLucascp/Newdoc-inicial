<?php

declare(strict_types=1);

define('NEWDOC_ROOT', dirname(__DIR__));
require NEWDOC_ROOT . '/bootstrap.php';

use NewDoc\BackupService;
use NewDoc\CompanyImportPlanner;
use NewDoc\Database;

function importUsage(): never
{
    fwrite(STDERR, "Uso: php bin/import-companies.php --manifest=caminho.json [--report=caminho.json] [--apply]\n");
    fwrite(STDERR, "Sem --apply, o comando opera em modo somente leitura. --apply cria backup antes de gravar.\n");
    exit(2);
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

try {
    $rawManifest = file_get_contents($manifestPath);
    if (!is_string($rawManifest)) {
        throw new RuntimeException('Não foi possível ler o manifesto.');
    }
    $manifest = json_decode($rawManifest, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest)) {
        throw new RuntimeException('O manifesto precisa conter um objeto JSON.');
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
                if ($freshPlan['ambiguous'] !== [] || count($freshPlan['create']) !== count($plan['create'])) {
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
                    try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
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
    if ($reportPath !== null) {
        $directory = dirname($reportPath);
        if (!is_dir($directory) || is_link($reportPath)) {
            throw new RuntimeException('O diretório do relatório precisa existir e o destino não pode ser link simbólico.');
        }
        if (file_put_contents($reportPath, $json, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível salvar o relatório.');
        }
        @chmod($reportPath, 0600);
    }
    fwrite(STDOUT, $json);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Falha na importação de empresas: ' . get_class($exception) . PHP_EOL);
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
