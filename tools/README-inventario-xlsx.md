# Inventário estrutural de planilhas XLSX

O script \`tools/inventariar-dimensoes-xlsx.php\` gera um CSV com metadados estruturais dos arquivos Excel.

## Requisitos

- PHP 8.3+
- Extensões PHP \`zip\`, \`dom\` e \`xmlreader\`

Não utiliza Composer, SQLite ou as tabelas do NewDOC.

## Execução

Na raiz do repositório:

\`\`\`powershell
php .\tools\inventariar-dimensoes-xlsx.php
\`\`\`

Por padrão, o script procura arquivos em \`.\planilhas-excel\` e grava \`.\inventario-dimensoes.csv\` no diretório atual.

Também é possível informar os caminhos:

\`\`\`powershell
php .\tools\inventariar-dimensoes-xlsx.php "C:\NewtelSistema\newdoc\planilhas-excel" ".\inventario-dimensoes.csv"
\`\`\`

## Segurança e escopo

- Lê nomes de arquivos, nomes de abas, relacionamentos e estrutura XML das planilhas.
- Não consulta \`nodeValue\`, \`textContent\` ou valores das células.
- Conta elementos XML de linha (\`row\`) e célula (\`c\`), além de registrar a dimensão declarada e os maiores índices identificados.
- Não acessa nem modifica SQLite, não importa dados e não altera os arquivos de origem.
- Usa \`LIBXML_NONET\` e não habilita resolução de entidades externas.
- Limita os XMLs do workbook/relacionamentos a 8 MiB e o XML de cada aba a 128 MiB.
- Arquivos \`.xls\` são registrados como \`FORMATO_XLS_LEGADO\`; não são interpretados por este scanner.
- Erros são registrados por aba/arquivo para que o processamento continue nos demais itens.

O CSV contém somente metadados estruturais. Ele não deve ser tratado como um mapeamento de campos ou autorização para importar dados.
