# NewDOC

Sistema web de gestão de documentos com abertura de planilhas Excel e documentos Word no aplicativo
instalado na máquina do usuário, através do botão **Abrir no aplicativo** e do protocolo `newdoc://`.

## Requisitos

| Item | Versão | Onde é necessário |
|---|---|---|
| PHP | 8.3+ | servidor |
| Extensões PHP | PDO, PDO_SQLite, Sodium, Fileinfo e Mbstring | servidor |
| Composer | 2.x | desenvolvimento |
| SDK do .NET 8 | 8.0 | somente para compilar o helper |
| Windows | 10/11 x64 | máquina do colaborador |

O banco usado pela aplicação é SQLite. O helper distribuído é autocontido; o colaborador não precisa instalar .NET.

## Instalação local

```powershell
git clone <url-do-repositorio> newdoc
cd newdoc
composer install
Copy-Item .env.example .env
```

Gere uma chave exclusiva para o ambiente e armazene-a somente no arquivo `.env` ou em um cofre de segredos:

```powershell
php bin/generate-credentials-key.php
```

Copie o valor gerado para `CREDENTIALS_KEY` no `.env`. Não compartilhe a chave e não a versione. Configure `DB_PATH` se quiser usar outro caminho; o padrão é `storage/database/newdoc.sqlite`.

Aplique as migrations e inicie o servidor local:

```powershell
php bin/migrate.php
php -S localhost:8000 -t public
```

Acesse `http://localhost:8000/login`.

> Para outros computadores acessarem, use HTTPS em produção e configure o servidor web/firewall adequadamente. O servidor embutido do PHP é destinado a desenvolvimento.

## Backup do banco SQLite

Execute na raiz do projeto:

```powershell
php bin/backup.php
```

O comando cria um snapshot SQLite com nome contendo data, hora e identificador aleatório em `storage/backups` (ou no caminho definido por `BACKUP_PATH`). Antes de finalizar, abre a cópia em modo somente leitura e executa `PRAGMA integrity_check` e `PRAGMA foreign_key_check`. Arquivos incompletos são descartados. Por padrão, também copia os documentos criptografados `.enc` para uma pasta irmã do arquivo de banco.

Para gerar somente o banco:

```powershell
php bin/backup.php --database-only
```

O backup não inclui `.env`, credenciais em texto puro ou `CREDENTIALS_KEY`. A chave deve ser preservada separadamente em cofre seguro: sem ela, os documentos e credenciais criptografados não podem ser recuperados. Não armazene a chave junto do backup.

Mantenha o diretório de backup fora do versionamento (já ignorado pelo Git), restrinja o acesso por permissões NTFS ao usuário do serviço e administradores, use criptografia de disco/volume e mantenha cópias externas criptografadas seguindo a política 3-2-1. Teste periodicamente a restauração em ambiente separado.

### Painel administrativo e agendamento

Em **Configurações > Backup** (somente perfil `admin`), o administrador acessa uma página dedicada para configurar uma pasta existente em disco local fixo do servidor, executar backups manuais, baixar e excluir cópias com confirmação. Caminhos UNC e unidades de rede/removíveis são recusados; a pasta de destino não pode ser o diretório do banco SQLite nem um diretório que o contenha. O banco de dados permanece no caminho definido por `DB_PATH`. A pasta selecionada é persistida na migration `014_system_backup_path.sql` e usada tanto pela interface quanto pelo comando CLI.

A lista mostra os 50 arquivos SQLite mais recentes. Download e exclusão, assim como criação manual e alteração de configurações, são registrados na Auditoria. A exclusão remove o arquivo SQLite e a pasta irmã `.documents` gerada para os documentos criptografados associados; não remove arquivos desconhecidos nem segue links simbólicos.

A programação diária ou semanal é configurada em um modal. O PHP web não mantém tarefas em segundo plano quando o navegador fecha. Ao salvar a programação ativa, o NewDOC exibe a mensagem de confirmação e um comando `schtasks.exe` para copiar e executar no PowerShell da máquina que hospeda o sistema. Esse comando cria/atualiza a tarefa **NewDOC Backup**, chamando o PHP CLI e `bin/backup.php`. O processo CLI lê a pasta persistida no banco, então a tarefa continua usando o destino configurado mesmo sem navegador aberto. Se a instalação web usar `php-cgi.exe`, o NewDOC tenta localizar `php.exe` na mesma pasta; se o PHP CLI estiver em outro local, configure `PHP_CLI_BINARY` no ambiente.

