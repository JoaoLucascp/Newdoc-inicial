# Prompt de continuação — Projeto NewDOC

Você vai continuar o desenvolvimento de um sistema existente e em produção interna. Antes de escrever
qualquer código, leia esta seção inteira. O objetivo é não quebrar o que já funciona.

## Regra de ouro

Não altere código que você não leu. Não rode migrations, não regenere chaves e não apague arquivos sem
confirmar com o responsável. O sistema guarda documentos criptografados: uma chave perdida significa
documentos permanentemente ilegíveis.

## O sistema

- **Nome:** NewDOC
- **Repositório:** `JoaoLucascp/Newdoc-inicial` (GitHub)
- **Pasta local de referência:** `C:\NewtelSistema\newdoc`
- **Stack:** PHP 8.2+ com arquitetura MVC própria (sem framework externo), SQLite, front-end em JS puro,
  e um helper em C#/.NET 8 para Windows.
- **Uso:** instalado em uma máquina servidora; colaboradores acessam por link, com login e senha.
  Uso interno, rede local.

## Módulos

- **Documentos:** arquivos anexados a empresas. Armazenamento criptografado com extensão `.enc`.
  Bloqueio de duplicados por SHA-256, validação estrita de MIME e formato.
  PDF, imagens, áudio e texto abrem no navegador. Excel e Word são oferecidos para download/abertura
  no aplicativo do desktop.
- **Mapeamento assistido de `.xlsx`:** usa `ZipArchive` e parsing de XML, sem dependências externas.
- **Clientes e configurações de sistema:** cadastro de clientes, implantações e configurações.
- **Newsic:** telefonia.
- **Newbot:** instâncias de bot.

## Regra de negócio — instâncias Newsic e Newbot

- Uma empresa pode possuir múltiplas instâncias Newsic ativas simultaneamente.
- Uma empresa pode possuir múltiplas instâncias Newbot ativas simultaneamente.
- Não há limite por categoria entre instâncias ativas ou inativas.
- Empresas homônimas/filiais continuam independentes por `company_id`.
- Registros filhos continuam associados ao ID individual da instância.
- Migration `018_multiple_active_instances.sql` remove os índices parciais antigos. Não executar migration sem backup operacional e autorização explícita.

## Banco de dados

- SQLite. O caminho vem de `DB_PATH` no `.env`.
- Migrations numeradas em `database/migrations/`.
- Executar com: `php bin/migrate.php`
- Backup: `php bin/backup.php`
- **Importante:** as migrations rodam dentro de transação. Os arquivos SQL **não** devem conter
  `BEGIN` nem `COMMIT`.

## Variáveis de ambiente

O `.env` tem exatamente estas chaves:

| Variável | Função |
|---|---|
| `APP_ENV` | `local` ou `production` |
| `APP_DEBUG` | `true` em desenvolvimento, `false` em produção |
| `APP_TIMEZONE` | fuso de datas e auditoria |
| `DB_PATH` | caminho do arquivo SQLite |
| `SESSION_SECURE_COOKIE` | `true` quando o acesso for por HTTPS |
| `MAX_UPLOAD_BYTES` | limite de upload em bytes |
| `CREDENTIALS_KEY` | chave que criptografa credenciais e documentos |

Confirme este `.env.example` contra o código antes de assumir que está completo.

## O helper local (newdoc://)

O navegador não executa programas locais. Para abrir Excel e Word no aplicativo instalado, existe um
helper em `tools/NewDoc.Helper`, em C#/.NET 8, distribuído como executável autocontido para Windows x64.

### Fluxo de abertura

1. O usuário clica em **Abrir no aplicativo**.
2. O servidor cria uma autorização de uso único, válida por 60 segundos, para aquele usuário e documento.
3. O navegador chama `newdoc://...`, que abre o helper.
4. O helper envia o token do dispositivo e a autorização ao servidor.
5. O servidor valida: token do dispositivo, autorização, permissão `documents:view`, permissão de revelar
   credenciais e SHA-256 do arquivo. Depois entrega o conteúdo e registra a auditoria.
6. O helper grava uma cópia em `%TEMP%\NewDOC` e abre no Excel ou Word.

### Pareamento e dispositivos

- O pareamento acontece uma vez por máquina, com e-mail e senha do colaborador.
- O servidor devolve um token de dispositivo, guardado no Windows Credential Manager (nunca em texto).
- Cada máquina aparece uma vez em **Dispositivos autorizados** e pode ser revogada.
- Revogar remove o dispositivo da lista e invalida o token.
- A autorização pertence ao usuário que a criou: um colaborador não usa o clique de outro.

### Pacote de distribuição

- Gerar na máquina com o SDK do .NET 8:
  `powershell -ExecutionPolicy Bypass -File .\tools\NewDoc.Helper\build-pacote.ps1 -BaseUrl http://IP:8000`
