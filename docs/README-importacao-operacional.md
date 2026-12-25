# Mapeamento operacional de planilhas

A especificação do contrato de mapeamento está em `docs/importacao-operacional-mapeamento.md`.

Esta etapa:
- documenta entidades/campos já presentes nas migrations de `main`;
- exclui explicitamente campos de autenticação e infraestrutura sensível;
- define regras de associação, deduplicação, validação e relatórios agregados;
- não cria migrations, tabelas ou colunas;
- não lê planilhas reais nesta etapa; os testes usam somente XLSX sintético, sem SQLite e sem importação;
- não altera nem substitui os PRs #67 e #68.

O desenvolvimento do leitor de rótulos deve respeitar allowlist estrita de células/posições. Não reutilizar o CSV antigo produzido por extração genérica.

## Leitor controlado de rótulos

A implementação inicial está em:
- tools/AllowedXlsxLabels.php
- tools/ler-rotulos-allowlist.php
- tests/import_label_allowlist.php

A suíte foi adicionada ao runner tests/run.php. Os testes usam exclusivamente um XLSX sintético criado durante a execução.

O leitor exige uma allowlist JSON com layout, nome exato da aba, coordenadas, campo canônico e lista de rótulos esperados. Ele só compara texto de células inlineStr aprovadas; não retorna nem registra o texto lido. O XML da aba é percorrido estruturalmente; para células fora da allowlist, somente a coordenada é verificada para decidir o descarte. Tipo, fórmula e texto dessas células não são extraídos. Fórmulas são bloqueadas. Células que referenciam sharedStrings.xml recebem SHARED_STRING_BLOCKED: o arquivo de strings compartilhadas não é aberto nem percorrido.

Exemplo de configuração:

```json
{
  "version": 1,
  "layouts": {
    "layout_sintetico_v1": {
      "id": "layout_sintetico_v1",
      "sheet": "DOCUMENTAÇÃO CENTRAL",
      "cells": {
        "A1": {
          "field": "company.name",
          "expected_labels": ["Nome da empresa", "Empresa"]
        }
      }
    }
  }
}
```

Execução:

```powershell
php .\tools\ler-rotulos-allowlist.php .\arquivo.xlsx .\allowlist.json layout_sintetico_v1 .\relatorio-allowlist.json
```

O relatório contém somente hash do arquivo, ID do layout, coordenada, campo canônico e status. Não contém nome do arquivo, rótulo bruto ou valor de célula.

**Limitação deliberada:** a primeira versão não resolve strings compartilhadas. Muitos XLSX produzidos pelo Excel usam esse formato; esses campos ficarão bloqueados até uma estratégia adicional ser validada. Não alterar essa regra para facilitar a leitura sem testes de segurança específicos.