Ao alterar a periodicidade/horário, execute novamente o comando gerado para atualizar a tarefa do Windows. Ao desativar a programação na tela, desative também a tarefa já registrada com:

```powershell
schtasks.exe /Change /TN "NewDOC Backup" /DISABLE
```

Para removê-la completamente:

```powershell
schtasks.exe /Delete /TN "NewDOC Backup" /F
```

A tarefa deve ser registrada com uma conta Windows que tenha acesso ao diretório do projeto, ao arquivo `.env`, ao banco SQLite e ao diretório `BACKUP_PATH`.

## Usuário de teste

| E-mail              | Senha             | Perfil                                                    |
|---------------------|-------------------|-----------------------------------------------------------|
| admin@newdoc.local  | (definir no seed) | administrador, com permissão de revelar credenciais       |
| leitor@newdoc.local | (definir no seed) | somente leitura, **sem** permissão de revelar credenciais |

O perfil somente leitura serve para testar a recusa do helper.

## O helper (newdoc://)

O navegador não abre arquivos locais nem executa programas. Por isso existe um helper instalado na máquina
do usuário, que o botão **Abrir no aplicativo** aciona.

### Fluxo

1. O usuário clica em **Abrir no aplicativo**.
2. O servidor cria uma autorização de uso único, válida por 60 segundos, para aquele usuário e documento.
3. O navegador chama `newdoc://...`, que abre o helper.
4. O helper envia o token do dispositivo e a autorização ao servidor.
5. O servidor confere o token, a autorização, a permissão `documents:view`, a permissão de revelar
   credenciais e o SHA-256 do arquivo; então entrega o conteúdo e registra a auditoria.
6. O helper grava uma cópia em `%TEMP%\NewDOC` e abre no Excel ou Word.

### Segurança

- O pareamento da máquina acontece uma vez, com e-mail e senha. O token fica no Windows Credential Manager.
- Um colaborador não consegue usar o clique de outro: a autorização pertence ao usuário que a criou.
- Cada máquina aparece uma vez em **Dispositivos autorizados** e pode ser revogada.
- Em HTTP puro, o pareamento e os arquivos trafegam sem criptografia. Use HTTPS em produção.

### Gerar o pacote

Na raiz do projeto, na máquina que tem o SDK do .NET 8:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\NewDoc.Helper\build-pacote.ps1 -BaseUrl http://IP-DO-SERVIDOR:8000
```

O resultado é `dist/NewDOC-Helper.zip`, autocontido. Distribua o ZIP; o colaborador extrai e executa
`instalar-helper.cmd`, que instala em `%LOCALAPPDATA%\NewDOC\Helper` sem pedir administrador.

### Limitações conhecidas

- A edição do arquivo fica na cópia local; o original no NewDOC não muda.
- O executável não é assinado: o SmartScreen alerta na primeira execução.
- As cópias em `%TEMP%\NewDOC` permanecem no disco até serem apagadas.

## Estrutura

```txt
public/                 front controller e assets
src/                    código da aplicação
database/               migrations e dumps
storage/documentos/     arquivos criptografados
tools/NewDoc.Helper/    helper .NET e scripts do pacote
  pacote/               instalador e desinstalador distribuídos
dist/                   pacotes gerados (fora do versionamento)
```

## Testes

```bash
vendor/bin/phpunit
```

O helper tem testes próprios em `tools/NewDoc.Helper`. Os testes não executam JavaScript nem o protocolo
`newdoc://`: a abertura no navegador precisa ser validada manualmente.

## Fluxo de branches

- `main` — estável.
- `feat/documentos-helper-local` — helper, dispositivos, pop-up e pacote de instalação. Aguardando PR.

## Arquivos que nunca vão para o repositório

`.env`, `vendor/`, `dist/`, `bin/` e `obj/` do .NET, dumps de produção e qualquer chave privada.
