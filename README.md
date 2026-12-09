# NewDOC

Aplicação web em português para cadastro e busca de empresas, autenticação, gestão de usuários e permissões, acervo de documentos, auditoria e gestão Newsic/IPBX e Newbot. O núcleo foi implementado em PHP com arquitetura MVC pequena, SQLite e bibliotecas nativas.

A pasta de trabalho `C:\NewtelSistema` contém somente este projeto, em `newdoc\`. Os arquivos antigos foram preservados, sem importação ou mesclagem de dados, em `C:\NewtelSistema_arquivo_20261116`, fora da pasta de trabalho. O NewDOC não depende desse arquivo externo.

O projeto usa MVC próprio sem dependências de terceiros, mantendo PSR-4, rotas centralizadas e migrations; requer PHP 8.3 e inclui configuração Composer para autoload futuro.

## Requisitos

- PHP 8.3 ou superior.
- Extensões PHP `pdo_sqlite`, `sodium` e `fileinfo`.
- Composer é opcional: o projeto não possui dependências externas de runtime e inclui autoloader PSR-4 simples.

PostgreSQL é a opção recomendada para uma futura implantação multiusuário; atualmente o projeto usa SQLite e migrations SQL específicas de SQLite.

## Instalação local (Windows / PowerShell)

No PowerShell, entre na pasta do projeto:

```powershell
Set-Location C:\NewtelSistema\newdoc
Copy-Item .env.example .env
```

Edite `.env` e gere a chave de criptografia para credenciais e documentos:

```powershell
$key = php bin/generate-credentials-key.php
```

Guarde `$key` em um cofre de segredos e configure `CREDENTIALS_KEY` em `.env`. A chave deve ser Base64 de 32 bytes. Não a coloque no banco, no código, em backups do banco ou no Git. Perder ou trocar a chave impede a leitura dos dados criptografados. Para produção, injete-a pelo gerenciador de segredos do sistema operacional, em vez de manter um `.env` acessível.

Exemplo de `.env` local:

```dotenv
APP_ENV=local
APP_DEBUG=false
APP_TIMEZONE=America/Sao_Paulo
DB_PATH=storage/database/newdoc.sqlite
SESSION_SECURE_COOKIE=false
MAX_UPLOAD_BYTES=20971520
CREDENTIALS_KEY=COLE_A_CHAVE_GERADA_AQUI
```

Crie o banco e aplique as migrations:

```powershell
php bin/migrate.php
```

Crie o primeiro usuário administrador. Informe a senha em um prompt seguro do PowerShell; ela não é passada como argumento nem exibida:

```powershell
$secure = Read-Host "Senha inicial do administrador" -AsSecureString
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try {
    $env:NEWDOC_ADMIN_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    php bin/create-admin.php --name="Administrador Newtel" --email="admin@newtel.com.br"
} finally {
    Remove-Item Env:\NEWDOC_ADMIN_PASSWORD -ErrorAction SilentlyContinue
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
}
```

A senha deve ter entre 6 e 12 caracteres. São aceitos letras, números, os caracteres especiais `! @ # $ % ^ & * ( ) _ - + = { } [ ] : ; , . ? / ~` e espaços internos; espaços no início ou no fim não são aceitos. Não é obrigatório combinar tipos de caracteres. A regra também é validada no login. O comando cria apenas o primeiro administrador; os demais usuários são criados pela interface, em **Configurações > Usuários**.

Inicie o servidor local:

```powershell
php -S 127.0.0.1:8000 -t public public/router.php
```

Abra <http://127.0.0.1:8000>. O servidor embutido do PHP é somente para desenvolvimento; produção deve usar um servidor web configurado com HTTPS, `public/` como raiz pública e cookies de sessão seguros. Erros internos mostram na tela apenas uma referência; a causa é gravada no log do PHP (no terminal do `php -S`), na forma `[NewDOC][referência]`.

## Configuração

