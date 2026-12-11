<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\Config;
use NewDoc\DocumentFileTypes;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use PDO;
use PDOException;
use RuntimeException;

final class DocumentController
{
    private const PAGE_SIZE = 15;
    private const TYPES = ['newsic', 'newbot', 'newvoz', 'contatos', 'outro'];
    private const STATUSES = ['pendente', 'em_analise', 'validado', 'historico', 'descartado'];
    // Formatos aceitos e tipos de conteúdo: ver NewDoc\DocumentFileTypes.

    public function __construct(private readonly PDO $pdo, private readonly ?string $storageDirectory = null)
    {
    }

    public function index(): Response
    {
        $companyIdValue = $_GET['company_id'] ?? null;
        if (!is_string($companyIdValue) || !ctype_digit($companyIdValue) || (int) $companyIdValue < 1) {
            return Response::redirect('/empresas');
        }
        $companyId = (int) $companyIdValue;
        $companyStatement = $this->pdo->prepare('SELECT name FROM companies WHERE id = :id');
        $companyStatement->execute(['id' => $companyId]);
        $companyName = $companyStatement->fetchColumn();
        if ($companyName === false) {
            return View::render('errors/404', [], 404);
        }

        $status = (string) ($_GET['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            $status = '';
        }
        $where = ['d.company_id = :company_id'];
        $parameters = ['company_id' => $companyId];
        if ($status !== '') {
            $where[] = 'd.source_status = :status';
            $parameters['status'] = $status;
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM documents d' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $statement = $this->pdo->prepare(
            'SELECT d.id, d.company_id, d.original_filename, d.document_type, d.source_status,
                    d.is_current, d.file_size_bytes, d.file_hash_sha256, d.created_at
             FROM documents d'
            . $whereSql . '
             ORDER BY d.created_at DESC, d.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        return View::render('documents/index', [
            'documents' => $statement->fetchAll(),
            'companyId' => $companyId,
            'companyName' => (string) $companyName,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'canManage' => Auth::canWrite('documents'),
            'canDelete' => Auth::can('documents', 'delete'),
            'statuses' => self::STATUSES,
        ]);
    }

    public function deleteSelected(): Response
    {
        if (!Auth::can('documents', 'delete')) {
            return View::render('errors/403', [], 403);
        }

        $companyId = filter_var($_POST['company_id'] ?? null, FILTER_VALIDATE_INT);
        $rawIds = $_POST['document_ids'] ?? null;
        if ($companyId === false || $companyId === null || $companyId < 1
            || !is_array($rawIds) || $rawIds === [] || count($rawIds) > 100
        ) {
            return View::render('errors/400', [], 400);
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            if (!is_string($rawId) && !is_int($rawId)) {
                return View::render('errors/400', [], 400);
            }
            $id = filter_var((string) $rawId, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                return View::render('errors/400', [], 400);
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return View::render('errors/400', [], 400);
        }

        $companyCheck = $this->pdo->prepare('SELECT 1 FROM companies WHERE id = :id');
        $companyCheck->execute(['id' => $companyId]);
        if (!$companyCheck->fetchColumn()) {
            return View::render('errors/404', [], 404);
        }

        $find = $this->pdo->prepare(
            'SELECT id, company_id, stored_filename FROM documents WHERE id = :id AND company_id = :company_id'
        );
        $documents = [];
        foreach ($ids as $id) {
            $find->execute(['id' => $id, 'company_id' => $companyId]);
            $document = $find->fetch();
            if (!$document) {
                return View::render('errors/404', [], 404);
            }
            $storedFilename = (string) $document['stored_filename'];
            if (preg_match('/\A[a-f0-9]{48}\.enc\z/D', $storedFilename) !== 1) {
                return View::render('errors/400', [], 400);
            }
            $documents[] = $document;
        }

        $storageDirectory = $this->storageDirectory ?? (NEWDOC_ROOT . '/storage/documents');
        if (is_link($storageDirectory)) {
            return View::render('errors/400', [], 400);
        }
        $realDirectory = realpath($storageDirectory);
        $quarantined = [];

        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare('DELETE FROM documents WHERE id = :id AND company_id = :company_id');
            foreach ($documents as $document) {
                $id = (int) $document['id'];
                $storedFilename = (string) $document['stored_filename'];
                if ($realDirectory !== false) {
                    $path = $realDirectory . DIRECTORY_SEPARATOR . $storedFilename;
                    if (is_link($path)) {
                        throw new RuntimeException('O arquivo armazenado não passou na validação de segurança.');
                    }
                    if (is_file($path)) {
                        $realPath = realpath($path);
                        if ($realPath === false || !str_starts_with($realPath, $realDirectory . DIRECTORY_SEPARATOR)) {
                            throw new RuntimeException('O caminho do arquivo armazenado não passou na validação de segurança.');
                        }
                        $quarantinePath = $path . '.deleting-' . bin2hex(random_bytes(8));
                        if (!rename($path, $quarantinePath)) {
                            throw new RuntimeException('Não foi possível preparar o arquivo para exclusão segura.');
                        }
                        $quarantined[] = [$quarantinePath, $path, $id];
                    }
                }

                $delete->execute(['id' => $id, 'company_id' => $companyId]);
                if ($delete->rowCount() !== 1) {
                    throw new RuntimeException('O documento selecionado não pôde ser removido.');
                }
                Audit::record($this->pdo, 'exclusao', 'documents', $id, 'record', (int) $companyId);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (array_reverse($quarantined) as [$quarantinePath, $originalPath]) {
                if (is_file($quarantinePath) && !file_exists($originalPath)) {
                    @rename($quarantinePath, $originalPath);
                }
            }
            throw $exception;
        }

        foreach ($quarantined as [$quarantinePath, $originalPath, $id]) {
            if (is_file($quarantinePath) && !@unlink($quarantinePath)) {
                error_log('NewDOC: falha ao remover arquivo criptografado após exclusão do documento #' . $id . '.');
            }
        }

        $count = count($documents);
        Flash::success($count . ($count === 1 ? ' documento excluído.' : ' documentos excluídos.'));

        return Response::redirect('/documentos?company_id=' . $companyId);
    }

    public function create(): Response
    {
        $companies = $this->pdo->query('SELECT id, name FROM companies ORDER BY name COLLATE NOCASE, id')->fetchAll();

        return View::render('documents/form', [
            'companies' => $companies,
            'errors' => [],
            'values' => ['company_id' => is_string($_GET['company_id'] ?? null) && ctype_digit($_GET['company_id']) ? $_GET['company_id'] : ''],
            'maxUploadBytes' => Config::int('MAX_UPLOAD_BYTES', 20971520),
        ]);
    }

    public function store(): Response
    {
        if (!Auth::canWrite('documents')) {
            return View::render('errors/403', [], 403);
        }

        $companies = $this->pdo->query('SELECT id, name FROM companies ORDER BY name COLLATE NOCASE, id')->fetchAll();
        $errors = [];
        $values = [
            'company_id' => trim((string) ($_POST['company_id'] ?? '')),
            'document_type' => (string) ($_POST['document_type'] ?? ''),
            'notes' => trim((string) ($_POST['notes'] ?? '')),
        ];
        $companyId = $values['company_id'] === '' ? null : filter_var($values['company_id'], FILTER_VALIDATE_INT);
        if ($values['company_id'] !== '' && $companyId === false) {
            $errors['company_id'] = 'Selecione uma empresa válida.';
        }
        if ($companyId !== null && $companyId !== false) {
            $checkCompany = $this->pdo->prepare('SELECT name FROM companies WHERE id = :id');
            $checkCompany->execute(['id' => $companyId]);
            $companyName = $checkCompany->fetchColumn();
            if ($companyName === false) {
                $errors['company_id'] = 'A empresa selecionada não foi encontrada.';
            } else {
                $duplicates = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM companies WHERE name = :name COLLATE NOCASE'
                );
                $duplicates->execute(['name' => $companyName]);
                if ((int) $duplicates->fetchColumn() > 1
                    && ($_POST['confirm_company_link'] ?? '') !== '1'
                ) {
                    $errors['confirm_company_link'] = 'Há empresas com o mesmo nome. Confirme o vínculo pelo ID selecionado.';
                }
            }
        }
        if (!in_array($values['document_type'], self::TYPES, true)) {
            $errors['document_type'] = 'Selecione um tipo de documento válido.';
        }
        if (strlen($values['notes']) > 2000) {
            $errors['notes'] = 'As observações devem ter até 2.000 caracteres.';
        }
        $file = $_FILES['document'] ?? null;
        $maxBytes = Config::int('MAX_UPLOAD_BYTES', 20971520);
        if (!is_array($file) || !isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            $errors['document'] = $this->uploadError($file);
        } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
            $errors['document'] = 'O arquivo enviado não pôde ser validado.';
        } elseif ((int) $file['size'] < 1 || (int) $file['size'] > $maxBytes) {
            $errors['document'] = 'O arquivo está vazio ou excede o limite configurado.';
        }

        $originalName = '';
        $extension = '';
        $sha256 = '';
        if ($errors === [] && is_array($file)) {
            $originalName = basename(str_replace('\\', '/', (string) $file['name']));
            if (strlen($originalName) > 255 || $originalName === '') {
                $errors['document'] = 'Nome de arquivo inválido.';
            }
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            if (!DocumentFileTypes::isAllowed($extension)) {
                $errors['document'] = 'Formato não permitido. Formatos aceitos: ' . DocumentFileTypes::allowedLabel() . '.';
            }
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file((string) $file['tmp_name']);
            if ($extension !== '' && DocumentFileTypes::isAllowed($extension)
                && !DocumentFileTypes::matchesMime($extension, $mime)
            ) {
                $errors['document'] = 'O conteúdo do arquivo não corresponde ao formato informado.';
            }
            $sha256 = hash_file('sha256', (string) $file['tmp_name']) ?: '';
            if ($sha256 === '') {
                $errors['document'] = 'Não foi possível verificar a integridade do arquivo.';
            } else {
                $duplicate = $this->pdo->prepare(
                    'SELECT 1 FROM documents WHERE file_hash_sha256 = :hash'
                );
                $duplicate->execute(['hash' => $sha256]);
                if ($duplicate->fetchColumn()) {
                    $errors['document'] = 'Este arquivo já está registrado no acervo.';
                }
            }
        }

        if ($errors === []) {
            try {
                \NewDoc\CredentialCipher::assertAvailable();
            } catch (RuntimeException) {
                $errors['document'] = 'A criptografia não está configurada. Solicite a configuração segura de CREDENTIALS_KEY.';
            }
        }

        if ($errors !== []) {
            return View::render('documents/form', [
                'companies' => $companies,
                'errors' => $errors,
                'values' => $values,
                'maxUploadBytes' => $maxBytes,
            ], 422);
        }

        $storedFilename = bin2hex(random_bytes(24)) . '.enc';
        $storageDirectory = NEWDOC_ROOT . '/storage/documents';
        if (!is_dir($storageDirectory)
            && !mkdir($storageDirectory, 0700, true)
            && !is_dir($storageDirectory)
        ) {
            throw new RuntimeException('Não foi possível preparar o armazenamento de documentos.');
        }
        $destination = $storageDirectory . '/' . $storedFilename;
        $originalContent = file_get_contents((string) $file['tmp_name']);
        if ($originalContent === false) {
            throw new RuntimeException('Não foi possível ler o arquivo recebido.');
        }
        $encryptedContent = \NewDoc\CredentialCipher::encrypt($originalContent);
        unset($originalContent);
        $encryptedLength = strlen($encryptedContent);
        $writtenBytes = file_put_contents($destination, $encryptedContent, LOCK_EX);
        unset($encryptedContent);
        if ($writtenBytes === false || $writtenBytes !== $encryptedLength) {
            if (is_file($destination)) {
                unlink($destination);
            }
            throw new RuntimeException('Não foi possível armazenar o documento criptografado.');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $this->pdo->beginTransaction();
            $insert = $this->pdo->prepare(
                'INSERT INTO documents
                    (company_id, original_filename, stored_filename, file_path, file_hash_sha256,
                     file_size_bytes, document_type, source_status, is_current, uploaded_by,
                     notes, created_at, updated_at)
                 VALUES
                    (:company_id, :original_filename, :stored_filename, :file_path, :file_hash_sha256,
                     :file_size_bytes, :document_type, :source_status, 0, :uploaded_by,
                     :notes, :created_at, :updated_at)'
            );
            $insert->execute([
                'company_id' => $companyId,
                'original_filename' => $originalName,
                'stored_filename' => $storedFilename,
                'file_path' => 'documents/' . $storedFilename,
                'file_hash_sha256' => $sha256,
                'file_size_bytes' => (int) $file['size'],
                'document_type' => $values['document_type'],
                'source_status' => 'pendente',
                'uploaded_by' => Auth::user()['id'],
                'notes' => $values['notes'] === '' ? null : $values['notes'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $documentId = (int) $this->pdo->lastInsertId();
            Audit::record(
                $this->pdo,
                'criacao',
                'documents',
                $documentId,
                'record',
                $companyId === false ? null : $companyId
            );
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (is_file($destination)) {
                unlink($destination);
            }
            if ($exception instanceof PDOException && str_contains($exception->getMessage(), 'UNIQUE')) {
                return View::render('documents/form', [
                    'companies' => $companies,
                    'errors' => ['document' => 'Este arquivo já está registrado no acervo.'],
                    'values' => $values,
                    'maxUploadBytes' => $maxBytes,
                ], 422);
            }

            throw $exception;
        }

        Flash::success('Documento registrado e armazenado criptografado, sem importação de dados.');

        return Response::redirect($companyId !== null && $companyId !== false ? '/documentos?company_id=' . (int) $companyId : '/empresas');
    }

    public function updateStatus(int $id): Response
    {
        if (!Auth::canWrite('documents')) {
            return View::render('errors/403', [], 403);
        }
        $status = (string) ($_POST['source_status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            return View::render('errors/400', [], 400);
        }
        $existing = $this->pdo->prepare(
            'SELECT company_id, source_status FROM documents WHERE id = :id'
        );
        $existing->execute(['id' => $id]);
        $document = $existing->fetch();
        if (!$document) {
            return View::render('errors/404', [], 404);
        }

        $companyId = $document['company_id'] === null ? null : (int) $document['company_id'];
        if ($document['source_status'] !== $status) {
            $this->pdo->beginTransaction();
            try {
                $update = $this->pdo->prepare(
                    'UPDATE documents SET source_status = :status, updated_at = :updated_at WHERE id = :id'
                );
                $update->execute([
                    'status' => $status,
                    'updated_at' => date('Y-m-d H:i:s'),
                    'id' => $id,
                ]);
                Audit::record(
                    $this->pdo,
                    'alteracao',
                    'documents',
                    $id,
                    'source_status',
                    $document['company_id'] === null ? null : (int) $document['company_id']
                );
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                throw $exception;
            }
            Flash::success('Status do documento atualizado. Nenhum dado foi importado.');
        }

        return Response::redirect($companyId !== null ? '/documentos?company_id=' . $companyId : '/empresas');
    }

    private function uploadError(mixed $file): string
    {
        if (!is_array($file) || !isset($file['error'])) {
            return 'Selecione um arquivo para registrar.';
        }

        return match ((int) $file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'O arquivo excede o limite permitido pelo servidor.',
            UPLOAD_ERR_PARTIAL => 'O envio do arquivo foi interrompido. Tente novamente.',
            UPLOAD_ERR_NO_FILE => 'Selecione um arquivo para registrar.',
            default => 'Não foi possível receber o arquivo enviado.',
        };
    }
}
