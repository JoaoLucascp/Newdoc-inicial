# Mapeamento operacional — contrato inicial baseado no schema

Status: especificação técnica; nenhum importador operacional executa gravações.

## Objetivo

Definir o contrato entre layouts de planilhas e as entidades que já existem no NewDOC. O trabalho parte exclusivamente das migrations versionadas em `main`; não cria tabelas, colunas ou migrations.

## Regras obrigatórias

1. Dry-run é o único modo implementado nesta etapa. Nenhum caminho de execução deve abrir PDO/SQLite para escrita.
2. Processar arquivos em memória; não persistir valores de células em logs, CSVs, mensagens ou relatórios.
3. Nunca ler, registrar, mapear ou importar senhas, tokens, chaves, logins, nomes de usuário usados para autenticação, IPs, portas de acesso, links privados de acesso ou outros segredos. A restrição vale mesmo quando existe coluna `*_encrypted`.
4. Não importar os arquivos de origem para `documents`; esta etapa não trata anexação documental.
5. Nunca sobrescrever valores existentes sem regra explícita de precedência e sem comparação segura. Preservar `notes` por concatenação controlada, sem remover o conteúdo pré-existente.
6. Respeitar CHECKs, NOT NULL, índices únicos/parciais e FKs das migrations.
7. Não criar registros pai sem uma associação inequívoca à empresa/instância.
8. Rejeitar/encaminhar para revisão datas, números, booleanos e enums não reconhecidos. Não inferir defaults como se fossem dados da planilha.
9. Não tratar `MODELO PADRÃO DA DOCUMENTAÇÃO` como identidade de empresa.
10. Deduplicar por chaves de negócio normalizadas apenas quando forem inequívocas; conflitos viram divergência, não escolha automática.

## Matriz de entidades e campos permitidos

### Empresas — `companies`

Permitidos após confirmação semântica do rótulo:
- `name` (identidade principal, obrigatório)
- `trade_name`, `cnpj`, `responsible_name`, `responsible_phone`, `email`, `address`
- `contract_start_date`, `contract_end_date`, `contract_status`
- `notes` (somente para observações operacionais sem campo equivalente)

Não importar IDs internos, timestamps, `created_by` ou `updated_by` vindos da planilha.

### NewSIC

Entidades:
- `newsic_instances`: `company_id`, `server_name`, `server_type`, `software_version`, `status`, `documentation_path`, `notes`, `source_document_id`.
- `newsic_extensions`: `newsic_instance_id`, `extension_number`, `user_name`, `department`, permissões booleanas, `call_recording`, `status`, `notes`.
- `newsic_trunks`: `newsic_instance_id`, `pilot_number`, `trunk_type`, `carrier`, `receives_calls`, `channel_quantity`, `ddrs`, `status`, `notes`.
- `newsic_ura_options`: `newsic_instance_id`, `ura_type`, `option`, `schedule`, `recording`, `destination`, `notes`.
- `newsic_routings`: `newsic_instance_id`, `number`, `name`, `forwarding`, `recording`, `destination`, `notes`.
- `newsic_networks`: somente `network_type` e notas descritivas não sensíveis podem ser consideradas para mapeamento automático nesta fase.

Excluir integralmente de leitura/mapeamento: campos de IP, gateway, DNS, proxy, áudio/rede, portas, usuário/login, senha e links de administração. Embora existam colunas correspondentes, sua importação é proibida pelo contrato de segurança desta fase.

### NewBOT

Entidades:
- `newbot_instances`: `company_id`, `instance_name`, `status`, `notes`.
- `newbot_channels`: `channel_name`, `activation_date`, `activation_time`, `plan`, `quantity`, `status`, `notes`.
- `newbot_responsibles`: `name`, `contact`, `email`, `department`, `notes`.
- `newbot_authentications`: somente `platform` e `status`; sem dados de autenticação.
- `newbot_attendants`: `name`, `email`, `department`, `attendant_type`, `notes`.
- `newbot_supervisors`: somente `name`, `email`, `notes`, após revisão.
- `newbot_integrations`: somente nome descritivo e status; credenciais, usuário, links privados e dados de acesso não devem ser lidos/importados.
- `newbot_administrators`: não importar nesta etapa; registros são vinculados a autenticação e possuem campos de login/segredo.

Excluir login, username, senha, tokens, chaves, URLs privadas, links de painel e `external_id` até que sua natureza pública e não sensível seja comprovada, mesmo que existam colunas correspondentes.

### NewVOZ

Entidade `newvoz_lines`:
- `phone_number` (obrigatório e texto, preservando zeros e formatação original validada)
- `extension`, `carrier`, `plan`, `minute_limit`, `due_date`, `status`, `notes`.