| Variável | Finalidade |
|---|---|
| `APP_ENV` | Ambiente (`local` ou `production`). |
| `APP_DEBUG` | Reservado para diagnóstico futuro; erros HTTP não exibem detalhes internos. |
| `APP_TIMEZONE` | Fuso horário para exibição e auditoria. |
| `DB_PATH` | Caminho SQLite relativo à pasta do projeto ou absoluto. |
| `SESSION_SECURE_COOKIE` | Use `true` sob HTTPS. |
| `MAX_UPLOAD_BYTES` | Limite de upload; padrão 20 MiB. |
| `CREDENTIALS_KEY` | Chave Base64 externa para Sodium; obrigatória para criptografia e registro de documentos. |

O SQLite é criado em `storage/database/`, fora da raiz pública. Arquivos de documentos ficam em `storage/documents/`, também fora da raiz pública, e são criptografados com Sodium antes de serem persistidos. A aplicação não oferece rota para exibir ou baixar o conteúdo original. O hash SHA-256 é calculado antes da criptografia. Nenhuma planilha é lida ou importada automaticamente.

## Migrations, testes e backup

```powershell
php bin/backup.php
php bin/migrate.php
php tests/run.php
```

Faça o backup **antes** de aplicar migrations em um banco com dados. O backup usa `VACUUM INTO` para o SQLite e cria uma pasta lateral com cópias dos documentos já criptografados, ambos em `storage/backups/`. Proteja os dois artefatos e mantenha uma cópia segura de `CREDENTIALS_KEY` separadamente: nem a chave nem o conteúdo em texto puro entram no backup. Teste restauração em ambiente isolado antes de usar em produção. A política externa de retenção e cópias 3-2-1 deve ser definida pela Newtel.

Migrations atuais: `001` (base), `002` (Newsic), `003` (Newbot), `004` (gestão do Newbot), `005` (roteamento do Newsic), `006` (detalhes de rede do Newsic), `007` (permissões por usuário) e `008` (auditoria de acesso negado).

O executor `tests/run.php` usa um banco SQLite temporário e uma chave aleatória, sem tocar no banco real, e roda cada suíte de `tests/` em um processo separado. As suítes cobrem migrations, homônimos, política de senha, criptografia, auditoria, CSRF, rotas e autorização, e também parte das telas (Newsic, Newbot, Configurações e Usuários) por meio do HTML renderizado. Comportamento visual e de JavaScript no navegador continua exigindo verificação manual.

Ao criar uma suíte que carrega classes com `require_once` em vez do autoloader, inclua também as classes das quais ela depende (por exemplo, `Auth` depende de `Permissions`).

## Controles implementados

- `password_hash()` / `password_verify()`, sessão regenerada no login, expiração após 30 minutos de inatividade, cookies `HttpOnly` e `SameSite`, logout por POST e token CSRF.
- Cinco falhas por combinação de e-mail/IP ou 20 falhas por IP em 15 minutos acionam bloqueio temporário; erros de autenticação são genéricos.
- Perfis `admin`, `technician` e `viewer` e permissões por módulo e ação (veja a seção seguinte). A gestão de usuários é exclusiva do perfil `admin`.
- A sessão é sincronizada com o banco a cada requisição: desativar um usuário, mudar seu perfil ou revogar permissões vale na requisição seguinte, sem novo login. Sessões criadas antes da migration `007` continuam com o comportamento anterior até o próximo login.
- Consultas PDO preparadas, validação de dados no servidor, escape HTML, headers CSP e ausência de valores de senha nos logs.
- Homônimos são permitidos; antes de criar ou renomear para um nome existente, a interface exige confirmação explícita. O ID interno permanece a referência.
- Upload restrito a XLSX, PDF, DOCX, ODT e CSV, com validação de MIME/extensão, tamanho máximo, SHA-256 e detecção de duplicidade. O estado inicial é `pendente`, sem associação automática a empresa ou vigência.
- A auditoria registra ação, usuário, registro, campo, data e IP, mas não grava valores anteriores ou novos. Campos sensíveis permanecem sem valores no log. A tela de auditoria tem busca única por usuário, ação, registro, campo e empresa, com paginação.
- Senhas e credenciais só são exibidas sob demanda, por usuários com a opção correspondente, e cada consulta é auditada.
- A classe `NewDoc\CredentialCipher` oferece criptografia autenticada com `sodium_crypto_secretbox`; a chave obrigatória vem exclusivamente de `CREDENTIALS_KEY`.

