<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use DateTimeImmutable;
use NewDoc\Audit;
use NewDoc\Auth;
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
            'SELECT l.id, l.company_id, l.phone_number, l.extension, l.carrier, l.plan, l.minute_limit, l.due_date, l.status, l.updated_at, c.name AS company_name
             FROM newvoz_lines l JOIN companies c ON c.id = l.company_id' . $where . '
             ORDER BY c.name COLLATE NOCASE, l.phone_number COLLATE NOCASE, l.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE)
        );
        $statement->execute($parameters);

        return View::render('newvoz/index', [
            'lines' => $statement->fetchAll(),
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
            "SELECT id, phone_number, extension, carrier, plan, minute_limit, due_date, status, notes, updated_at
             FROM newvoz_lines WHERE company_id = :company_id
             ORDER BY CASE status WHEN 'ativo' THEN 0 WHEN 'inativo' THEN 1 ELSE 2 END, phone_number COLLATE NOCASE, id DESC"
        );
        $statement->execute(['company_id' => $companyId]);
        Audit::record($this->pdo, 'consulta', 'newvoz_lines', null, null, $companyId);

        return View::render('newvoz/company', [
            'company' => $company,
            'lines' => $statement->fetchAll(),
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
                    (company_id, phone_number, extension, carrier, plan, minute_limit, due_date, status, notes, created_at, updated_at, created_by, updated_by)
                 VALUES
                    (:company_id, :phone_number, :extension, :carrier, :plan, :minute_limit, :due_date, :status, :notes, :created_at, :updated_at, :created_by, :updated_by)'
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
        [$data, $errors] = $this->validatedInput();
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
                 updated_at = :updated_at, updated_by = :updated_by WHERE id = :id'
            );
            $statement->execute($data + [
                'id' => $id,
                'updated_at' => $now,
                'updated_by' => Auth::user()['id'],
            ]);
            foreach ($data as $field => $value) {
                if (($existing[$field] ?? null) !== $value) {
                    Audit::record($this->pdo, 'alteracao', 'newvoz_lines', $id, $field, (int) $existing['company_id']);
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
    private function validatedInput(): array
    {
        $errors = [];
        $data = [];

        $phone = trim((string) ($_POST['phone_number'] ?? ''));
        if ($phone === '' || strlen($phone) > 40) {
            $errors['phone_number'] = 'Informe um número telefônico válido (até 40 caracteres).';
        }
        $data['phone_number'] = $phone;

        foreach (['extension' => 40, 'carrier' => 120, 'plan' => 160, 'notes' => 2000] as $field => $max) {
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

        $dueInput = $_POST['due_date'] ?? '';
        $dueDate = null;
        if ($dueInput !== '') {
            $dueDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dueInput);
            if ($dueDate === false) {
                $errors['due_date'] = 'Informe uma data válida no formato AAAA-MM-DD.';
                $dueDate = null;
            }
        }
        $data['due_date'] = $dueDate === null ? null : $dueDate->format('Y-m-d');

        $statusInput = $_POST['status'] ?? 'ativo';
        $status = is_string($statusInput) ? $statusInput : '';
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Selecione um status válido.';
            $status = 'ativo';
        }
        $data['status'] = $status;

        return [$data, $errors];
    }
}
