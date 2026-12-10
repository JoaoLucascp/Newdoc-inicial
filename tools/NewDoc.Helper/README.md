# NewDOC Helper (Windows)

Programa auxiliar que abre arquivos Excel e Word do NewDOC no aplicativo instalado, a partir do botão
**Abrir no aplicativo** exibido no navegador.

## Modelo de segurança

- O pareamento da máquina pede e-mail e senha uma única vez. O servidor devolve um token de dispositivo,
  gravado no Windows Credential Manager, nunca em arquivo de texto.
- O link `newdoc://` carrega apenas o ID do documento. Cada abertura exige uma autorização de 60 segundos,
  de uso único, criada pelo clique de um usuário logado no navegador.
- O servidor só entrega `.xlsx`, `.xls`, `.docx` e `.doc`, exige `documents:view` e a permissão de revelar
  credenciais, confere o SHA-256 e audita cada abertura.
- O endereço do servidor é definido por quem gera o pacote e confirmado na instalação. Ele não é descoberto
  automaticamente na rede, para que nenhuma máquina possa se passar pelo servidor e capturar senhas.

## Gerar o pacote (máquina do administrador, com o SDK do .NET 8)

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\NewDoc.Helper\build-pacote.ps1 -BaseUrl http://192.168.0.10:8000
```

O resultado é `dist/NewDOC-Helper.zip`, autocontido (não exige .NET nos colaboradores).

## Instalar (computador do colaborador, sem administrador)

1. Extrair o ZIP e dar dois cliques em `instalar-helper.cmd`.
2. Confirmar o endereço do servidor. O instalador testa a conexão e avisa se o endereço usar HTTP sem criptografia.
3. Parear a máquina com o e-mail e a senha do NewDOC.

O instalador copia o helper para `%LOCALAPPDATA%\NewDOC\Helper`, grava o `helper.config.json` e registra
`newdoc://` para o usuário atual. Para remover, use `desinstalar-helper.cmd` na pasta de instalação.

## Limitações

- O executável não é assinado: o Windows SmartScreen pode alertar. Assine o binário antes de distribuir em escala.
- A edição fica na cópia local (`%TEMP%\NewDOC`); o original no NewDOC não muda.
- Em HTTP puro, o pareamento e os arquivos trafegam sem criptografia. Prefira HTTPS.
