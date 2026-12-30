<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Auth;
use NewDoc\Config;
use NewDoc\Csrf;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use NewDoc\CompanySpreadsheet;
use NewDoc\CompanySpreadsheetSchema;
use PDO;
use RuntimeException;
use Throwable;

final class CompanySpreadsheetController
{
    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function template(int $companyId): Response
    {
        if (!Auth::can('companies', 'view') || !$this->companyExists($companyId)) {
            return View::render('errors/403', [], 403);
        }

        try {
            $bytes = (new CompanySpreadsheet($this->pdo))->template($companyId);

            return $this->download($bytes, 'modelo-oficial-empresa-newdoc.xlsx');
        } catch (Throwable $exception) {
            error_log('NewDOC: falha ao gerar modelo XLSX: ' . $exception->getMessage());

            return new Response(500, 'Não foi possível gerar o modelo XLSX.', [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
            ]);
        }
    }

    public function export(int $companyId): Response
    {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            return View::render('errors/419', [], 419);
        }
        if (!Auth::can('companies', 'view') || !$this->companyExists($companyId)) {
            return View::render('errors/403', [], 403);
        }
        try {
            $sections = $this->postedSections();
            $result = (new CompanySpreadsheet($this->pdo))->export($companyId, $sections);

            return $this->download($result['content'], $result['filename']);
        } catch (RuntimeException $exception) {
            Flash::error($exception->getMessage());

            return Response::redirect('/empresas/' . $companyId);
        } catch (Throwable $exception) {
            error_log('NewDOC: falha ao exportar XLSX da empresa #' . $companyId . ': ' . $exception->getMessage());
            Flash::error('Não foi possível gerar a planilha. Nenhum arquivo foi disponibilizado.');

            return Response::redirect('/empresas/' . $companyId);
        }
    }

    public function import(int $companyId): Response
    {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            return View::render('errors/419', [], 419);
        }
        if (!Auth::can('companies', 'view') || !$this->companyExists($companyId)) {
            return View::render('errors/403', [], 403);
        }
        if (($_POST['confirm_import'] ?? '') !== '1') {
            Flash::error('Confirme que deseja importar os dados da planilha.');

            return Response::redirect('/empresas/' . $companyId);
        }

        try {
            $sections = $this->postedSections();
            $file = $_FILES['spreadsheet'] ?? null;
            $maxBytes = max(1, Config::int('MAX_UPLOAD_BYTES', 20971520));
            if (!is_array($file) || !isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException($this->uploadError($file));
            }
            $temporaryPath = $file['tmp_name'] ?? null;
            if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
                throw new RuntimeException('O arquivo enviado não pôde ser validado como upload HTTP.');
            }
            $originalName = basename(str_replace('\\', '/', (string) ($file['name'] ?? '')));
            if ($originalName === '' || strlen($originalName) > 255
                || strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'xlsx') {
                throw new RuntimeException('Envie um arquivo .xlsx baixado pelo modelo oficial do NewDOC.');
            }
            $reportedSize = (int) ($file['size'] ?? 0);
            $actualSize = filesize($temporaryPath);
            if ($reportedSize < 1 || $actualSize === false || $actualSize < 1 || $actualSize > $maxBytes
                || $reportedSize > $maxBytes || $actualSize !== $reportedSize) {
                throw new RuntimeException('O arquivo está vazio ou excede MAX_UPLOAD_BYTES (' . $maxBytes . ' bytes).');
            }
            $bytes = file_get_contents($temporaryPath, false, null, 0, $maxBytes + 1);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $maxBytes) {
                throw new RuntimeException('Não foi possível ler o arquivo dentro do limite configurado.');
            }

            $result = (new CompanySpreadsheet($this->pdo))->import($companyId, $bytes, $sections);
            unset($bytes);
            Flash::success(
                'Importação concluída. ' . $result['created'] . ' criado(s), '
                . $result['updated'] . ' atualizado(s) e ' . $result['unchanged']
                . ' sem alterações. Registros ausentes na planilha foram preservados.'
            );
        } catch (RuntimeException $exception) {
            Flash::error($exception->getMessage());
        } catch (Throwable $exception) {
            error_log('NewDOC: falha na importação XLSX da empresa #' . $companyId . ': ' . $exception->getMessage());
            Flash::error('A importação foi cancelada. A transação foi revertida e nenhum dado parcial foi mantido.');
        }

        return Response::redirect('/empresas/' . $companyId);
    }

    private function companyExists(int $companyId): bool
    {
        if ($companyId < 1) {
            return false;
        }
        $query = $this->pdo->prepare('SELECT 1 FROM companies WHERE id = :id');
        $query->execute(['id' => $companyId]);

        return $query->fetchColumn() !== false;
    }

    private function postedSections(): array
    {
        $raw = $_POST['sections'] ?? null;
        if (!is_array($raw) || $raw === [] || count($raw) > count(CompanySpreadsheetSchema::sectionLabels())) {
            throw new RuntimeException('Selecione ao menos uma aba para continuar.');
        }
        foreach ($raw as $value) {
            if (!is_string($value)) {
                throw new RuntimeException('A seleção de abas é inválida.');
            }
        }

        return array_values(array_unique($raw));
    }

    private function uploadError(mixed $file): string
    {
        if (!is_array($file) || !isset($file['error'])) {
            return 'Selecione um arquivo XLSX.';
        }
        return match ((int) $file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'O arquivo excede o limite de upload do servidor.',
            UPLOAD_ERR_PARTIAL => 'O envio do arquivo foi interrompido. Tente novamente.',
            UPLOAD_ERR_NO_FILE => 'Selecione um arquivo XLSX.',
            UPLOAD_ERR_NO_TMP_DIR => 'O servidor não possui diretório temporário para uploads.',
            UPLOAD_ERR_CANT_WRITE => 'O servidor não conseguiu gravar o upload temporário.',
            UPLOAD_ERR_EXTENSION => 'Uma extensão do PHP interrompeu o upload.',
            default => 'Não foi possível receber o arquivo enviado.',
        };
    }

    private function download(string $bytes, string $filename): Response
    {
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) ?: 'empresa-newdoc.xlsx';

        return new Response(200, $bytes, [
            'Content-Type' => self::XLSX_MIME,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'attachment; filename="' . $safeFilename . '"',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
