<?php

$isEdit = $instanceFormEditable ?? false;
$isInline = ($instanceFieldsLayout ?? 'page') === 'inline';
$instanceValues = $instanceFieldsValues ?? $instance;
$instanceFieldErrors = $instanceFieldErrors ?? $errors;
$statuses = ['ativo' => 'Ativo', 'inativo' => 'Inativo', 'manutencao' => 'Manutenção'];
$serverTypes = ['virtual' => 'Virtual', 'cloud' => 'Cloud', 'fisico' => 'Físico'];
$groups = [
    ['title' => 'Servidor', 'subtitle' => '', 'number' => '01'],
    ['title' => 'Acesso web', 'subtitle' => '', 'number' => '02'],
    ['title' => 'Acesso SSH', 'subtitle' => '', 'number' => '03'],
    ['title' => 'Documentos importados', 'subtitle' => 'Vínculo manual; nenhum dado será importado.', 'number' => '04'],
];
?>
<?php foreach ($groups as $groupIndex => $group): ?>
    <section class="<?= $isInline ? 'newsic-field-group form-wide' : 'panel form-section' ?>">
        <header class="<?= $isInline ? 'newsic-field-group-head' : 'panel-heading' ?>">
            <div>
                <?php if ($isInline): ?>
                    <h3><?= h($group['title']) ?></h3>
                <?php else: ?>
                    <h2><?= h($group['title']) ?></h2>
                <?php endif; ?>
                <p><?= h($group['subtitle']) ?></p>
            </div>
            <?php if (!$isInline): ?><span class="section-number"><?= h($group['number']) ?></span><?php endif; ?>
        </header>
        <div class="form-grid <?= $groupIndex === 0 ? 'newsic-server-grid' : ($groupIndex === 1 || $groupIndex === 2 ? 'newsic-access-grid' : 'newsic-documents-grid') ?>">
            <?php if ($groupIndex === 0): ?>
                <label class="form-field newsic-span-2" for="server_name"><span>Nome do servidor *</span>
                    <input class="form-input" id="server_name" name="server_name" maxlength="160" required value="<?= h($instanceValues['server_name'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['server_name'])): ?><small class="field-error"><?= h($instanceFieldErrors['server_name']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-1" for="server_type"><span>Tipo</span>
                    <select class="form-select" id="server_type" name="server_type"><option value="">Não informado</option>
                        <?php foreach ($serverTypes as $key => $label): ?><option value="<?= h($key) ?>" <?= ($instanceValues['server_type'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (isset($instanceFieldErrors['server_type'])): ?><small class="field-error"><?= h($instanceFieldErrors['server_type']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-1" for="internal_ip"><span>IP interno</span>
                    <input class="form-input" id="internal_ip" name="internal_ip" maxlength="45" value="<?= h($instanceValues['internal_ip'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['internal_ip'])): ?><small class="field-error"><?= h($instanceFieldErrors['internal_ip']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-2" for="external_ip"><span>IP ou link externo</span>
                    <input class="form-input" id="external_ip" name="external_ip" maxlength="500" value="<?= h($instanceValues['external_ip'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['external_ip'])): ?><small class="field-error"><?= h($instanceFieldErrors['external_ip']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-1" for="software_version"><span>Versão</span>
                    <input class="form-input" id="software_version" name="software_version" maxlength="120" value="<?= h($instanceValues['software_version'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['software_version'])): ?><small class="field-error"><?= h($instanceFieldErrors['software_version']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-1" for="status"><span>Status *</span>
                    <select class="form-select" id="status" name="status" required>
                        <?php foreach ($statuses as $key => $label): ?><option value="<?= h($key) ?>" <?= ($instanceValues['status'] ?? 'ativo') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (isset($instanceFieldErrors['status'])): ?><small class="field-error"><?= h($instanceFieldErrors['status']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-2" for="freemyip_link"><span>Link FreeMyIP</span>
                    <input class="form-input" id="freemyip_link" name="freemyip_link" maxlength="500" value="<?= h($instanceValues['freemyip_link'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['freemyip_link'])): ?><small class="field-error"><?= h($instanceFieldErrors['freemyip_link']) ?></small><?php endif; ?>
                </label>
                <label class="form-field newsic-span-2" for="documentation_path"><span>Caminho do arquivo</span>
                    <input class="form-input" id="documentation_path" name="documentation_path" maxlength="500" value="<?= h($instanceValues['documentation_path'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['documentation_path'])): ?><small class="field-error"><?= h($instanceFieldErrors['documentation_path']) ?></small><?php endif; ?>
                </label>
                <label class="form-field field-wide newsic-span-full" for="notes"><span>Observações</span>
                    <textarea class="form-input" id="notes" name="notes" rows="3" maxlength="2000"><?= h($instanceValues['notes'] ?? '') ?></textarea>
                    <?php if (isset($instanceFieldErrors['notes'])): ?><small class="field-error"><?= h($instanceFieldErrors['notes']) ?></small><?php endif; ?>
                </label>
            <?php elseif ($groupIndex === 1): ?>
                <label class="form-field" for="web_username"><span>Usuário web</span>
                    <input class="form-input" id="web_username" name="web_username" maxlength="160" value="<?= h($instanceValues['web_username'] ?? '') ?>">
                </label>
                <label class="form-field" for="web_port"><span>Porta web</span>
                    <input class="form-input" id="web_port" name="web_port" type="number" min="1" max="65535" value="<?= h($instanceValues['web_port'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['web_port'])): ?><small class="field-error"><?= h($instanceFieldErrors['web_port']) ?></small><?php endif; ?>
                </label>
                <div class="form-field">
                    <label for="web_password"><span>Senha web</span></label>
                    <input class="form-input" id="web_password" name="web_password" type="password" autocomplete="new-password" value="<?= !empty($instanceValues['has_web_password']) ? '********' : '' ?>">
                    <input type="hidden" name="web_password_changed" value="0">
                    <small class="field-help"><?= !empty($instanceValues['has_web_password']) ? 'A senha é carregada automaticamente para administradores; os demais usuários usam o controle de visualização quando autorizado.' : '' ?></small>
                    <?php if ($isEdit && !empty($instanceValues['has_web_password']) && (int) ($instanceValues['id'] ?? 0) > 0): ?>
                        <?php
                        $credentialTarget = 'newsic_web';
                        $credentialId = (int) $instanceValues['id'];
                        $credentialInputId = 'web_password';
                        require dirname(__DIR__) . '/partials/credential.php';
                        ?>
                    <?php endif; ?>
                    <?php if (isset($instanceFieldErrors['web_password'])): ?><small class="field-error"><?= h($instanceFieldErrors['web_password']) ?></small><?php endif; ?>
                </div>
            <?php elseif ($groupIndex === 2): ?>
                <label class="form-field" for="ssh_username"><span>Usuário SSH</span>
                    <input class="form-input" id="ssh_username" name="ssh_username" maxlength="160" value="<?= h($instanceValues['ssh_username'] ?? '') ?>">
                </label>
                <label class="form-field" for="ssh_port"><span>Porta SSH</span>
                    <input class="form-input" id="ssh_port" name="ssh_port" type="number" min="1" max="65535" value="<?= h($instanceValues['ssh_port'] ?? '') ?>">
                    <?php if (isset($instanceFieldErrors['ssh_port'])): ?><small class="field-error"><?= h($instanceFieldErrors['ssh_port']) ?></small><?php endif; ?>
                </label>
                <div class="form-field">
                    <label for="ssh_password"><span>Senha SSH</span></label>
                    <input class="form-input" id="ssh_password" name="ssh_password" type="password" autocomplete="new-password" value="<?= !empty($instanceValues['has_ssh_password']) ? '********' : '' ?>">
                    <input type="hidden" name="ssh_password_changed" value="0">
                    <small class="field-help"><?= !empty($instanceValues['has_ssh_password']) ? 'A senha é carregada automaticamente para administradores; os demais usuários usam o controle de visualização quando autorizado.' : '' ?></small>
                    <?php if ($isEdit && !empty($instanceValues['has_ssh_password']) && (int) ($instanceValues['id'] ?? 0) > 0): ?>
                        <?php
                        $credentialTarget = 'newsic_ssh';
                        $credentialId = (int) $instanceValues['id'];
                        $credentialInputId = 'ssh_password';
                        require dirname(__DIR__) . '/partials/credential.php';
                        ?>
                    <?php endif; ?>
                    <?php if (isset($instanceFieldErrors['ssh_password'])): ?><small class="field-error"><?= h($instanceFieldErrors['ssh_password']) ?></small><?php endif; ?>
                </div>
            <?php else: ?>
                <label class="form-field field-wide" for="source_document_id"><span></span>
                    <select class="form-select" id="source_document_id" name="source_document_id">
                        <option value="">Sem vínculo</option>
                        <?php foreach ($documents as $document): ?>
                            <option value="<?= h($document['id']) ?>" <?= (string) ($instanceValues['source_document_id'] ?? '') === (string) $document['id'] ? 'selected' : '' ?>>
                                #<?= h($document['id']) ?> · <?= h($document['original_filename']) ?><?= $document['company_id'] === null ? ' · sem empresa' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($instanceFieldErrors['source_document_id'])): ?><small class="field-error"><?= h($instanceFieldErrors['source_document_id']) ?></small><?php endif; ?>
                </label>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>
