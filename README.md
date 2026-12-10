# NewDOC

Sistema web de gestão de documentos com abertura de planilhas Excel e documentos Word no aplicativo
instalado na máquina do usuário, através do botão **Abrir no aplicativo** e do protocolo `newdoc://`.

## Requisitos

| Item            | Versão                                                  | Onde é necessário             |
|-----------------|---------------------------------------------------------|-------------------------------|
| PHP             | 8.2+ com `pdo_mysql`, `openssl`, `mbstring`, `fileinfo` | servidor                      |
| MySQL / MariaDB | 8.0+ / 10.6+                                            | servidor                      |
| Composer        | 2.x                                                     | desenvolvimento               |
| SDK do .NET 8   | 8.0                                                     | apenas para compilar o helper |
| Windows         | 10/11 x64                                               | máquina do colaborador        |

O colaborador **não** precisa de .NET: o pacote do helper é autocontido.

## Como rodar do zero

```bash
git clone <url-do-repositorio> newdoc
cd newdoc
composer install
cp .env.example .env
# edite o .env: APP_KEY, DB_* e APP_URL
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # cole em APP_KEY
```

Crie o banco e importe o dump de desenvolvimento:

```bash
mysql -u root -p -e "CREATE DATABASE newdoc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p newdoc < database/newdoc_dev.sql
```

Suba o servidor:

```bash
php -S localhost:8000 -t public
```

Acesse `http://localhost:8000/login`.

> Para outros computadores acessarem, o servidor precisa escutar em todas as interfaces:
> `php -S 0.0.0.0:8000 -t public`, com a porta liberada no firewall do Windows.
> `php -S` serve apenas para desenvolvimento. Em produção, use IIS, Apache ou Nginx com HTTPS.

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
