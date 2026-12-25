# Mapeamento operacional de planilhas

A especificação do contrato de mapeamento está em `docs/importacao-operacional-mapeamento.md`.

Esta etapa:
- documenta entidades/campos já presentes nas migrations de `main`;
- exclui explicitamente campos de autenticação e infraestrutura sensível;
- define regras de associação, deduplicação, validação e relatórios agregados;
- não cria migrations, tabelas ou colunas;
- não lê planilhas, não abre SQLite e não executa importação;
- não altera nem substitui os PRs #67 e #68.

O desenvolvimento do leitor de rótulos deve respeitar allowlist estrita de células/posições. Não reutilizar o CSV antigo produzido por extração genérica.