## Usuários e permissões

A gestão fica em **Configurações > Usuários** (`/usuarios`), visível e acessível somente ao perfil `admin`.

- Resumo (total, ativos, inativos e administradores ativos), busca por nome ou e-mail, filtros por perfil e status, paginação e último acesso (derivado da auditoria de login).
- Criação, edição de nome, e-mail, perfil e situação, ativação/desativação e redefinição manual de senha, com confirmação e indicador de força. A senha segue a política de 6 a 12 caracteres e é guardada somente como hash.
- O último administrador ativo não pode ser desativado nem rebaixado, e ninguém desativa o próprio usuário.
- **Matriz de permissões** por módulo (Empresas, Newsic, Newbot, Newvoz, Documentos e Auditoria) com Visualizar, Adicionar, Editar e Excluir. Escolher o perfil no formulário aplica uma predefinição, que pode ser ajustada antes de salvar:

| Perfil | Predefinição |
|---|---|
| Administrador | Todas as ações; Auditoria: visualizar |
| Técnico | Visualizar, adicionar e editar; Auditoria: visualizar |
| Consulta | Apenas visualizar (sem Auditoria) |

- Adicionar, editar ou excluir exigem Visualizar, que o servidor marca automaticamente. Em Auditoria só existe Visualizar. Newvoz ainda não tem telas: a permissão fica salva para quando o módulo existir.
- O acesso é aplicado em `RouteGuard` (por método, rota, módulo e ação) e reforçado nos controladores, no menu e nos botões principais. Nas telas de Newsic e Newbot, botões e campos seguem a ação exata: sem Adicionar não há botões de novo registro, sem Editar os campos ficam desabilitados e sem Excluir os botões e as seleções de exclusão ficam ocultos. O servidor confere a ação exata (um mesmo endpoint cria ou edita conforme o registro enviado) e registra as tentativas negadas na auditoria como `acesso_negado`, sem valores.
- **Pode visualizar senhas e credenciais sensíveis** controla o botão de revelar senhas (Newsic e Newbot), além do acesso de visualização ao módulo.
- **Exigir alteração de senha no próximo login** leva o usuário a `/senha`, onde ele informa a senha atual e define uma nova, diferente da atual. Também pode ser marcada ao redefinir a senha de um usuário.
- A exportação do Newsic continua exigindo perfil `admin` ou `technician` e alguma permissão de escrita no módulo.
- A migration `007_user_permissions.sql` cria `user_permissions` e as colunas `can_reveal_secrets` e `must_change_password`; usuários existentes recebem permissões equivalentes ao comportamento anterior. Usuários sem registros de permissão (por exemplo, criados pelo `bin/create-admin.php` depois da migration) seguem o comportamento do perfil.
- A migration `008_audit_access_denied.sql` acrescenta `acesso_negado` às ações aceitas em `audit_logs`, para registrar tentativas negadas de permissão em Newsic e Newbot.
- A auditoria registra criação, cada campo alterado (`name`, `email`, `role`, `active`, opções extras), cada módulo com permissões alteradas (`permissions:<módulo>`) e a redefinição de senha como campo sensível, sempre sem valores.

## Fase 2 — Newsic / IPBX

A migration `002_newsic_schema.sql` cria tabelas para instâncias, ramais, troncos, opções de URA, direcionamentos e redes; as migrations `005` e `006` acrescentam campos de roteamento e detalhes de rede. Aplique-as com `php bin/migrate.php` antes de usar as telas Newsic.

