<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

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
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        if (!Auth::can('audit', 'view')) {
            return View::render('errors/403', [], 403);
        }

        $query = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 200)) : '';
        $terms = array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_TERMS);

        $where = [];
        $parameters = [];
        foreach ($terms as $index => $term) {
            $term = mb_substr($term, 0, 60);
            $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $folded = self::fold($term);
            $like = static fn (string $expression, string $name): string => $expression . ' LIKE :' . $name . self::ESCAPE;

            $options = [
                $like('u.name', "t{$index}_user"),
                $like("a.table_name || COALESCE(' #' || NULLIF(a.record_id, 0), '')", "t{$index}_record"),
                '(a.sensitive_field = 0 AND ' . $like('a.field_name', "t{$index}_field") . ')',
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
        $statement = $this->pdo->prepare(
            'SELECT a.id, a.action, a.table_name, a.record_id, a.field_name,
                    a.sensitive_field, a.ip_address, a.created_at, u.name AS user_name,
                    c.id AS company_id, c.name AS company_name'
            . $from . $whereSql . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        return View::render('audit/index', [
            'events' => $statement->fetchAll(),
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'actionLabels' => self::ACTION_LABELS,
            'sensitiveLabel' => self::SENSITIVE_LABEL,
        ]);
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