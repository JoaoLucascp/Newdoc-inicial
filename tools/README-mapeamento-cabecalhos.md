# Inventário estrutural seguro de planilhas XLSX

Este utilitário substitui a extração de rótulos por um inventário que não exporta conteúdo de células.

## Execução

Na raiz do repositório, em PowerShell:

```powershell
php .\\tools\\mapear-cabecalhos-planilhas.php
```

Parâmetros opcionais:

```powershell
php .\\tools\\mapear-cabecalhos-planilhas.php ".\\planilhas-excel" ".\\inventario-estrutural-abas.csv"
```

## O que é coletado

Uma linha por aba XLSX, com:
- caminho relativo do arquivo e nome da aba;
- dimensão declarada no XML;
- quantidade de linhas e células;
- quantidade de células com estilo;
- distribuição dos identificadores numéricos de estilo;
- quantidade de intervalos mesclados;
- status da leitura estrutural.

## O que não é coletado

- valores de células, inclusive textos e números;
- fórmulas e resultados de fórmulas;
- conteúdo de `sharedStrings.xml`;
- rótulos, nomes de pessoas, dados de clientes, contatos, endereços, IPs ou credenciais.

O leitor XML percorre os elementos estruturais e consulta somente nomes de elementos e atributos estruturais. Não chama `readString()` e não abre `xl/sharedStrings.xml`.

## Limites

- Processa somente arquivos XLSX. Arquivos XLS legados precisam de tratamento separado.
- Limites de tamanho: 8 MiB para XML de metadados e 128 MiB por XML de aba.
- Usa ZIP, DOM e XMLReader; não depende de PhpSpreadsheet.
- Não acessa SQLite, não altera planilhas e não cria tabelas ou colunas.

## Como isso será usado

O inventário estrutural ajuda a agrupar layouts semelhantes e localizar regiões com formatação consistente. Ele **não identifica sozinho o significado dos campos**. O mapeamento semântico deverá ser construído por templates/estruturas reconhecidas e revisado antes de qualquer importação.

A leitura de valores operacionais para uma futura importação será uma etapa separada, com processamento em memória, exclusão de credenciais e dados proibidos dos relatórios, validação de integridade e execução em dry-run por padrão. Nenhuma gravação no SQLite é feita por este utilitário.
