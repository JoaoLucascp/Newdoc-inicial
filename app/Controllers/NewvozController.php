<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use DateTimeImmutable;
use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\CredentialCipher;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use PDO;

final class NewvozController
{
    private const PAGE_SIZE = 15;
    private const STATUSES = ['ativo', 'inativo', 'cancelado'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        $queryInput = $_GET['q'] ?? '';
        $query = is_string($queryInput) ? trim(substr($queryInput, 0, 160)) : '';
        $where = '';
        $parameters = [];
        if ($query !== '') {
            $where = " WHERE (l.phone_number LIKE :query1 ESCAPE '\\' OR c.name LIKE :query2 ESCAPE '\\' OR l.carrier LIKE :query3 ESCAPE '\\')";
            $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
            $parameters = ['query1' => $needle, 'query2' => $needle, 'query3' => $needle];
        }
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM newvoz_lines l JOIN companies c ON c.id = l.company_id' . $where
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
        $statement = $this->pdo->prepare(
            'SELECT l.id, l.company_id, l.phone_number, l.extension, l.carrier, l.plan, l.minute_limit, l.due_date, l.status, l.channels, l.updated_at, c.name AS company_name
             FROM newvoz_lines l JOIN companies c ON c.id = l.company_id' . $where . '
             ORDER BY c.name COLLATE NOCASE, l.phone_number COLLATE NOCASE, l.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE)
        );
        $statement->execute($parameters);

