# Proposta estrutural de allowlists para cabeçalhos XLSX

## Objetivo

Selecionar uma amostra pequena e reproduzível de abas por família de layout, usando exclusivamente o relatório estrutural produzido por tools/inventariar-coordenadas-cabecalhos-xlsx.php.

## Execução

    php .\tools\propor-allowlists-cabecalhos-xlsx.php .\inventario-coordenadas-cabecalhos.json .\proposta-allowlists-cabecalhos.json

O relatório contém caminhos relativos, nomes de abas, assinaturas estruturais, linhas candidatas e coordenadas. Não contém texto de células nem valores.

## Critério de seleção

Famílias atuais:
- INVENTÁRIO: linha 1 como candidata estrutural.
- REDE: linhas 1 e 2.
- URA: linhas 2 e 6.
- DIRECIONAMENTO: linha 1.
- INFORMAÇÕES NEWBOT: linhas 1, 2, 6 e 7.

Para cada família, o algoritmo seleciona até duas abas do padrão estrutural mais frequente e uma aba da variante seguinte, evitando repetir o mesmo arquivo. A ordenação é determinística por caminho relativo e nome da aba.

Essas linhas são hipóteses para revisão humana. A estrutura não comprova que contenham rótulos nem que sejam cabeçalhos.

## Limites de segurança

- O programa lê somente o JSON estrutural de entrada.
- Não abre nenhum XLSX.
- Não lê valores, fórmulas, tipos de célula ou sharedStrings.xml.
- Não produz uma allowlist aprovada.
- Cada amostra fica com PENDING_HUMAN_REVIEW e text_extraction_authorized=false.
- Não conecta ao SQLite e não altera planilhas.
- O relatório é local e não deve ser commitado, pois contém nomes de arquivos de origem.

A próxima etapa depende da revisão manual dos arquivos/abas e da aprovação explícita das coordenadas. O leitor existente ainda bloqueia shared strings; essa limitação não é alterada por esta ferramenta.

## Teste

    php .\tests\xlsx_header_allowlist_proposal.php
