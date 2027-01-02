<?php

use NewDoc\Permissions;

/** Requer: $matrix, $presets, $revealChecked (bool), $mustChangeChecked (bool). */
?>
<section class="panel form-section" data-permission-matrix data-presets="<?= h(json_encode($presets, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
    <div class="panel-heading">
        <div>
            <h2>Permissões de acesso</h2>
            <p>Escolher o perfil aplica uma predefinição. Depois, marque ou desmarque o que precisar antes de salvar.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="data-table um-perm-table">
            <thead>
                <tr>
                    <th>Módulo</th>
                    <?php foreach (Permissions::ACTIONS as $actionLabel): ?><th class="um-perm-col"><?= h($actionLabel) ?></th><?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach (Permissions::MODULES as $module => $moduleLabel): ?>
                <tr>
                    <td><strong class="um-perm-module"><?= h($moduleLabel) ?></strong></td>
                    <?php foreach (Permissions::ACTIONS as $action => $actionLabel): ?>
                        <td class="um-perm-col">
                            <?php if (in_array($action, Permissions::actionsFor($module), true)): ?>
                                <label class="um-check">
                                    <input type="checkbox" name="perm[<?= h($module) ?>][<?= h($action) ?>]" value="1"
                                           data-module="<?= h($module) ?>" data-action="<?= h($action) ?>"
                                           <?= !empty($matrix[$module][$action]) ? 'checked' : '' ?>>
                                    <span class="sr-only"><?= h($actionLabel . ' - ' . $moduleLabel) ?></span>
                                </label>
                            <?php else: ?>
                                <span class="um-perm-na" aria-hidden="true">—</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="um-perm-note">Adicionar, editar ou excluir exige Visualizar, que é marcado automaticamente. Newvoz ainda não tem telas: a permissão fica salva para quando o módulo existir.</p>
</section>
<section class="panel form-section">
    <div class="panel-heading"><div><h2>Segurança da conta</h2><p>Controles adicionais para este usuário.</p></div></div>
    <div class="um-options">
        <label class="um-option">
            <input type="checkbox" name="can_reveal_secrets" value="1" data-reveal-secrets <?= $revealChecked ? 'checked' : '' ?>>
            <span><strong>Pode visualizar senhas e credenciais sensíveis</strong>
                <small>Para não administradores, libera a consulta auditada de credenciais Newsic e Newbot. Administradores sempre visualizam automaticamente, independentemente desta opção.</small></span>
        </label>
        <label class="um-option">
            <input type="checkbox" name="must_change_password" value="1" <?= $mustChangeChecked ? 'checked' : '' ?>>
            <span><strong>Exigir alteração de senha no próximo login</strong>
                <small>O usuário será levado à tela de nova senha antes de acessar o sistema.</small></span>
        </label>
    </div>
</section>
