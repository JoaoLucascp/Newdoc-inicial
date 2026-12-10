# NewDOC Helper (Windows)

Programa auxiliar que abre arquivos Excel e Word do NewDOC no aplicativo instalado, a partir do
link `newdoc://open/<id>` exibido no navegador.

## Modelo de segurança

- O helper autentica com e-mail e senha do usuário. O servidor devolve um token de dispositivo,
  gravado no Windows Credential Manager (DPAPI), nunca em arquivo de texto.
- O link `newdoc://` carrega apenas o ID do documento. Nenhum token viaja na URL.
- O servidor só entrega `.xlsx`, `.xls`, `.docx` e `.doc`. PDF, imagem e áudio continuam no navegador.
- O servidor exige `documents:view` e a permissão de revelar credenciais, e audita cada abertura
  como `consulta` (`helper_open`).
- Cada abertura passa por conferência do hash SHA-256 antes de entregar o arquivo.

## Build

Requer o SDK do .NET 8.

```powershell
powershell -ExecutionPolicy Bypass -File .\build-helper.ps1
```

O resultado fica em `dist/helper/`. Copie a pasta para a máquina do usuário e ajuste
`helper.config.json` com a URL do servidor (`BaseUrl`).

## Instalação e uso

1. Execute `NewDoc.Helper.exe` uma vez. O protocolo `newdoc://` é registrado para o usuário atual.
2. Informe e-mail e senha. O token fica no Credential Manager.
3. No navegador, use o botão **Abrir no aplicativo** nos documentos Excel e Word.

## Encerrar a sessão na máquina

```powershell
.\NewDoc.Helper.exe --logout
```

## Limitações

- Uma janela de console pisca ao abrir o arquivo; é o custo de um executável simples.
- Antivírus corporativo pode bloquear executáveis não assinados. Assine o binário antes de distribuir.
