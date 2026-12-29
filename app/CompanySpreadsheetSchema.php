<?php

declare(strict_types=1);

namespace NewDoc;

final class CompanySpreadsheetSchema
{
    public const CLEAR_VALUE = '[[LIMPAR]]';

    public static function sheetDefinitions(): array
    {
        return [
            'company' => ['label' => 'Dados Empresa', 'module' => 'companies', 'kind' => 'company'],
            'newsic_instances' => ['label' => 'Newsic - Instâncias', 'module' => 'newsic', 'kind' => 'instance', 'service' => 'newsic'],
            'newsic_extensions' => ['label' => 'Newsic - Ramais', 'module' => 'newsic', 'kind' => 'child', 'service' => 'newsic', 'record_type' => 'extensions'],
            'newsic_trunks' => ['label' => 'Newsic - Troncos', 'module' => 'newsic', 'kind' => 'child', 'service' => 'newsic', 'record_type' => 'trunks'],
            'newsic_ura' => ['label' => 'Newsic - URA', 'module' => 'newsic', 'kind' => 'child', 'service' => 'newsic', 'record_type' => 'ura_options'],
            'newsic_routings' => ['label' => 'Newsic - Roteamentos', 'module' => 'newsic', 'kind' => 'child', 'service' => 'newsic', 'record_type' => 'routings'],
            'newsic_networks' => ['label' => 'Newsic - Redes', 'module' => 'newsic', 'kind' => 'child', 'service' => 'newsic', 'record_type' => 'networks'],
            'newbot_instances' => ['label' => 'Newbot - Instâncias', 'module' => 'newbot', 'kind' => 'instance', 'service' => 'newbot'],
            'newbot_channels' => ['label' => 'Newbot - Canais', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'channels'],
            'newbot_administrators' => ['label' => 'Newbot - Administradores', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'administrators'],
            'newbot_responsibles' => ['label' => 'Newbot - Responsáveis', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'responsibles'],
            'newbot_authentications' => ['label' => 'Newbot - Autenticações', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'authentications'],
            'newbot_integrations' => ['label' => 'Newbot - Integrações', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'integrations'],
            'newbot_attendants' => ['label' => 'Newbot - Atendentes', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'attendants'],
            'newbot_supervisors' => ['label' => 'Newbot - Supervisores', 'module' => 'newbot', 'kind' => 'child', 'service' => 'newbot', 'record_type' => 'supervisors'],
            'newvoz_lines' => ['label' => 'Newvoz - Linhas', 'module' => 'newvoz', 'kind' => 'newvoz'],
        ];
    }

    public static function sectionLabels(): array
    {
        $labels = [];
        foreach (self::sheetDefinitions() as $key => $definition) {
            $labels[$key] = $definition['label'];
        }

        return $labels;
    }

    public static function sectionModules(): array
    {
        $modules = [];
        foreach (self::sheetDefinitions() as $key => $definition) {
            $modules[$key] = $definition['module'];
        }

        return $modules;
    }

    public static function sectionFromSheetName(string $name): ?string
    {
        $section = array_search($name, self::sectionLabels(), true);

        return $section === false ? null : $section;
    }

    public static function fieldDefinitions(string $section): array
    {
        $definition = self::sheetDefinitions()[$section] ?? null;
        if (!is_array($definition)) {
            throw new \InvalidArgumentException('Aba de planilha desconhecida.');
        }

        return match ($definition['kind']) {
            'company' => self::companyFields(),
            'instance' => self::recordDefinitions($definition['service'])['instance']['fields'],
            'child' => self::recordDefinitions($definition['service'])[$definition['record_type']]['fields'],
            'newvoz' => self::newvozFields(),
            default => throw new \InvalidArgumentException('Tipo de aba desconhecido.'),
        };
    }

