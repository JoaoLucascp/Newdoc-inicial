<?php

use NewDoc\Csrf;

$title = 'Dispositivos autorizados';
$active = 'settings';
?>
<div class="page-heading">
    <div>
        <a class="back-link" href="/configuracoes">← Voltar às configurações</a>
        <span class="eyebrow">HELPER LOCAL</span>
        <h1>Dispositivos autorizados</h1>
        <p class="page-subtitle">Máquinas com o helper autorizado a abrir Excel e Word. Revogar exige novo login naquela máquina.</p>
    </div>
</div>
<div class="notice notice-info">
    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
    <span><strong>Como funciona:</strong> o helper não fica em execução contínua. Ele roda a cada clique; a revogação vale a partir do próximo uso.</span>
</div>
<section class="panel">
    <div class="panel-heading"><div><h2>Máquinas</h2><p>O servidor não vê processos, apenas qual máquina usou o helper e quando.</p></div></div>
    <?php if ($devices === []): ?>
        <div class="empty-state compact-empty"><span class="empty-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg></span>
            <strong>Nenhum dispositivo autorizado</strong><p>Nenhuma máquina usou o helper até agora.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Máquina</th><th>Usuário</th><th>Criado em</th><th>Último uso</th><th>Situação</th><th>Ação</th></tr></thead>
            <tbody>
            <?php foreach ($devices as $device): ?>
                <tr>
                    <td><strong><?= h($device['name']) ?></strong></td>
                    <td><?= h($device['user_name']) ?><br><small><?= h($device['email']) ?></small></td>
                    <td><?= h(date('d/m/Y H:i', strtotime((string) $device['created_at']))) ?></td>
                    <td><?= $device['last_used_at'] ? h(date('d/m/Y H:i', strtotime((string) $device['last_used_at']))) : '—' ?></td>
                    <td><?php if ($device['revoked_at']): ?><span class="status-badge status-inativo"><span></span>Revogado</span><?php else: ?><span class="status-badge status-ativo"><span></span>Ativo</span><?php endif; ?></td>
                    <td><?php if (!$device['revoked_at']): ?>
                        <form action="/configuracoes/dispositivos/<?= h($device['id']) ?>/revogar" method="post" class="inline-status-form">
                            <input type="hidden" name="_csrf" value="<?= h(Csrf::token()) ?>">
                            <button class="button button-danger" type="submit" aria-label="Revogar acesso da máquina <?= h($device['name']) ?>">Revogar</button>
                        </form>
                    <?php else: ?>—<?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
