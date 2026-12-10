<?php

declare(strict_types=1);

namespace NewDoc\Controllers;

use NewDoc\Audit;
use NewDoc\Flash;
use NewDoc\Response;
use NewDoc\View;
use PDO;

/** Lista as máquinas pareadas com o helper do Windows e permite removê-las (revogação). */
final class DeviceController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function index(): Response
    {
        $devices = $this->pdo->query(
            'SELECT d.id, d.name, d.created_at, d.last_used_at, u.name AS user_name, u.email
             FROM device_tokens d
             JOIN users u ON u.id = d.user_id
             ORDER BY d.last_used_at DESC, d.id DESC'
        )->fetchAll();

        return View::render('devices/index', ['devices' => $devices]);
    }

    public function revoke(int $id): Response
    {
        $delete = $this->pdo->prepare('DELETE FROM device_tokens WHERE id = :id');
        $delete->execute(['id' => $id]);
        if ($delete->rowCount() === 1) {
            Audit::record($this->pdo, 'exclusao', 'device_tokens', $id, 'revoked', null);
            Flash::success('Dispositivo removido. O próximo uso do helper naquela máquina exigirá novo login.');
        } else {
            Flash::success('Este dispositivo já havia sido removido.');
        }

        return Response::redirect('/configuracoes/dispositivos');
    }
}