- Instâncias podem ser consultadas por empresa ou na busca global; uma empresa pode manter uma instância ativa e registros inativos como histórico.
- A ficha da instância é organizada em abas, com grades editáveis para ramais, troncos, direcionamentos e opções de URA, e redes em cards.
- Ramais podem ser importados em lote por CSV, com prévia protegida, importação transacional e auditoria. Ramais, troncos, direcionamentos e opções de URA têm exclusão em lote com confirmação.
- A ficha técnica pode ser exportada em CSV e PDF, com seleção das seções; senhas aparecem mascaradas e a exportação exige confirmação.
- A gravação, a importação e a exclusão obedecem à matriz de permissões do módulo Newsic. A validação acontece no servidor e a auditoria registra as alterações sem valores sensíveis.
- Quem tem a permissão Visualizar do Newsic consulta todos os dados e linhas técnicas em modo somente leitura (campos desabilitados e sem botões de adicionar, editar ou excluir). Senhas continuam ocultas e só são reveladas a quem tem a opção de revelar credenciais.
- Senhas de acesso do Newsic são criptografadas com `CREDENTIALS_KEY`, nunca são exibidas por padrão, e podem ser mantidas, substituídas ou removidas sem revelar o valor atual.
- Um documento Newsic pode ser associado manualmente como origem. O sistema não lê nem importa dados dos documentos.

## Fase 3 — Newbot

A migration `003_newbot_schema.sql` cria tabelas para instâncias, canais, administradores, responsáveis, autenticações, integrações e atendentes; a `004` acrescenta o ID textual, o link de acesso, supervisores e a hora de ativação. Em um banco com dados, faça `php bin/backup.php` antes de aplicá-las com `php bin/migrate.php`.

- As telas ficam em `/newbot` (lista e busca) e em `/empresas/{id}/newbot` (instâncias da empresa), com atalhos no menu lateral e na ficha da empresa. Cada instância tem uma página única com tabelas, pop-ups de cadastro e exclusão com confirmação.
- A criação grava a instância e seus registros filhos em uma única transação.
- Uma empresa pode ter no máximo uma instância Newbot ativa, garantido por índice único no banco; instâncias inativas ou em manutenção ficam como histórico.
- O cadastro, a edição e a exclusão dos itens (canais, administradores, responsáveis, autenticações, integrações e atendentes) obedecem à matriz de permissões do módulo Newbot. A validação ocorre no servidor.
- Senhas de administradores e integrações são criptografadas com `CREDENTIALS_KEY`, preservadas exatamente como digitadas, nunca exibidas por padrão, e podem ser mantidas, substituídas ou removidas sem revelar o valor atual. A auditoria registra a alteração sem valores.
- Quem tem a permissão Visualizar do Newbot consulta todas as tabelas em modo somente leitura, sem os botões de adicionar, editar ou excluir. Senhas continuam ocultas.
- Um documento do tipo Newbot pode ser associado manualmente como origem. O sistema não lê nem importa dados dos documentos.

## Estrutura

```text
app/                    Configuração, segurança (Auth, Permissions, RouteGuard), persistência, controladores
bin/                    Migrations, administrador inicial, chave e backup
database/migrations/    Evolução versionada do SQLite
public/                 Front controller e assets estáticos; raiz web
resources/views/        Templates PHP separados da lógica
storage/                SQLite, documentos criptografados e backups; fora da web
tests/                  Testes focados, sem dependências externas
```

## Ainda não implementado

- Módulos de serviço Newvoz e patrimônio (a permissão de Newvoz já existe, mas o módulo não tem telas).
- Integrações automáticas com plataformas externas: o Newbot guarda apenas os dados cadastrais.
- Importação assistida de planilhas `.xlsx`, leitura de abas, mapeamento manual na interface e aprovação de dados extraídos.
- Download/descriptografia dos originais de documentos pela interface.
- Recuperação de senha por e-mail e exclusão física de usuários.
- Filtro de auditoria por período, relatórios e backup agendado.
- PostgreSQL, Vite, Tailwind/Alpine e pipeline de build. O layout atual usa CSS e JavaScript locais sem dependências externas.

Antes de habilitar a operação multiusuário em produção, configure HTTPS, armazenamento seguro da chave, permissões de arquivos, política de retenção e backup testado; revise os perfis e as permissões de cada usuário com a Newtel.

O recebimento multipart usa temporariamente o diretório de upload configurado pelo PHP antes da criptografia em disco. Em produção, configure `upload_tmp_dir` com acesso restrito e armazenamento protegido; ajuste também `upload_max_filesize` e `post_max_size` para valores compatíveis com `MAX_UPLOAD_BYTES`.