    /**
     * Mapeamento canônico: chave de banco/PHP => título PT-BR do modelo oficial.
     * O importador sempre converte o título português para a chave canônica antes
     * de validar ou persistir qualquer dado.
     */
    private static function fieldLabels(): array
    {
        return [
            'company' => [
                'name' => 'Razão social / Nome',
                'trade_name' => 'Nome fantasia',
                'cnpj' => 'CNPJ',
                'responsible_name' => 'Nome do responsável',
                'responsible_phone' => 'Telefone do responsável',
                'email' => 'E-mail',
                'address' => 'Endereço',
                'contract_start_date' => 'Início do contrato',
                'contract_end_date' => 'Fim do contrato',
                'contract_status' => 'Situação do contrato',
                'notes' => 'Observações',
            ],
            'newsic_instances' => [
                'server_name' => 'Nome do servidor',
                'internal_ip' => 'IP interno',
                'external_ip' => 'IP ou endereço externo',
                'web_port' => 'Porta web',
                'web_username' => 'Usuário web',
                'ssh_port' => 'Porta SSH',
                'ssh_username' => 'Usuário SSH',
                'server_type' => 'Tipo de servidor',
                'freemyip_link' => 'Link FreeMyIP',
                'software_version' => 'Versão do software',
                'documentation_path' => 'Caminho da documentação',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newsic_extensions' => [
                'extension_number' => 'Número do ramal',
                'ip_address' => 'Endereço IP',
                'user_name' => 'Nome de usuário',
                'department' => 'Departamento',
                'call_recording' => 'Gravação de chamadas',
                'permission_lof' => 'Permissão LOF',
                'permission_loc' => 'Permissão LOC',
                'permission_ddf' => 'Permissão DDF',
                'permission_ddc' => 'Permissão DDC',
                'permission_ddi' => 'Permissão DDI',
                'permission_srv' => 'Permissão SRV',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newsic_trunks' => [
                'pilot_number' => 'Número piloto',
                'trunk_type' => 'Tipo de tronco',
                'carrier' => 'Operadora',
                'receives_calls' => 'Recebe chamadas',
                'channel_quantity' => 'Quantidade de canais',
                'ddrs' => 'DDRs',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newsic_ura' => [
                'ura_type' => 'Tipo de URA',
                'option' => 'Opção',
                'schedule' => 'Horário / Programação',
                'recording' => 'Gravação',
                'destination' => 'Destino',
                'notes' => 'Observações',
            ],
            'newsic_routings' => [
                'number' => 'Número',
                'name' => 'Nome do roteamento',
                'forwarding' => 'Encaminhamento',
                'recording' => 'Gravação',
                'destination' => 'Destino',
                'notes' => 'Observações',
            ],
            'newsic_networks' => [
                'device_ip' => 'IP do dispositivo',
                'device_name' => 'Nome do dispositivo',
                'network_ip' => 'IP da rede',
                'network_type' => 'Tipo de rede',
                'subnet_mask' => 'Máscara de sub-rede',
                'dns' => 'DNS',
                'interface_ip' => 'IP da interface',
                'pabx_subnet_mask' => 'Máscara de sub-rede do PABX',
                'gateway' => 'Gateway',
                'proxy_ip' => 'IP do proxy',
                'proxy_port' => 'Porta do proxy',
                'proxy_type' => 'Tipo de proxy',
                'audio_ip' => 'IP de áudio',
                'audio_subnet_mask' => 'Máscara de sub-rede de áudio',
                'audio_gateway' => 'Gateway de áudio',
                'notes' => 'Observações',
            ],
            'newbot_instances' => [
                'instance_name' => 'Nome da instância',
                'instance_code' => 'Código da instância',
                'access_link' => 'Link de acesso',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newbot_channels' => [
                'external_id' => 'ID externo do canal',
                'channel_name' => 'Nome do canal',
                'activation_date' => 'Data de ativação',
                'activation_time' => 'Horário de ativação',
                'plan' => 'Plano',
                'quantity' => 'Quantidade',
                'link' => 'Link',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newbot_administrators' => [
                'login' => 'Login do administrador',
                'name' => 'Nome do administrador',
                'email' => 'E-mail do administrador',
                'supervisor_login' => 'Login do supervisor',
                'supervisor_email' => 'E-mail do supervisor',
                'notes' => 'Observações',
            ],
            'newbot_responsibles' => [
                'name' => 'Nome do responsável',
                'contact' => 'Contato',
                'email' => 'E-mail',
                'department' => 'Departamento',
                'notes' => 'Observações',
            ],
            'newbot_authentications' => [
                'platform' => 'Plataforma',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newbot_integrations' => [
                'name' => 'Nome da integração',
                'username' => 'Nome de usuário',
                'email' => 'E-mail',
                'link' => 'Link',
                'activation_date' => 'Data de ativação',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
            'newbot_attendants' => [
                'name' => 'Nome do atendente',
                'username' => 'Nome de usuário',
                'email' => 'E-mail',
                'department' => 'Departamento',
                'attendant_type' => 'Tipo de atendente',
                'notes' => 'Observações',
            ],
            'newbot_supervisors' => [
                'name' => 'Nome do supervisor',
                'login' => 'Login do supervisor',
                'email' => 'E-mail',
                'notes' => 'Observações',
            ],
            'newvoz_lines' => [
                'phone_number' => 'Número telefônico',
                'extension' => 'Ramal',
                'carrier' => 'Operadora',
                'plan' => 'Plano',
                'minute_limit' => 'Limite de minutos',
                'due_date' => 'Vencimento',
                'status' => 'Status',
                'notes' => 'Observações',
            ],
        ];
    }

    public static function columns(string $section): array
    {
        $definition = self::sheetDefinitions()[$section] ?? null;
        if (!is_array($definition)) {
            throw new \InvalidArgumentException('Aba de planilha desconhecida.');
        }

        $columns = match ($definition['kind']) {
            'company' => ['company_id' => 'ID da empresa'],
            'instance', 'child' => [
                'instance_ref' => 'Referência da instância',
                'record_id' => 'ID do registro',
            ],
            'newvoz' => ['record_id' => 'ID do registro'],
            default => [],
        };

        $labels = self::fieldLabels()[$section] ?? [];
        foreach (array_keys(self::fieldDefinitions($section)) as $field) {
            if (!isset($labels[$field])) {
                throw new \LogicException('Campo sem rótulo PT-BR no modelo oficial: ' . $section . '.' . $field);
            }
            $columns[$field] = $labels[$field];
        }

        if (count(array_unique(array_values($columns))) !== count($columns)) {
            throw new \LogicException('Existem títulos de coluna duplicados na aba ' . $definition['label'] . '.');
        }

        return $columns;
    }

    public static function headers(string $section): array
    {
        return array_values(self::columns($section));
    }

    public static function fieldMap(string $section): array
    {
        return array_flip(self::columns($section));
    }

    public static function fieldLabel(string $section, string $field): string
    {
        return self::columns($section)[$field] ?? $field;
    }

    public static function companyFields(): array
    {
        return [
            'name' => ['type' => 'text', 'max' => 200, 'required' => true, 'nullable' => false],
            'trade_name' => ['type' => 'text', 'max' => 200],
            'cnpj' => ['type' => 'text', 'max' => 30],
            'responsible_name' => ['type' => 'text', 'max' => 160],
            'responsible_phone' => ['type' => 'text', 'max' => 40],
            'email' => ['type' => 'email', 'max' => 254],
            'address' => ['type' => 'text', 'max' => 500],
            'contract_start_date' => ['type' => 'date'],
            'contract_end_date' => ['type' => 'date'],
            'contract_status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'inexistente'], 'default' => 'inexistente', 'nullable' => false],
            'notes' => ['type' => 'text', 'max' => 2000],
        ];
    }

    public static function recordDefinitions(string $section): array
    {
        if ($section === 'newsic') {
            return [
                'instance' => [
                    'table' => 'newsic_instances',
                    'foreign_key' => 'company_id',
                    'identity' => [],
                    'updated_by' => true,
                    'fields' => [
                        'server_name' => ['type' => 'text', 'max' => 160, 'min' => 2, 'required' => true, 'nullable' => false],
                        'internal_ip' => ['type' => 'ip', 'max' => 45],
                        'external_ip' => ['type' => 'ip_or_url', 'max' => 500],
                        'web_port' => ['type' => 'port'],
                        'web_username' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'ssh_port' => ['type' => 'port'],
                        'ssh_username' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'server_type' => ['type' => 'select', 'options' => ['virtual', 'cloud', 'fisico']],
                        'freemyip_link' => ['type' => 'text', 'max' => 500],
                        'software_version' => ['type' => 'text', 'max' => 120],
                        'documentation_path' => ['type' => 'text', 'max' => 500],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'manutencao'], 'default' => 'ativo', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'extensions' => [
                    'table' => 'newsic_extensions',
                    'foreign_key' => 'newsic_instance_id',
                    'identity' => ['extension_number'],
                    'updated_by' => false,
                    'fields' => [
                        'extension_number' => ['type' => 'text', 'max' => 40, 'required' => true, 'nullable' => false],
                        'ip_address' => ['type' => 'ip', 'max' => 45],
                        'user_name' => ['type' => 'text', 'max' => 160],
                        'department' => ['type' => 'text', 'max' => 160],
                        'call_recording' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_lof' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_loc' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_ddf' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_ddc' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_ddi' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'permission_srv' => ['type' => 'boolean', 'default' => 0, 'nullable' => false],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'manutencao'], 'default' => 'ativo', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'trunks' => [
                    'table' => 'newsic_trunks',
                    'foreign_key' => 'newsic_instance_id',
                    'identity' => ['pilot_number'],
                    'updated_by' => false,
                    'fields' => [
                        'pilot_number' => ['type' => 'text', 'max' => 80, 'required' => true, 'nullable' => false],
                        'trunk_type' => ['type' => 'select', 'options' => ['analogico', 'sip', 'sip_trunk', 'voip', 'outro']],
                        'carrier' => ['type' => 'text', 'max' => 160],
                        'receives_calls' => ['type' => 'select', 'options' => ['0', '1']],
                        'channel_quantity' => ['type' => 'integer', 'min' => 0],
                        'ddrs' => ['type' => 'text', 'max' => 2000],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'manutencao'], 'default' => 'ativo', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'ura_options' => [
                    'table' => 'newsic_ura_options',
                    'foreign_key' => 'newsic_instance_id',
                    'identity' => ['ura_type', 'option', 'schedule', 'destination'],
                    'updated_by' => false,
                    'fields' => [
                        'ura_type' => ['type' => 'text', 'max' => 120],
                        'option' => ['type' => 'text', 'max' => 40],
                        'schedule' => ['type' => 'text', 'max' => 200],
                        'recording' => ['type' => 'text', 'max' => 500],
                        'destination' => ['type' => 'text', 'max' => 500],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'routings' => [
                    'table' => 'newsic_routings',
                    'foreign_key' => 'newsic_instance_id',
                    'identity' => ['number', 'name', 'destination'],
                    'updated_by' => false,
                    'fields' => [
                        'number' => ['type' => 'text', 'max' => 80],
                        'name' => ['type' => 'text', 'max' => 160],
                        'forwarding' => ['type' => 'select', 'options' => ['sim', 'nao'], 'default' => 'nao'],
                        'recording' => ['type' => 'select', 'options' => ['sim', 'nao'], 'default' => 'nao'],
                        'destination' => ['type' => 'text', 'max' => 500],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'networks' => [
                    'table' => 'newsic_networks',
                    'foreign_key' => 'newsic_instance_id',
                    'identity' => ['device_ip', 'network_ip', 'interface_ip', 'gateway'],
                    'updated_by' => false,
                    'fields' => [
                        'device_ip' => ['type' => 'ip', 'max' => 45],
                        'device_name' => ['type' => 'text', 'max' => 160],
                        'network_ip' => ['type' => 'ip', 'max' => 45],
                        'network_type' => ['type' => 'text', 'max' => 120],
                        'subnet_mask' => ['type' => 'ip', 'max' => 45],
                        'dns' => ['type' => 'text', 'max' => 255],
                        'interface_ip' => ['type' => 'ip', 'max' => 45],
                        'pabx_subnet_mask' => ['type' => 'ip', 'max' => 45],
                        'gateway' => ['type' => 'ip', 'max' => 45],
                        'proxy_ip' => ['type' => 'ip', 'max' => 45],
                        'proxy_port' => ['type' => 'text', 'max' => 20],
                        'proxy_type' => ['type' => 'text', 'max' => 80],
                        'audio_ip' => ['type' => 'ip', 'max' => 45],
                        'audio_subnet_mask' => ['type' => 'ip', 'max' => 45],
                        'audio_gateway' => ['type' => 'ip', 'max' => 45],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
            ];
        }

        if ($section === 'newbot') {
            return [
                'instance' => [
                    'table' => 'newbot_instances',
                    'foreign_key' => 'company_id',
                    'identity' => [],
                    'updated_by' => true,
                    'fields' => [
                        'instance_name' => ['type' => 'text', 'max' => 160],
                        'instance_code' => ['type' => 'text', 'max' => 160],
                        'access_link' => ['type' => 'url', 'max' => 500],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'manutencao'], 'default' => 'ativo', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'channels' => [
                    'table' => 'newbot_channels',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['external_id', 'channel_name'],
                    'updated_by' => false,
                    'fields' => [
                        'external_id' => ['type' => 'text', 'max' => 160],
                        'channel_name' => ['type' => 'text', 'max' => 160],
                        'activation_date' => ['type' => 'date'],
                        'activation_time' => ['type' => 'time'],
                        'plan' => ['type' => 'text', 'max' => 160],
                        'quantity' => ['type' => 'integer', 'min' => 0],
                        'link' => ['type' => 'text', 'max' => 500],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'manutencao'], 'default' => 'ativo', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'administrators' => [
                    'table' => 'newbot_administrators',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['login'],
                    'updated_by' => false,
                    'fields' => [
                        'login' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'name' => ['type' => 'text', 'max' => 160],
                        'email' => ['type' => 'email', 'max' => 254],
                        // Campos históricos opcionais: permanecem no XLSX, embora não façam mais parte do formulário.
                        'supervisor_login' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'supervisor_email' => ['type' => 'email', 'max' => 254],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'responsibles' => [
                    'table' => 'newbot_responsibles',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['name', 'email', 'contact'],
                    'updated_by' => false,
                    'fields' => [
                        'name' => ['type' => 'text', 'max' => 160],
                        'contact' => ['type' => 'text', 'max' => 160],
                        'email' => ['type' => 'email', 'max' => 254],
                        'department' => ['type' => 'text', 'max' => 160],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'authentications' => [
                    'table' => 'newbot_authentications',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['platform'],
                    'updated_by' => false,
                    'fields' => [
                        'platform' => ['type' => 'select', 'options' => ['facebook', 'instagram', 'whatsapp', 'site', 'outro'], 'required' => true, 'nullable' => false],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'pendente'], 'default' => 'pendente', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'integrations' => [
                    'table' => 'newbot_integrations',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['name', 'username'],
                    'updated_by' => false,
                    'fields' => [
                        'name' => ['type' => 'text', 'max' => 160, 'required' => true, 'nullable' => false],
                        'username' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'email' => ['type' => 'email', 'max' => 254],
                        'link' => ['type' => 'text', 'max' => 500],
                        'activation_date' => ['type' => 'date'],
                        'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'pendente'], 'default' => 'pendente', 'nullable' => false],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'attendants' => [
                    'table' => 'newbot_attendants',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['username', 'email', 'name'],
                    'updated_by' => false,
                    'fields' => [
                        'name' => ['type' => 'text', 'max' => 160],
                        'username' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'email' => ['type' => 'email', 'max' => 254],
                        'department' => ['type' => 'text', 'max' => 160],
                        'attendant_type' => ['type' => 'text', 'max' => 120],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
                'supervisors' => [
                    'table' => 'newbot_supervisors',
                    'foreign_key' => 'newbot_instance_id',
                    'identity' => ['login', 'email', 'name'],
                    'updated_by' => false,
                    'fields' => [
                        'name' => ['type' => 'text', 'max' => 160],
                        'login' => ['type' => 'text', 'max' => 160, 'preserve' => true],
                        'email' => ['type' => 'email', 'max' => 254],
                        'notes' => ['type' => 'text', 'max' => 2000],
                    ],
                ],
            ];
        }

        throw new \InvalidArgumentException('Seção de serviços desconhecida.');
    }

    public static function newvozFields(): array
    {
        return [
            'phone_number' => ['type' => 'text', 'max' => 40, 'required' => true, 'nullable' => false],
            'extension' => ['type' => 'text', 'max' => 40],
            'carrier' => ['type' => 'text', 'max' => 120],
            'plan' => ['type' => 'text', 'max' => 160],
            'minute_limit' => ['type' => 'integer', 'min' => 0],
            'due_date' => ['type' => 'date'],
            'status' => ['type' => 'select', 'options' => ['ativo', 'inativo', 'cancelado'], 'default' => 'ativo', 'nullable' => false],
            'notes' => ['type' => 'text', 'max' => 2000],
        ];
    }


    public static function validationLists(string $section): array
    {
        $columns = self::columns($section);
        $validations = [];
        foreach (self::fieldDefinitions($section) as $field => $definition) {
            if (($definition['type'] ?? '') === 'select' && !empty($definition['options'])) {
                $validations[$columns[$field]] = $definition['options'];
            }
        }

        return $validations;
    }

    public static function dateColumns(string $section): array
    {
        $columns = self::columns($section);
        $result = [];
        foreach (self::fieldDefinitions($section) as $field => $definition) {
            if (($definition['type'] ?? '') === 'date') {
                $result[] = $columns[$field];
            }
        }

        return $result;
    }

    public static function numberColumns(string $section): array
    {
        $columns = self::columns($section);
        $result = [];
        foreach (['company_id', 'record_id'] as $metadataField) {
            if (isset($columns[$metadataField])) {
                $result[] = $columns[$metadataField];
            }
        }
        foreach (self::fieldDefinitions($section) as $field => $definition) {
            if (in_array($definition['type'] ?? '', ['integer', 'boolean'], true)) {
                $result[] = $columns[$field];
            }
        }

        return $result;
    }
}
