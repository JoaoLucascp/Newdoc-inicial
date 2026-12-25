# Mapeamento seguro de rótulos XLSX

O script `tools/mapear-cabecalhos-planilhas.php` gera uma lista de candidatos a rótulos nas áreas iniciais das abas para apoiar o mapeamento com as colunas existentes do NewDOC.

## Execução

Na raiz do repositório, no PowerShell:

```powershell
php .\tools\mapear-cabecalhos-planilhas.php
```

Por padrão:
- lê arquivos `.xlsx` em `.planilhas-excel`;
- examina somente as linhas 1 a 15 de cada aba;
- grava `.mapeamento-cabecalhos.csv`.

É possível informar os caminhos e a quantidade de linhas (de 1 a 20):

```powershell
php .\tools\mapear-cabecalhos-planilhas.php ".\planilhas-excel" ".\mapeamento-cabecalhos.csv" 15
```

## Colunas do CSV

- `arquivo`: caminho relativo da planilha;
- `aba`: nome da aba;
- `celula`: posição da célula candidata;
- `rotulo`: texto candidato que passou pelos filtros;
- `sensivel`: indica rótulos como senha, login, token, IP ou credencial;
- `status`: resultado da leitura.

## Limites e segurança

- O script não acessa SQLite, não grava registros e não altera as planilhas.
- Não lê células numéricas, fórmulas nem linhas posteriores à faixa configurada.
- Para células com texto compartilhado, resolve somente os índices referenciados pelas células da faixa inicial.
- Não exporta textos com aparência de e-mail, URL, endereço IPv4, telefone longo ou segredo.
- Rótulos sensíveis podem aparecer como nomes de campos, mas seus valores não são extraídos. A etapa de importação deverá bloquear esses valores ou encaminhá-los apenas a fluxos de credenciais já protegidos pelo NewDOC, nunca a texto comum.
- O resultado é uma lista de candidatos, não um mapeamento confirmado. Rótulos desconhecidos e ambiguidades exigem revisão antes de qualquer importação.
- Arquivos `.xls` legados não são processados por este script.
- A faixa inicial é um limite de segurança; aumentá-la pode alcançar linhas de dados em planilhas com cabeçalhos longos. Não use leitura irrestrita do conteúdo das abas.

A importação operacional será uma etapa posterior, com mapeamento explícito para colunas existentes, dry-run e relatório de conflitos. Nenhuma gravação no SQLite é feita por este utilitário.
