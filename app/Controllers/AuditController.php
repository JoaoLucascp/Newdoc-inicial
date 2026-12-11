<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use DateTimeImmutable;
use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\Response;
use NewDoc\View;
use PDO;

final class AuditController
{
    private const PAGE_SIZE = 25;
    private const MAX_TERMS = 5;
    private const ESCAPE = " ESCAPE '\\'";
    private const SENSITIVE_LABEL = 'Campo sensível alterado';
    private const ACTION_LABELS = [
        'criacao' => 'Criação',
        'alteracao' => 'Alteração',
        'exclusao' => 'Exclusão',
        'consulta' => 'Consulta',
        'importacao' => 'Importação',
        'login' => 'Login',
        'logout' => 'Logout',
        'acesso_negado' => 'Acesso negado',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        if (!Auth::can('audit', 'view')) {
            return View::render('errors/403', [], 403);
        }

        $filters = [
            'q' => is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 200)) : '',
            'user_id' => self::positiveId($_GET['user_id'] ?? null),
            'company_id' => self::positiveId($_GET['company_id'] ?? null),
            'table_name' => self::tableName($_GET['table_name'] ?? null),
            'action' => is_string($_GET['action'] ?? null) && isset(self::ACTION_LABELS[$_GET['action']])
                ? $_GET['action'] : '',
            'date_from' => self::validDate($_GET['date_from'] ?? null),
            'date_to' => self::validDate($_GET['date_to'] ?? null),
        ];

        if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_to'] < $filters['date_from']) {
            $filters['date_to'] = '';
        }

        $where = [];
        $parameters = [];
        if ($filters['user_id'] !== '') {
            $where[] = 'a.user_id = :filter_user_id';
            $parameters['filter_user_id'] = (int) $filters['user_id'];
        }
        if ($filters['company_id'] !== '') {
            $where[] = 'a.company_id = :filter_company_id';
            $parameters['filter_company_id'] = (int) $filters['company_id'];
        }
        if ($filters['table_name'] !== '') {
            $where[] = 'a.table_name = :filter_table_name';
            $parameters['filter_table_name'] = $filters['table_name'];
        }
        if ($filters['action'] !== '') {
            $where[] = 'a.action = :filter_action';
            $parameters['filter_action'] = $filters['action'];
        }
        if ($filters['date_from'] !== '') {
            $where[] = 'a.created_at >= :filter_date_from';
            $parameters['filter_date_from'] = $filters['date_from'] . ' 00:00:00';
        }
        if ($filters['date_to'] !== '') {
            $dateExclusive = (new DateTimeImmutable($filters['date_to']))->modify('+1 day')->format('Y-m-d');
            $where[] = 'a.created_at < :filter_date_to';
            $parameters['filter_date_to'] = $dateExclusive . ' 00:00:00';
        }

        $query = $filters['q'];
        $terms = array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_TERMS);
        foreach ($terms as $index => $term) {
            $term = mb_substr($term, 0, 60);
            $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $folded = self::fold($term);
            $like = static fn (string $expression, string $name): string => $expression . ' LIKE :' . $name . self::ESCAPE;

            $options = [
                $like('u.name', "t{$index}_user"),
                $like("a.table_name || COALESCE(' #' || NULLIF(a.record_id, 0), '')", "t{$index}_record"),
                '(a.sensitive_field = 0 AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%password%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%passwd%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%token%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%secret%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%api_key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%api-key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%apikey%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%credential%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%private_key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%private-key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%privatekey%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%access_key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%access-key%\' AND lower(COALESCE(a.field_name, \'\')) NOT LIKE \'%accesskey%\' AND ' . $like('a.field_name', "t{$index}_field") . ')',
                $like('c.name', "t{$index}_company"),
            ];
            foreach (['user', 'record', 'field', 'company'] as $part) {
                $parameters["t{$index}_{$part}"] = $needle;
            }
            $matched = 0;
            foreach (self::ACTION_LABELS as $value => $label) {
                if (str_contains(self::fold($label), $folded)) {
                    $options[] = "a.action = :t{$index}_a{$matched}";
                    $parameters["t{$index}_a{$matched}"] = $value;
                    $matched++;
                }
            }
            if (str_contains(self::fold(self::SENSITIVE_LABEL), $folded)) {
                $options[] = 'a.sensitive_field = 1';
            }
            $where[] = '(' . implode(' OR ', $options) . ')';
        }

        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $from = ' FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             LEFT JOIN companies c ON c.id = a.company_id';
        $count = $this->pdo->prepare('SELECT COUNT(*)' . $from . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;

        // Os valores são projetados como NULL para qualquer evento marcado como sensível.
        $statement = $this->pdo->prepare(
            'SELECT a.id, a.action, a.table_name, a.record_id, a.field_name,
                    CASE WHEN a.sensitive_field = 0 THEN a.old_value ELSE NULL END AS old_value,
                    CASE WHEN a.sensitive_field = 0 THEN a.new_value ELSE NULL END AS new_value,
                    a.sensitive_field, a.ip_address, a.created_at, u.name AS user_name,
                    c.id AS company_id, c.name AS company_name'
            . $from . $whereSql . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        $users = $this->pdo->query(
            'SELECT DISTINCT u.id, u.name FROM users u
             INNER JOIN audit_logs a ON a.user_id = u.id
             ORDER BY u.name COLLATE NOCASE'
        )->fetchAll();
        $companies = $this->pdo->query(
            'SELECT DISTINCT c.id, c.name FROM companies c
             INNER JOIN audit_logs a ON a.company_id = c.id
             ORDER BY c.name COLLATE NOCASE, c.id'
        )->fetchAll();
        $tables = $this->pdo->query(
            'SELECT DISTINCT table_name FROM audit_logs ORDER BY table_name COLLATE NOCASE'
        )->fetchAll(PDO::FETCH_COLUMN);

        $events = $statement->fetchAll();
        foreach ($events as &$event) {
            if ((int) $event['sensitive_field'] === 1 || Audit::isSensitiveField(is_string($event['field_name'] ?? null) ? $event['field_name'] : null)) {
                $event['old_value'] = null;
                $event['new_value'] = null;
                $event['field_name'] = null;
                $event['sensitive_field'] = 1;
            }
        }
        unset($event);

        return View::render('audit/index', [
            'events' => $events,
            'filters' => $filters,
            'users' => $users,
            'companies' => $companies,
            'tables' => $tables,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'actionLabels' => self::ACTION_LABELS,
            'sensitiveLabel' => self::SENSITIVE_LABEL,
            'filtered' => array_filter($filters, static fn ($value): bool => $value !== '') !== [],
        ]);
    }

    private static function positiveId(mixed $value): string
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/', $value) === 1 ? $value : '';
    }

    private static function tableName(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $value) === 1 ? $value : '';
    }

    private static function validDate(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return '';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : '';
    }

    private static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
    }
}