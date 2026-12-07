<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Auth;
use NewDoc\Flash;
use NewDoc\PasswordPolicy;
use NewDoc\Response;
use NewDoc\View;
use PDO;

final class AccountController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function form(): Response
    {
        return View::render('account/password', ['errors' => [], 'forced' => Auth::mustChangePassword()]);
    }

    public function update(): Response
    {
        $id = (int) (Auth::user()['id'] ?? 0);
        $current = $this->raw('current_password');
        $password = $this->raw('password');
        $confirmation = $this->raw('password_confirmation');

        $statement = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id AND active = 1');
        $statement->execute(['id' => $id]);
        $hash = $statement->fetchColumn();

        $errors = [];
        if (!is_string($hash) || !password_verify($current, $hash)) {
            $errors[] = 'A senha atual não confere.';
        } elseif (!PasswordPolicy::isValid($password)) {
            $errors[] = 'A nova senha deve ter entre 6 e 12 caracteres, sem espaços no início ou no fim.';
        } elseif (!hash_equals($password, $confirmation)) {
            $errors[] = 'A confirmação da senha não confere.';
        } elseif (hash_equals($current, $password)) {
            $errors[] = 'A nova senha deve ser diferente da atual.';
        }
        if ($errors !== []) {
            return View::render('account/password', ['errors' => $errors, 'forced' => Auth::mustChangePassword()], 422);
        }

        $update = $this->pdo->prepare(
            'UPDATE users SET password_hash = :hash, must_change_password = 0, updated_at = :now WHERE id = :id'
        );
        $update->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'now' => date('Y-m-d H:i:s'), 'id' => $id]);
        Audit::record($this->pdo, 'alteracao', 'users', $id, 'password', null, true);
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $_SESSION['user']['must_change_password'] = false;
        }
        Flash::success('Senha alterada com sucesso.');

        return Response::redirect('/');
    }

    private function raw(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
