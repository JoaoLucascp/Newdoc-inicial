<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use PDO;

/** Lista as máquinas autorizadas a usar o helper do Windows e permite revogar o acesso. */
final class DeviceController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        $devices = $this->pdo->query(
            'SELECT d.id, d.name, d.created_at, d.last_used_at, d.revoked_at,
                    u.name AS user_name, u.email
             FROM device_tokens d
             JOIN users u ON u.id = d.user_id
             ORDER BY (d.revoked_at IS NULL) DESC, d.last_used_at DESC, d.id DESC'
        )->fetchAll();

        return View::render('devices/index', ['devices' => $devices]);
    }

    public function revoke(int $id): Response
    {
        $statement = $this->pdo->prepare('SELECT id, revoked_at FROM device_tokens WHERE id = :id');
        $statement->execute(['id' => $id]);
        $device = $statement->fetch();
        if ($device === false) {
            return View::render('errors/404', [], 404);
        }
        if ($device['revoked_at'] === null) {
            $this->pdo->prepare('UPDATE device_tokens SET revoked_at = :now WHERE id = :id')
                ->execute(['now' => date('Y-m-d H:i:s'), 'id' => $id]);
            Audit::record($this->pdo, 'alteracao', 'device_tokens', $id, 'revoked', null);
            Flash::success('Dispositivo revogado. O próximo uso do helper naquela máquina exigirá login.');
        } else {
            Flash::success('Este dispositivo já estava revogado.');
        }

        return Response::redirect('/configuracoes/dispositivos');
    }
}
