# Leitor controlado de rótulos XLSX

## Segurança por padrão

O leitor não é um extrator de cabeçalhos genérico. Ele recebe um layout aprovado e compara somente coordenadas declaradas na allowlist. O texto lido existe apenas em memória durante a comparação; não é retornado, impresso ou persistido.

Não conecta ao SQLite e não tem modo de apply.

## Allowlist

Estrutura mínima:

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

Regras:
- ID do layout deve ser estável e explícito.
- Nome da aba é exato.
- Coordenadas A1 devem ser explícitas; intervalos ou curingas não são aceitos.
- Campo canônico deve ser um identificador lógico, não um nome de célula livre.
- Cada coordenada deve ter uma lista pequena de rótulos genéricos esperados.
- Campos e rótulos ligados a senhas, tokens, logins, IPs, portas, DNS, gateways, proxies, links privados e chaves são rejeitados pela validação da allowlist.
- Não incluir dados de empresas, pessoas, credenciais ou valores reais na allowlist.

## Execução

```powershell
php .\\tools\\ler-rotulos-allowlist.php .\\arquivo.xlsx .\\allowlist.json layout_sintetico_v1 .\\relatorio-allowlist.json
```

O último argumento é opcional; sem ele, o relatório agregado vai para stdout em JSON. O JSON contém:
- hash SHA-256 do arquivo;
- ID do layout;
- coordenadas aprovadas;
- campo canônico;
- status: MATCH, LABEL_MISMATCH, MISSING, SHARED_STRING_BLOCKED, FORMULA_BLOCKED ou status técnico de bloqueio.

Nunca contém texto de célula ou nome do arquivo.

## Limitações deliberadas

- Apenas XLSX; não processa XLS legado.
- Apenas strings inline (tipo inlineStr) são comparadas.
- xl/sharedStrings.xml nunca é aberto. Células do tipo s retornam SHARED_STRING_BLOCKED.
- Fórmulas são bloqueadas.
- XML externo/DOCTYPE é bloqueado; parsing usa LIBXML_NONET.
- Limites: 8 MiB para metadados e 128 MiB para XML de worksheet.
- No máximo 200 coordenadas por layout e 12 rótulos esperados por coordenada.

A limitação de shared strings é intencional. Não remova sem desenho de segurança e testes sintéticos que provem que valores não aprovados não são extraídos nem persistidos.

## Testes

```powershell
php .\\tests\\import_label_allowlist.php
php .\\tests\\run.php
```

A suíte sintética valida correspondência, mismatch, coordenada ausente, célula fora da allowlist, fórmula, shared string e ausência de valores-canário no relatório.
