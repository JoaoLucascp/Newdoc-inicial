# Inventário de tipos de armazenamento de células XLSX

O script \`tools/inventariar-tipos-celulas-xlsx.php\` mede, por arquivo e aba, a frequência dos tipos de armazenamento de células usados pelo leitor de rótulos.

## Execução

Requisitos: PHP 8.3+ com as extensões \`zip\`, \`dom\` e \`xmlreader\`.

Na raiz do repositório:

\`\`\`powershell
php .\\tools\\inventariar-tipos-celulas-xlsx.php
\`\`\`

Por padrão, a entrada é \`.\planilhas-excel\` e o relatório é criado como \`inventario-tipos-celulas-xlsx.csv\` no diretório atual.

Caminhos explícitos:

\`\`\`powershell
php .\\tools\\inventariar-tipos-celulas-xlsx.php "C:\\NewtelSistema\\newdoc\\planilhas-excel" ".\\inventario-tipos-celulas-xlsx.csv"
\`\`\`

O relatório é publicado por substituição atômica após a conclusão. Se a execução falhar, o CSV final anterior não é substituído.

## Dados registrados

Uma linha por aba, com:
- caminho relativo do arquivo;
- nome da aba;
- total de elementos de célula \`<c>\`;
- quantidade com atributo \`t="s"\` (shared strings);
- quantidade com atributo \`t="inlineStr"\`;
- quantidade de outros tipos ou sem atributo \`t\`;
- status técnico da leitura.

O CSV contém metadados estruturais e nomes de arquivos/abas. Não contém coordenadas, valores, fórmulas, índices de shared strings ou conteúdo de células.

## Limites de leitura

- O scanner lê \`xl/workbook.xml\`, \`xl/_rels/workbook.xml.rels\` e os XMLs das abas.
- Para cada elemento \`<c>\`, consulta exclusivamente o atributo \`t\`.
- Não lê \`xl/sharedStrings.xml\), não consulta \`<v>\), \`<f>\), \`<t>\`, \`nodeValue\` ou \`textContent\`.
- Não extrai coordenadas de células.
- Não abre arquivos XLS legados.
- Usa \`LIBXML_NONET\`, desabilita DTD e substituição de entidades e rejeita DOCTYPE.
- Limites: 8 MiB para metadados do workbook/relacionamentos e 128 MiB por XML de aba.
- Não acessa SQLite e não grava dados no NewDOC.

Este inventário mede somente a distribuição dos formatos de armazenamento. Não aprova layouts, não gera allowlists e não autoriza importação.