- O endereço do servidor é embutido no `helper.config.json`. **Nunca use `localhost`** no pacote
  distribuído: em outro PC, `localhost` aponta para o próprio PC.
- Saída: `dist/NewDOC-Helper.zip` (autocontido, cerca de 28 MB), ignorado pelo Git.
- O instalador (`instalar-helper.cmd`) instala em `%LOCALAPPDATA%\NewDOC\Helper`, sem administrador,
  grava o `helper.config.json` e registra o protocolo `newdoc://` para o usuário atual.
- O desinstalador (`desinstalar-helper.cmd`) avisa o servidor, apaga a credencial, o protocolo, as cópias
  temporárias e a pasta de instalação.
- O `.exe` não é assinado: o SmartScreen alerta na primeira execução.

## Estado atual do desenvolvimento

- Branch de trabalho: `feat/documentos-helper-local`, com quatro commits:
  - `582b345` — sessão web por máquina, revogação de dispositivo e migration `012`
  - `ae78828` — pop-up do helper, fechamento por botão, clique fora e `Esc`
  - `91620e4` — pacote autocontido, instalador por usuário, protocolo e desinstalador
  - commit de documentação (README e env de exemplo)
- Testes automatizados passaram (`php -l` e suítes). Teste manual no navegador e em máquina limpa passou.
- **PR para a `main` ainda não foi aberto.** Quem clonar a `main` não tem o helper nem o pacote.

## Entrega concluída — Newbot: senha de atendentes (migration 019)

**Status: concluída e validada em 2026-12-31.** PR #84 foi integrado à `main` (merge commit `58e1d096351af174332d288c03bf7e40e1131e24`). A migration 019 foi aplicada no ambiente local após backup validado.

### Checklist de encerramento

- [x] Abrir uma instância Newbot.
- [x] Criar um atendente de teste com senha fictícia.
- [x] Confirmar que a senha aparece mascarada na interface.
- [x] Editar o atendente sem preencher uma nova senha.
- [x] Confirmar que a credencial anterior continua válida.
- [x] Verificar que a auditoria não registra a senha em texto puro.

### Verificações de banco

- [x] Migration 019 registrada exatamente uma vez em `schema_migrations.version`.
- [x] Coluna `password_encrypted` presente em `newbot_attendants`.
- [x] Campo `notes` preservado.
- [x] Quatro registros comparados com o backup; IDs e valores de `notes` idênticos.

**Observação operacional:** não reaplicar a migration 019 nem executar novamente `php bin/migrate.php` como parte deste encerramento. Nenhuma alteração de banco é necessária para fechar a entrega.

## Problemas conhecidos e armadilhas

- **Edição não volta para o sistema.** O helper abre uma cópia local; se o usuário editar e salvar, o
  original criptografado no servidor não muda. As cópias ficam em `%TEMP%\NewDOC` até serem apagadas.
- **HTTP puro na rede interna.** Sem HTTPS, o e-mail, a senha do pareamento, o token e os arquivos
  trafegam sem criptografia. Preferir HTTPS.
- **`php -S localhost:8000`** só atende a própria máquina. Para acesso de outros PCs, use
  `php -S 0.0.0.0:8000 -t public` e libere a porta no firewall.
- **SmartScreen** alerta na primeira execução do helper, por falta de assinatura digital.
- **`CREDENTIALS_KEY`** nunca esteve no Git (verificado). Mantenha assim.

## Convenções de trabalho

- Trocas de linha: o projeto usa CRLF no Windows; avisos de `LF will be replaced by CRLF` são esperados.
- Validar sintaxe PHP com `php -l` antes de qualquer commit.
- Rodar as suítes de teste antes de enviar.
- Commits pequenos, com mensagem no padrão `tipo(escopo): descrição`.
- Testes automatizados não executam JavaScript nem o protocolo `newdoc://`: mudanças no pop-up ou na
  abertura de arquivos exigem teste manual no navegador.
- Não commitar: `.env`, `dist/`, `vendor/`, `bin/`, `obj/`, `*.sqlite`.

## O que provavelmente vem a seguir

1. Abrir o PR de `feat/documentos-helper-local` para `main`.
2. Revisar se o endereço do servidor e o prazo de 60 segundos são constantes no código ou deveriam virar
   variáveis de ambiente.
3. Avaliar escrita de volta para o servidor, para a edição feita no Excel/Word não ficar só na cópia local.
4. Melhorar a distribuição: assinatura digital do executável e HTTPS no servidor.

## Como você deve responder

- Diga o nível de confiança do que afirma: fato verificado, inferência forte ou suposição.
- Se algo depender de detalhe que não está aqui, peça o arquivo antes de propor mudança.
- Prefira mudanças pequenas e reversíveis, com teste e forma de desfazer.
- Não reescreva módulos que já funcionam sem pedido explícito.