        return View::render('newvoz/index', [
            'lines' => $lines,
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'canAdd' => Auth::can('newvoz', 'add'),
        ]);
    }

    public function company(int $companyId): Response
    {
        $company = $this->findCompany($companyId);
        if ($company === null) {
            return View::render('errors/404', [], 404);
        }
        $statement = $this->pdo->prepare(
            "SELECT * FROM newvoz_lines WHERE company_id = :company_id
             ORDER BY CASE status WHEN 'ativo' THEN 0 WHEN 'inativo' THEN 1 ELSE 2 END, phone_number COLLATE NOCASE, id DESC"
        );
        $statement->execute(['company_id' => $companyId]);
        $lines = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lines as &$line) {
            $line['has_sip_password'] = !empty($line['sip_password_encrypted']);
            unset($line['sip_password_encrypted']);
        }
        unset($line);
        Audit::record($this->pdo, 'consulta', 'newvoz_lines', null, null, $companyId);

        return View::render('newvoz/company', [
            'company' => $company,
            'lines' => $lines,
            'canView' => Auth::can('newvoz', 'view'),
            'canAdd' => Auth::can('newvoz', 'add'),
            'canEdit' => Auth::can('newvoz', 'edit'),
            'canDelete' => Auth::can('newvoz', 'delete'),
        ]);
    }

    public function store(int $companyId): Response
    {
        if (!Auth::can('newvoz', 'add')) {
            return Auth::denyAction($this->pdo, 'newvoz', 'add', 'newvoz_lines', null, $companyId);
        }
        $company = $this->findCompany($companyId);
        if ($company === null) {
            return View::render('errors/404', [], 404);
        }
        [$data, $errors] = $this->validatedInput();
        if ($errors !== []) {
            Flash::error('Corrija os campos destacados e tente novamente.');
            return Response::redirect('/empresas/' . $companyId . '/newvoz');
        }
        $now = date('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO newvoz_lines
                    (company_id, phone_number, extension, carrier, plan, minute_limit, due_date, status, notes, channels, portability_scheduled_at, trunk_number, sip_server, sip_port, sip_login, sip_password_encrypted, primary_codec, secondary_codec, ported_numbers, created_at, updated_at, created_by, updated_by)
                 VALUES
                 (:company_id, :phone_number, :extension, :carrier, :plan, :minute_limit, :due_date, :status, :notes, :channels, :portability_scheduled_at, :trunk_number, :sip_server, :sip_port, :sip_login, :sip_password_encrypted, :primary_codec, :secondary_codec, :ported_numbers, :created_at, :updated_at, :created_by, :updated_by)'
            );
            $statement->execute($data + [
                'company_id' => $companyId,
                'created_at' => $now,
                'updated_at' => $now,
                'created_by' => Auth::user()['id'],
                'updated_by' => Auth::user()['id'],
            ]);
            $id = (int) $this->pdo->lastInsertId();
            Audit::record($this->pdo, 'criacao', 'newvoz_lines', $id, 'record', $companyId);
            if ($data['sip_password_encrypted'] !== null) {
                Audit::record($this->pdo, 'criacao', 'newvoz_lines', $id, 'sip_password', $companyId, true);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        Flash::success('Linha Newvoz cadastrada com sucesso.');

        return Response::redirect('/empresas/' . $companyId . '/newvoz');
    }

    public function update(int $id): Response
    {
        if (!Auth::can('newvoz', 'edit')) {
            return Auth::denyAction($this->pdo, 'newvoz', 'edit', 'newvoz_lines', $id, null);
        }
        $existing = $this->findLine($id);
        if ($existing === null) {
            return View::render('errors/404', [], 404);
        }
        [$data, $errors] = $this->validatedInput($existing);
        if ($errors !== []) {
            Flash::error('Corrija os campos destacados e tente novamente.');
            return Response::redirect('/empresas/' . $existing['company_id'] . '/newvoz');
        }
        $now = date('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'UPDATE newvoz_lines SET phone_number = :phone_number, extension = :extension, carrier = :carrier, plan = :plan,
                 minute_limit = :minute_limit, due_date = :due_date, status = :status, notes = :notes,
                 channels = :channels, portability_scheduled_at = :portability_scheduled_at,
                 trunk_number = :trunk_number, sip_server = :sip_server, sip_port = :sip_port,
                 sip_login = :sip_login, sip_password_encrypted = :sip_password_encrypted,
                 primary_codec = :primary_codec, secondary_codec = :secondary_codec, ported_numbers = :ported_numbers,
                 updated_at = :updated_at, updated_by = :updated_by WHERE id = :id'
            );
            $statement->execute($data + [
                'id' => $id,
                'updated_at' => $now,
                'updated_by' => Auth::user()['id'],
            ]);
            foreach ($data as $field => $value) {
                if (($existing[$field] ?? null) !== $value) {
                    $sensitive = $field === 'sip_password_encrypted';
                    Audit::record($this->pdo, 'alteracao', 'newvoz_lines', $id, $sensitive ? 'sip_password' : $field, (int) $existing['company_id'], $sensitive);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        Flash::success('Linha Newvoz atualizada.');

        return Response::redirect('/empresas/' . $existing['company_id'] . '/newvoz');
    }

    public function delete(int $id): Response
    {
        if (!Auth::can('newvoz', 'delete')) {
            return Auth::denyAction($this->pdo, 'newvoz', 'delete', 'newvoz_lines', $id, null);
        }
        $existing = $this->findLine($id);
        if ($existing === null) {
            return View::render('errors/404', [], 404);
        }
        $companyId = (int) $existing['company_id'];
        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare('DELETE FROM newvoz_lines WHERE id = :id');
            $delete->execute(['id' => $id]);
            Audit::record($this->pdo, 'exclusao', 'newvoz_lines', $id, 'record', $companyId);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        Flash::success('Linha Newvoz excluída.');

        return Response::redirect('/empresas/' . $companyId . '/newvoz');
    }

    private function findCompany(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, name FROM companies WHERE id = :id');
        $statement->execute(['id' => $id]);
        $company = $statement->fetch();

        return $company === false ? null : $company;
    }

    private function findLine(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM newvoz_lines WHERE id = :id');
        $statement->execute(['id' => $id]);
        $line = $statement->fetch();

        return $line === false ? null : $line;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private function validatedInput(?array $existing = null): array
    {
        $errors = [];
        $data = [];

        $phone = trim((string) ($_POST['phone_number'] ?? ''));
        if ($phone === '' || strlen($phone) > 40) {
            $errors['phone_number'] = 'Informe um número telefônico válido (até 40 caracteres).';
        }
        $data['phone_number'] = $phone;

        foreach (['extension' => 40, 'carrier' => 120, 'plan' => 160, 'notes' => 2000,
            'trunk_number' => 40, 'sip_server' => 255, 'sip_login' => 160,
            'primary_codec' => 80, 'secondary_codec' => 80, 'ported_numbers' => 10000] as $field => $max) {
            $raw = $_POST[$field] ?? '';
            if (!is_string($raw)) {
                $errors[$field] = 'Informe um valor válido.';
                $raw = '';
            }
            $value = trim($raw);
            if (strlen($value) > $max) {
                $errors[$field] = 'O campo excede o limite permitido.';
            }
            $data[$field] = $value === '' ? null : $value;
        }

        $minuteInput = $_POST['minute_limit'] ?? '';
        $minuteLimit = $minuteInput === '' ? null : filter_var($minuteInput, FILTER_VALIDATE_INT);
        if ($minuteInput !== '' && ($minuteLimit === false || $minuteLimit < 0)) {
            $errors['minute_limit'] = 'Informe um número inteiro válido maior ou igual a zero.';
        }
        $data['minute_limit'] = $minuteLimit === false ? null : $minuteLimit;

        $channelsInput = $_POST['channels'] ?? '';
        $channels = $channelsInput === '' ? null : filter_var($channelsInput, FILTER_VALIDATE_INT);
        if ($channelsInput !== '' && ($channels === false || $channels < 0 || $channels > PHP_INT_MAX)) {
            $errors['channels'] = 'Informe um número inteiro não negativo dentro do limite do sistema.';
        }
        $data['channels'] = $channels === false ? null : $channels;

        $portInput = $_POST['sip_port'] ?? '';
        $port = $portInput === '' ? null : filter_var($portInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($portInput !== '' && $port === false) {
            $errors['sip_port'] = 'Informe uma porta entre 1 e 65.535.';
        }
        $data['sip_port'] = $port === false ? null : $port;

        $dueInput = $_POST['due_date'] ?? '';
        $dueDate = null;
        if ($dueInput !== '') {
            $dueDate = is_string($dueInput) ? DateTimeImmutable::createFromFormat('!Y-m-d', $dueInput) : false;
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($dueDate === false || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                $errors['due_date'] = 'Informe uma data válida no formato AAAA-MM-DD.';
                $dueDate = null;
            }
        }
        $data['due_date'] = $dueDate === null ? null : $dueDate->format('Y-m-d');

        $portabilityInput = $_POST['portability_scheduled_at'] ?? '';
        $portability = null;
        if ($portabilityInput !== '') {
            $portability = is_string($portabilityInput)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $portabilityInput)
                : false;
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($portability === false || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                $errors['portability_scheduled_at'] = 'Informe uma data e hora válidas.';
                $portability = null;
            }
        }
        $data['portability_scheduled_at'] = $portability?->format('Y-m-d H:i:s');

        $statusInput = $_POST['status'] ?? 'ativo';
        $status = is_string($statusInput) ? $statusInput : '';
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Selecione um status válido.';
            $status = 'ativo';
        }
        $data['status'] = $status;

        $rawPassword = $_POST['sip_password'] ?? '';
        if (!is_string($rawPassword)) {
            $errors['sip_password'] = 'Informe uma senha SIP válida.';
            $rawPassword = '';
        }
        $rawPassword = $rawPassword === '' ? '' : $rawPassword;
        $storedPassword = $existing['sip_password_encrypted'] ?? null;
        $data['sip_password_encrypted'] = $storedPassword;
        if ($rawPassword !== '') {
            if (strlen($rawPassword) > 4096) {
                $errors['sip_password'] = 'A senha excede o limite permitido.';
            } else {
                try {
                    CredentialCipher::assertAvailable();
                    $data['sip_password_encrypted'] = CredentialCipher::encrypt($rawPassword);
                } catch (\\RuntimeException) {
                    $errors['sip_password'] = 'A criptografia não está configurada. Configure CREDENTIALS_KEY antes de salvar credenciais SIP.';
                }
            }
        }
        if ($rawPassword !== '' && function_exists('sodium_memzero')) {
            sodium_memzero($rawPassword);
        }

        return [$data, $errors];
    }
}