Não converter número telefônico para tipo numérico.

### Contatos

Não existe tabela de contatos independente no schema atual de `main`. Não inventar destino. Contatos que sejam claramente responsáveis podem ser encaminhados para `companies.responsible_*` ou `newbot_responsibles`, desde que o contexto prove a relação. Os demais devem constar como não mapeados no relatório agregado.

## Contrato de identificação de layouts

O inventário estrutural (arquivo, aba, dimensão, contagem, perfil de estilos e mesclagens) serve para agrupar famílias, não para inferir semântica. O mapeamento semântico exige validação humana de rótulos e posições.

Para a próxima etapa de leitura de rótulos:
- criar allowlist explícita de células candidatas por família/aba;
- ler somente células aprovadas em memória, uma a uma;
- bloquear células e regiões não aprovadas antes de qualquer leitura de texto;
- não percorrer `sharedStrings.xml` integralmente;
- nunca exportar o texto bruto de um rótulo ou qualquer conteúdo de célula;
- exportar somente identificador de layout, coordenada aprovada, nome canônico do campo e estado de revisão;
- o XML da aba é percorrido estruturalmente; para células fora da allowlist, somente a coordenada é verificada para decidir o descarte. Tipo, fórmula e texto dessas células não são extraídos;
- qualquer indicação de conteúdo sensível interrompe o processamento daquela célula sem registrar o valor.

Não usar o CSV de candidatos da implementação antiga. Ele foi produzido por extração genérica e não é fonte confiável.

## Chaves, relacionamentos e deduplicação

- Resolver empresa antes de criar qualquer entidade operacional.
- Normalizar o nome da empresa para comparação (Unicode, espaços e caixa), sem alterar o valor armazenado original.
- Ignorar título padrão de modelo.
- Manter no máximo uma instância ativa por empresa onde a migration impõe índice parcial; conflitos devem ser relatados.
- Ramais: chave natural candidata `(newsic_instance_id, extension_number)`.
- Linhas NewVOZ: telefone normalizado para comparação, sempre preservando a representação textual original validada.
- Não presumir unicidade de troncos, canais, atendentes, URA ou direcionamentos sem evidência de negócio.
- Dados de fontes duplicadas devem seguir regra temporal apenas quando a planilha possui data confiável e verificável; caso contrário, divergência para revisão.

## Resultado agregado esperado do futuro dry-run

O relatório poderá conter apenas:
- totais por arquivo/layout/entidade;
- quantidade de candidatos a criar/atualizar/ignorar;
- campos canônicos mapeados e não mapeados;
- códigos de divergência (sem valores);
- hashes de arquivo e identificadores internos opacos quando necessários;
- motivo de bloqueio por segurança, schema, FK, duplicidade ou validação.

Não exportar valores de células, nomes de pessoas, telefones, e-mails, IPs, URLs privadas, logins ou segredos para o relatório.

## Critérios de aceite

- Testes com arquivos XLSX artificiais e dados sintéticos, incluindo credenciais-canário, confirmam que nenhum valor proibido chega a arquivo, stdout, logs ou relatório.
- Testes confirmam que o scanner de rótulos não abre partes/células fora da allowlist.
- Testes de schema validam CHECKs, campos NOT NULL, FKs e índices parciais sem abrir banco de produção.
- Dry-run não modifica SQLite nem arquivos de origem.
- Divergências são agregadas sem expor o conteúdo causador.
- Nenhum merge, migration, schema change ou apply faz parte desta etapa.


## Implementação inicial do leitor controlado

A branch deste PR inclui um leitor experimental de rótulos com allowlist e testes sintéticos:
- tools/AllowedXlsxLabels.php contém a lógica isolada;
- tools/ler-rotulos-allowlist.php é a interface CLI;
- tests/import_label_allowlist.php cria um XLSX sintético com células permitidas, células fora da allowlist, fórmula, shared string e valores-canário;
- tests/run.php executa a nova suíte.

A implementação suporta somente células inlineStr explicitamente aprovadas. Células do tipo shared string são bloqueadas sem abrir xl/sharedStrings.xml; fórmulas também são bloqueadas. O relatório contém apenas hash do arquivo, coordenadas aprovadas, campos canônicos e status. Não contém texto de células.

**Não executar ainda sobre as 286 planilhas reais.** Antes, é necessário construir e revisar allowlists de layouts a partir de evidência estrutural e validar localmente os testes. Como a maioria dos XLSX do Excel pode usar shared strings, a cobertura real desta primeira versão poderá ser baixa; isso é reportado como bloqueio, não contornado por extração genérica.
