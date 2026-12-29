<?php

declare(strict_types=1);

namespace NewDoc;

final class CompanySpreadsheetSchema
{
    public const CLEAR_VALUE = '[[LIMPAR]]';

    public static function sectionLabels(): array
    {
        return [
            'company' => 'Informações cadastrais',
            'newsic' => 'Newsic',
            'newbot' => 'Newbot',
            'newvoz' => 'Newvoz',
        ];
    }

    public static function sectionModules(): array
    {
        return [
            'company' => 'companies',
            'newsic' => 'newsic',
            'newbot' => 'newbot',
            'newvoz' => 'newvoz',
        ];
    }

    public static function sectionFromSheetName(string $name): ?string
    {
        $section = array_search($name, self::sectionLabels(), true);

        return $section === false ? null : $section;
    }

    public static function headers(string $section): array
    {
        if ($section === 'company') {
            return array_merge(['company_id'], array_keys(self::companyFields()));
        }
        if ($section === 'newvoz') {
            return array_merge(['record_id'], array_keys(self::newvozFields()));
        }
        if (!in_array($section, ['newsic', 'newbot'], true)) {
            throw new \InvalidArgumentException('Seção de planilha desconhecida.');
        }

        $headers = ['record_type', 'instance_ref', 'record_id'];
        foreach (self::recordDefinitions($section) as $definition) {
            foreach (array_keys($definition['fields']) as $field) {
                if (!in_array($field, $headers, true)) {
                    $headers[] = $field;
                }
            }
        }

        return $headers;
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
        return match ($section) {
            'company' => ['contract_status' => ['ativo', 'inativo', 'inexistente']],
            'newsic' => [
                'record_type' => array_keys(self::recordDefinitions('newsic')),
                'status' => ['ativo', 'inativo', 'manutencao'],
                'server_type' => ['virtual', 'cloud', 'fisico'],
                'trunk_type' => ['analogico', 'sip', 'sip_trunk', 'voip', 'outro'],
                'receives_calls' => ['0', '1'],
                'forwarding' => ['sim', 'nao'],
            ],
            'newbot' => [
                'record_type' => array_keys(self::recordDefinitions('newbot')),
                'status' => ['ativo', 'inativo', 'manutencao', 'pendente'],
                'platform' => ['facebook', 'instagram', 'whatsapp', 'site', 'outro'],
            ],
            'newvoz' => ['status' => ['ativo', 'inativo', 'cancelado']],
            default => [],
        };
    }

    public static function dateColumns(string $section): array
    {
        return match ($section) {
            'company' => ['contract_start_date', 'contract_end_date'],
            'newbot' => ['activation_date'],
            'newvoz' => ['due_date'],
            default => [],
        };
    }

    public static function numberColumns(string $section): array
    {
        return match ($section) {
            'company' => ['company_id'],
            'newsic' => ['record_id', 'call_recording', 'permission_lof', 'permission_loc', 'permission_ddf', 'permission_ddc', 'permission_ddi', 'permission_srv', 'receives_calls', 'channel_quantity'],
            'newbot' => ['record_id', 'quantity'],
            'newvoz' => ['record_id', 'minute_limit'],
            default => [],
        };
    }
}
