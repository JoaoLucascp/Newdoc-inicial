<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use NewDoc\Application;
use NewDoc\Database;
use NewDoc\MigrationRunner;
use NewDoc\BackupScheduler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Falha na interface de backup: ' . $message);
    }
};

$workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newdoc-backup-ui-' . bin2hex(random_bytes(6));
$backupDirectory = $workspace . DIRECTORY_SEPARATOR . 'backups';
if (!mkdir($workspace, 0700, true) || !mkdir($backupDirectory, 0700, true)) {
    throw new RuntimeException('Não foi possível preparar o teste de backup da interface.');
}
$databasePath = $workspace . DIRECTORY_SEPARATOR . 'test.sqlite';
$previousEnv = [
    'DB_PATH' => getenv('DB_PATH'),
    'BACKUP_PATH' => getenv('BACKUP_PATH'),
    'CREDENTIALS_KEY' => getenv('CREDENTIALS_KEY'),
];
$previousSession = $_SESSION ?? [];
$previousServer = $_SERVER;
$previousPost = $_POST;
$previousGet = $_GET;

try {
    putenv('DB_PATH=' . $databasePath);
    putenv('BACKUP_PATH=' . $backupDirectory);
    putenv('CREDENTIALS_KEY=' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    Database::resetConnection();
    $pdo = Database::connection();
    MigrationRunner::migrate($pdo);

    $insertUser = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role, active, created_at, updated_at)
         VALUES (:name, :email, :hash, :role, 1, :created, :updated)'
    );
    $now = date('Y-m-d H:i:s');
    foreach ([
        ['Admin Backup', 'admin-backup@test.local', 'admin'],
        ['Técnico Backup', 'tech-backup@test.local', 'technician'],
    ] as [$name, $email, $role]) {
        $insertUser->execute([
            'name' => $name,
            'email' => $email,
            'hash' => password_hash('Teste123', PASSWORD_DEFAULT),
            'role' => $role,
            'created' => $now,
            'updated' => $now,
        ]);
    }
    $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchColumn();
    $techId = (int) $pdo->query("SELECT id FROM users WHERE role = 'technician'")->fetchColumn();
    $app = new Application($pdo);
    $csrf = bin2hex(random_bytes(32));

    $request = static function (string $method, string $uri, array $post = []) use ($app, $csrf): \NewDoc\Response {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_POST = $post;
        $_GET = [];
        $_SESSION['_csrf'] = $csrf;
        return $app->handle();
    };

    $_SESSION = ['user' => ['id' => $techId, 'name' => 'Técnico Backup', 'role' => 'technician'], '_csrf' => $csrf];
    $techSettings = $request('GET', '/configuracoes');
    $assert($techSettings->status === 200 && !str_contains($techSettings->body, 'href="/configuracoes/backup"'), 'perfil não-admin não vê acesso ao backup');
    $assert($request('GET', '/configuracoes/backup')->status === 403, 'perfil não-admin não abre a página de backup');
    $assert($request('POST', '/configuracoes/backup/agora', ['_csrf' => $csrf])->status === 403, 'perfil não-admin não executa backup');

    $_SESSION = ['user' => ['id' => $adminId, 'name' => 'Admin Backup', 'role' => 'admin'], '_csrf' => $csrf];
    $settingsPage = $request('GET', '/configuracoes');
    $assert($settingsPage->status === 200 && str_contains($settingsPage->body, 'href="/configuracoes/backup">Backup</a>'), 'configurações exibem somente o botão Backup');
    $assert(!str_contains($settingsPage->body, 'Backup do Sistema') && !str_contains($settingsPage->body, 'Fazer backup agora'), 'configurações não exibem operações de backup');

    $pt = BackupScheduler::parseTaskDetails("Hora de Início: 03:45:00\nAgendar Tipo: Semanal\nDias: SEG,TER,QUA");
    $en = BackupScheduler::parseTaskDetails("Start Time: 3:45:00 AM\nSchedule Type: Weekly\nDays: MON,TUE,WED");
    $assert($pt['time'] === '03:45' && $pt['frequency'] === 'weekly' && $pt['days'] === ['MON','TUE','WED'], 'parser do schtasks normaliza pt-BR');
    $assert($en['time'] === '03:45' && $en['frequency'] === 'weekly' && $en['days'] === ['MON','TUE','WED'], 'parser do schtasks normaliza en-US');
    $pm = BackupScheduler::parseTaskDetails("Start Time: 3:45:00 PM\nSchedule Type: Weekly\nDays: MON,TUE\nStatus: Ready");
    $assert($pm['time'] === '15:45' && $pm['enabled'] === true && $pm['status'] === 'ready', 'parser converte AM/PM e reconhece estado em inglês');
    $ptStatus = BackupScheduler::parseTaskDetails("Hora de Início: 15:45\nAgendar Tipo: Diário\nStatus: Pronto");
    $assert($ptStatus['time'] === '15:45' && $ptStatus['frequency'] === 'daily' && $ptStatus['enabled'] === true, 'parser reconhece estado e agenda em português');
    $diario = BackupScheduler::parseTaskDetails("Agendar Tipo: Diário");
    $assert($diario['frequency'] === 'daily', 'normalização de frequência pt-BR não depende do locale do Windows/PHP');
    $xml = BackupScheduler::parseTaskDetails('<StartBoundary>2026-12-14T03:45:00</StartBoundary><ScheduleByWeek/><Monday/><Wednesday/>');
    $assert($xml['time'] === '03:45' && $xml['frequency'] === 'weekly' && $xml['days'] === ['MON','WED'], 'parser XML confirma horário e dias independentes do idioma');

    BackupScheduler::setExecutorForTests(static function (string $command, array $arguments): array {
        if (($arguments[0] ?? '') === '/Query') {
            // O XML real do Windows pode omitir <Enabled>; nesse caso o padrão é habilitado.
            return ['output' => ['<Task><Triggers><CalendarTrigger><StartBoundary>2026-12-14T03:45:00</StartBoundary><ScheduleByDay><DaysInterval>1</DaysInterval></ScheduleByDay></CalendarTrigger></Triggers><Settings></Settings></Task>'], 'code' => 0];
        }
        return ['output' => [], 'code' => 0];
    });
    $defaultEnabled = BackupScheduler::apply([
        'enabled' => 1,
        'frequency' => 'daily',
        'run_time' => '03:45',
    ]);
    $assert($defaultEnabled['success'] === true, 'XML sem elemento Enabled usa o padrão habilitado do Task Scheduler');
    BackupScheduler::setExecutorForTests(null);

    $backupPage = $request('GET', '/configuracoes/backup');
    $assert($backupPage->status === 200 && str_contains($backupPage->body, 'data-backup-modal-open'), 'administrador abre página dedicada e modal');
    $assert(!str_contains($backupPage->body, '<h2>Restauração de backup</h2>')
        && !str_contains($backupPage->body, 'backup-restore-panel')
        && !str_contains($backupPage->body, 'data-restore-select'), 'restauração não possui mais card ou seletor separado');
    $assert(str_contains($backupPage->body, 'name="backup_path"'), 'pasta de destino pode ser configurada');
    $assert(str_contains($backupPage->body, 'backup-combined-grid') && str_contains($backupPage->body, 'Backup manual') && str_contains($backupPage->body, 'Backup automático') && str_contains($backupPage->body, '>Salvar</button>'), 'destino, backup manual e automático compartilham um card em duas colunas');
    $assert(substr_count($backupPage->body, 'class="panel') >= 2 && strpos($backupPage->body, 'Backups disponíveis') > strpos($backupPage->body, 'Definição do backup'), 'card de backups permanece abaixo do card unificado');
    $assert(str_contains($backupPage->body, 'data-backup-dialog'), 'programação automática usa modal');
    $assert(str_contains($backupPage->body, '← Voltar para configurações'), 'link de retorno usa o padrão das demais telas');
    $assert(!str_contains($backupPage->body, 'ADMINISTRAÇÃO DO SISTEMA')
        && !str_contains($backupPage->body, 'Pasta local de backup')
        && !str_contains($backupPage->body, 'Use caminho absoluto.'), 'textos redundantes foram removidos');
    $assert(str_contains($backupPage->body, '>Executar</button>') && str_contains($backupPage->body, '>Programar</button>'), 'botões manual e automático usam os rótulos padronizados');
    $assert(!str_contains($backupPage->body, 'Executar backup agora') && !str_contains($backupPage->body, 'Cria e verifica um snapshot SQLite e copia os documentos criptografados associados.</p>') && !str_contains($backupPage->body, 'Programe a execução recorrente no servidor.</p>') && !str_contains($backupPage->body, '<h2>Destino dos arquivos</h2>'), 'descrições foram removidas do corpo dos blocos');
    $assert(str_contains($backupPage->body, '<h2>Definição do backup</h2>') && str_contains($backupPage->body, 'backup-destination-help') && str_contains($backupPage->body, 'Escolha uma pasta existente em disco local no servidor. O banco de dados permanece no local atual.'), 'título e tooltip do diretório estão no novo card');
    $assert(str_contains($backupPage->body, 'Cria e verifica um snapshot SQLite e copia os documentos criptografados associados.') && str_contains($backupPage->body, 'Programe a execução recorrente no servidor.'), 'descrições dos backups estão nos tooltips');
    $assert(str_contains($backupPage->body, 'data-tooltip=') && str_contains($backupPage->body, 'aria-describedby="backup-manual-help"') && str_contains($backupPage->body, 'aria-describedby="backup-automatic-help"') && str_contains($backupPage->body, 'CREDENTIALS_KEY') && str_contains($backupPage->body, 'schtasks.exe /Change /TN')
        && str_contains($backupPage->body, 'Agendador do Windows executa o PHP CLI'), 'avisos estão disponíveis em tooltips acessíveis');
    $assert(!str_contains($backupPage->body, 'Comando para registrar') && !str_contains($backupPage->body, '/SC WEEKLY'), 'interface não exibe comandos para execução manual');

    $badCsrf = $request('POST', '/configuracoes/backup/pasta', ['_csrf' => 'invalido', 'backup_path' => $backupDirectory]);
    $assert($badCsrf->status === 419, 'CSRF inválido impede alterar a pasta');
    $invalidPath = $request('POST', '/configuracoes/backup/pasta', ['_csrf' => $csrf, 'backup_path' => '\\\\servidor\\compartilhamento']);
    $assert($invalidPath->status === 303, 'caminho de rede é rejeitado sem interromper a aplicação');
    $assert($pdo->query('SELECT backup_path FROM system_backup_settings WHERE id = 1')->fetchColumn() === null, 'caminho inválido não é persistido');

    $savePath = $request('POST', '/configuracoes/backup/pasta', ['_csrf' => $csrf, 'backup_path' => $backupDirectory]);
    $assert($savePath->status === 303, 'pasta local válida é salva');
    $storedPath = $pdo->query('SELECT backup_path FROM system_backup_settings WHERE id = 1')->fetchColumn();
    $assert($storedPath === realpath($backupDirectory), 'caminho local validado é persistido em formato canônico');
    $auditPath = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backup_settings' AND field_name = 'backup_path'")->fetchColumn();
    $assert((int) $auditPath === 1, 'alteração do destino é registrada sem gravar valores do caminho');

    $badManualCsrf = $request('POST', '/configuracoes/backup/agora', ['_csrf' => 'invalido']);
    $assert($badManualCsrf->status === 419, 'CSRF inválido impede a execução manual');
    $manual = $request('POST', '/configuracoes/backup/agora', ['_csrf' => $csrf]);
    $assert($manual->status === 303, 'backup manual termina com redirecionamento');
    $backupFiles = glob($backupDirectory . DIRECTORY_SEPARATOR . 'newdoc-*.sqlite') ?: [];
    $assert(count($backupFiles) === 1, 'execução manual cria um único arquivo SQLite');
    $filename = basename($backupFiles[0]);
    $assert(preg_match('/^newdoc-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.sqlite$/', $filename) === 1, 'arquivo usa nome validado');

    $_SESSION = ['user' => ['id' => $techId, 'name' => 'Técnico Backup', 'role' => 'technician'], '_csrf' => $csrf];
    $assert($request('GET', '/configuracoes/backup/baixar/' . $filename)->status === 403, 'perfil não-admin não baixa backups');
    $assert($request('POST', '/configuracoes/backup/excluir/' . $filename, ['_csrf' => $csrf, 'confirm_delete' => '1'])->status === 403, 'perfil não-admin não exclui backups');

    $_SESSION = ['user' => ['id' => $adminId, 'name' => 'Admin Backup', 'role' => 'admin'], '_csrf' => $csrf];
    $listed = $request('GET', '/configuracoes/backup');
    $assert(str_contains($listed->body, $filename), 'backup recente aparece na listagem');
    $assert(str_contains($listed->body, 'aria-label="Baixar backup') && str_contains($listed->body, 'aria-label="Excluir backup'), 'ações da lista têm ícones acessíveis');
    $canonicalBackupDirectory = (string) realpath($backupDirectory);
    $assert(str_contains($listed->body, 'data-restore-filename="' . $filename . '"')
        && str_contains($listed->body, 'data-restore-directory="' . htmlspecialchars($canonicalBackupDirectory, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"')
        && str_contains($listed->body, 'aria-label="Restaurar backup ' . $filename . '"')
        && str_contains($listed->body, 'title="Restaurar backup"'), 'ícone de restauração acessível está vinculado ao arquivo e à pasta configurada');
    $assert(preg_match('/<button class="icon-button" type="button"\\s+data-restore-open.*?>\\s*<svg\\b.*?<\\/svg>\\s*<\\/button>/s', $listed->body) === 1,
        'botão de restauração contém somente o ícone, sem texto visível');
    $assert(!str_contains($listed->body, '<h2>Restauração de backup</h2>')
        && !str_contains($listed->body, 'backup-restore-panel')
        && !str_contains($listed->body, 'data-restore-select'), 'card e seletor separados foram removidos da página');
    $assert(str_contains($listed->body, 'name="restore_path" value="' . htmlspecialchars($canonicalBackupDirectory, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"')
        && str_contains($listed->body, 'name="restore_filename"')
        && str_contains($listed->body, 'name="restore_confirmation"')
        && str_contains($listed->body, 'Digite RESTAURAR para confirmar'), 'modal envia arquivo, diretório configurado e confirmação explícita');
    $assert(!str_contains($listed->body, '>Baixar</a>') && !str_contains($listed->body, '>Excluir</button>'), 'ações não exibem rótulos textuais');
    $download = $request('GET', '/configuracoes/backup/baixar/' . $filename);
    $assert($download->status === 200 && $download->body === file_get_contents($backupFiles[0]), 'download entrega exatamente o arquivo SQLite');
    $assert(($download->headers['Content-Disposition'] ?? '') === 'attachment; filename="' . $filename . '"', 'download usa nome de arquivo seguro');

    $auditCreate = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backups' AND action = 'criacao' AND field_name = 'manual_backup'")->fetchColumn();
    $assert((int) $auditCreate === 1, 'execução manual é registrada na auditoria');
    $auditDownload = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backups' AND action = 'consulta' AND field_name = 'download'")->fetchColumn();
    $assert((int) $auditDownload === 1, 'download é registrado na auditoria');

    $badScheduleCsrf = $request('POST', '/configuracoes/backup/programacao', ['_csrf' => 'invalido']);
    $assert($badScheduleCsrf->status === 419, 'CSRF inválido impede salvar a programação');

    $schedulerCalls = [];
    $expectedTaskEnabled = true;
    BackupScheduler::setExecutorForTests(static function (string $command, array $arguments) use (&$schedulerCalls, &$expectedTaskEnabled): array {
        $schedulerCalls[] = $command;
        if (($arguments[0] ?? '') === '/Query') {
            return ['output' => ['<Task><Triggers><CalendarTrigger><StartBoundary>2026-12-14T03:45:00</StartBoundary><ScheduleByWeek><DaysOfWeek><Monday/><Wednesday/></DaysOfWeek></ScheduleByWeek></CalendarTrigger></Triggers><Settings><Enabled>' . ($expectedTaskEnabled ? 'true' : 'false') . '</Enabled></Settings></Task>'], 'code' => 0];
        }
        return ['output' => [], 'code' => 0];
    });
    $schedule = $request('POST', '/configuracoes/backup/programacao', [
        '_csrf' => $csrf, 'enabled' => '1', 'frequency' => 'weekly', 'days' => ['MON', 'WED'], 'run_time' => '03:45',
    ]);
    $assert($schedule->status === 303, 'programação semanal é salva');
    $stored = $pdo->query('SELECT enabled, frequency, days, run_time FROM system_backup_settings WHERE id = 1')->fetch();
    $assert((int) $stored['enabled'] === 1 && $stored['frequency'] === 'weekly'
        && $stored['days'] === 'MON,WED' && $stored['run_time'] === '03:45', 'preferências de programação persistem');
    $assert(count($schedulerCalls) === 2 && str_contains($schedulerCalls[0], 'schtasks.exe')
        && str_contains($schedulerCalls[0], 'NewDOC Backup') && str_contains($schedulerCalls[0], '/Create')
        && !str_contains($schedulerCalls[0], '/RU') && !str_contains($schedulerCalls[0], '/RL')
        && str_contains($schedulerCalls[0], '/ST'), 'backend registra tarefa no contexto do serviço web sem exigir SYSTEM ou elevação');
    $schedulePage = $request('GET', '/configuracoes/backup');
    $assert(str_contains($schedulePage->body, 'Backup automático ativado no servidor: execução semanal às 03:45.'), 'interface confirma ativação automática no servidor');
    $assert(str_contains($schedulePage->body, 'class="back-link" href="/configuracoes">← Voltar para configurações</a>')
        && !str_contains($schedulePage->body, 'title="Status:')
        && !str_contains($schedulePage->body, 'title="O backup não inclui'), 'link de retorno discreto e tooltips sem title nativo');
    $assert(!str_contains($schedulePage->body, 'Programação salva. Atualize a tarefa') && !str_contains($schedulePage->body, '/SC WEEKLY'), 'comandos não são expostos para cópia manual');

    $expectedTaskEnabled = false;

    $deleteWithoutConfirmation = $request('POST', '/configuracoes/backup/excluir/' . $filename, ['_csrf' => $csrf]);
    $assert($deleteWithoutConfirmation->status === 303 && is_file($backupFiles[0]), 'exclusão sem confirmação é recusada');
    $delete = $request('POST', '/configuracoes/backup/excluir/' . $filename, ['_csrf' => $csrf, 'confirm_delete' => '1']);
    $assert($delete->status === 303 && !is_file($backupFiles[0]), 'administrador exclui o backup após confirmação');
    $auditDelete = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backups' AND action = 'exclusao' AND field_name = 'delete'")->fetchColumn();
    $assert((int) $auditDelete === 1, 'exclusão é registrada na auditoria');

    $disabled = $request('POST', '/configuracoes/backup/programacao', [
        '_csrf' => $csrf, 'frequency' => 'daily', 'run_time' => '04:00',
    ]);
    $assert($disabled->status === 303 && (int) $pdo->query('SELECT enabled FROM system_backup_settings WHERE id = 1')->fetchColumn() === 0, 'programação pode ser desativada');
    $assert(str_contains($request('GET', '/configuracoes/backup')->body, 'Backup automático desativado no servidor.'), 'desativação é confirmada após consulta ao Windows');
    $assert(count($schedulerCalls) === 4 && str_contains($schedulerCalls[2], '/Change') && str_contains($schedulerCalls[2], '/DISABLE'), 'backend desativa a tarefa do Windows e confirma o estado');

    BackupScheduler::setExecutorForTests(static fn (): array => ['output' => ['Acesso negado'], 'code' => 5]);
    $failedActivation = $request('POST', '/configuracoes/backup/programacao', [
        '_csrf' => $csrf, 'enabled' => '1', 'frequency' => 'daily', 'run_time' => '05:00',
    ]);
    $assert($failedActivation->status === 303, 'falha do Agendador não interrompe a aplicação');
    $failurePage = $request('GET', '/configuracoes/backup');
    $assert(str_contains($failurePage->body, 'Não foi possível ativar automaticamente no servidor')
        && str_contains($failurePage->body, 'Acesso negado')
        && str_contains($failurePage->body, 'SYSTEM/HIGHEST'), 'falha por tarefa antiga privilegiada informa a remoção única como Administrador');
    $assert((int) $pdo->query('SELECT enabled FROM system_backup_settings WHERE id = 1')->fetchColumn() === 0, 'falha de ativação não marca tarefa inexistente como ativa');
    $schedulerAudit = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE table_name = 'system_backup_settings' AND field_name = 'scheduler_status'")->fetchColumn();
    $assert((int) $schedulerAudit === 3, 'sucesso e falha de integração são auditados sem dados sensíveis');
    BackupScheduler::setExecutorForTests(null);

    echo "OK: página de backup admin-only, pasta local, CSRF, backup manual, ícones acessíveis, download, exclusão confirmada, auditoria e modal de programação.
";
} finally {
    BackupScheduler::setExecutorForTests(null);
    $request = null;
    $app = null;
    $pdo = null;
    Database::resetConnection();
    gc_collect_cycles();
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
        if (is_file($item) || is_link($item)) {
            @unlink($item);
        } elseif (is_dir($item)) {
            foreach (glob($item . DIRECTORY_SEPARATOR . '*') ?: [] as $child) {
                if (is_file($child) || is_link($child)) {
                    @unlink($child);
                }
            }
            @rmdir($item);
        }
    }
    @rmdir($backupDirectory);
    @rmdir($workspace);
    foreach ($previousEnv as $key => $value) {
        if ($value === false) putenv($key);
        else putenv($key . '=' . $value);
    }
    $_SESSION = $previousSession;
    $_SERVER = $previousServer;
    $_POST = $previousPost;
    $_GET = $previousGet;
}
