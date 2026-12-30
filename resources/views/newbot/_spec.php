<?php

$layout = [['channels'], ['administrators', 'supervisors'], ['responsibles', 'integrations'], ['attendants'], ['authentications']];
$tables = [
    'channels' => ['title' => 'Canais de Atendimento', 'singular' => 'canal', 'add' => 'Adicionar Canal', 'columns' => [
        ['name' => 'channel_name', 'label' => 'Canal'],
        ['name' => 'plan', 'label' => 'Plano'],
        ['name' => 'quantity', 'label' => 'Quantidade'],
        ['name' => 'status', 'label' => 'Status', 'kind' => 'status'],
        ['name' => 'activation_date', 'label' => 'Ativação', 'kind' => 'activation'],
    ]],
    'administrators' => ['title' => 'Administrador', 'singular' => 'administrador', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'name', 'label' => 'Nome'],
        ['name' => 'login', 'label' => 'Login'],
        ['name' => 'password', 'label' => 'Senha', 'kind' => 'secret'],
        ['name' => 'email', 'label' => 'E-mail'],
        ['name' => 'notes', 'label' => 'Observação'],
    ]],
    'supervisors' => ['title' => 'Supervisor', 'singular' => 'supervisor', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'name', 'label' => 'Nome'],
        ['name' => 'login', 'label' => 'Login'],
        ['name' => 'email', 'label' => 'E-mail'],
        ['name' => 'password', 'label' => 'Senha', 'kind' => 'secret'],
        ['name' => 'notes', 'label' => 'Observação'],
    ]],
    'responsibles' => ['title' => 'Responsável', 'singular' => 'responsável', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'name', 'label' => 'Nome'],
        ['name' => 'contact', 'label' => 'Contato'],
        ['name' => 'email', 'label' => 'E-mail'],
        ['name' => 'department', 'label' => 'Setor'],
        ['name' => 'notes', 'label' => 'Observação'],
    ]],
    'integrations' => ['title' => 'Integrações', 'singular' => 'integração', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'name', 'label' => 'Nome'],
        ['name' => 'username', 'label' => 'Usuário'],
        ['name' => 'password', 'label' => 'Senha', 'kind' => 'secret'],
        ['name' => 'email', 'label' => 'E-mail'],
        ['name' => 'status', 'label' => 'Status', 'kind' => 'status'],
    ]],
    'attendants' => ['title' => 'Atendente', 'singular' => 'atendente', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'name', 'label' => 'Nome'],
        ['name' => 'username', 'label' => 'Usuário'],
        ['name' => 'password', 'label' => 'Senha', 'kind' => 'secret'],
        ['name' => 'email', 'label' => 'E-mail'],
        ['name' => 'department', 'label' => 'Departamento'],
        ['name' => 'attendant_type', 'label' => 'Tipo'],
        ['name' => 'notes', 'label' => 'Observações'],
    ]],
    'authentications' => ['title' => 'Autenticações', 'singular' => 'autenticação', 'add' => 'Adicionar', 'columns' => [
        ['name' => 'platform', 'label' => 'Plataforma', 'kind' => 'platform'],
        ['name' => 'status', 'label' => 'Status', 'kind' => 'status'],
        ['name' => 'notes', 'label' => 'Observações'],
    ]],
];
$svg = static fn (string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$iconPlus = $svg('<path d="M12 5v14M5 12h14"/>');
$iconEdit = $svg('<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>');
$iconTrash = $svg('<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/>');
$iconSave = $svg('<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><path d="M17 21v-8H7v8M7 3v5h8"/>');
$iconDb = $svg('<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>');
$iconExternal = $svg('<path d="M14 4h6v6"/><path d="M20 4l-9 9"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>');
$iconHeadset = $svg('<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="3" y="14" width="4" height="6" rx="1"/><rect x="17" y="14" width="4" height="6" rx="1"/>');
$iconUsers = $svg('<circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1"/><circle cx="17" cy="9" r="2.5"/><path d="M17 14a5 5 0 0 1 4 5v1"/>');
$iconUser = $svg('<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a8 8 0 0 1 16 0v1"/>');
$iconLink = $svg('<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>');
$iconKey = $svg('<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>');
$titleIcons = [
    'channels' => $iconHeadset, 'administrators' => $iconUsers, 'supervisors' => $iconUsers,
    'responsibles' => $iconUser, 'integrations' => $iconLink, 'attendants' => $iconHeadset, 'authentications' => $iconKey,
];
$cell = static function (array $record, array $column) use ($statusLabels): string {
    $values = $record['values'];
    $kind = $column['kind'] ?? 'text';
    $name = $column['name'];
    if ($kind === 'secret') {
        return !empty($record['secret_fields'][$name]) ? '••••••••' : '—';
    }
    if ($kind === 'status') {
        $status = (string) ($values['status'] ?? '');
        if ($status === '') {
            return '—';
        }

        return '<span class="nbi-status nbi-status-' . h($status) . '"><i></i>' . h($statusLabels[$status] ?? $status) . '</span>';
    }
    if ($kind === 'activation') {
        $date = (string) ($values['activation_date'] ?? '');
        if ($date === '') {
            return '—';
        }
        $time = (string) ($values['activation_time'] ?? '');
        $stamp = strtotime($date);
        $text = $stamp === false ? $date : date('d/m/Y', $stamp);

        return h($time !== '' ? $text . ' ' . substr($time, 0, 5) : $text);
    }
    $value = $values[$name] ?? '';
    if ($value === null || $value === '') {
        return '—';
    }
    if ($kind === 'platform') {
        return h(ucfirst((string) $value));
    }

    return h((string) $value);
};
