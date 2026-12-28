# Importação inicial de empresas a partir do manifesto NewDOC

## Escopo

Esta rotina importa somente registros da tabela \`companies\`. Ela não importa planilhas, documentos, credenciais, dados Newsic, Newbot ou Newvoz. Fontes desses três serviços são usadas apenas como evidência de que o candidato veio de um serviço conhecido.

Somente fontes \`newsic\` e \`newbot\` são aceitas nesta fase. \`newvoz\` e quaisquer outros serviços são ignorados e contabilizados no relatório.

## Regra de identidade

A chave é o nome normalizado: minúsculas, remoção de acentos, pontuação convertida em separador e espaços consecutivos reduzidos. Os tokens de filial/unidade continuam na chave. Portanto, nomes como \`ACME - Vila Velha\` e \`Acme Vila Velha\` consolidam, enquanto \`ACME - Vitória\` permanece separado.

A rotina ignora nome vazio e o título genérico \`MODELO PADRÃO DA DOCUMENTAÇÃO\`. Se mais de uma empresa existente no banco corresponder à mesma chave, o candidato é marcado como ambíguo e \`--apply\` é bloqueado. Não há atualização de empresas existentes: somente novos nomes são inseridos.

## Segurança e execução

O padrão é dry-run e abre o SQLite com \`SQLITE_OPEN_READONLY\`:

\`\`\`powershell
php bin/import-companies.php --manifest="C:\\caminho\\manifesto-importacao-newdoc.json" --report="C:\\caminho\\relatorio-importacao-companies.json"
\`\`\`

O relatório não contém valores de células nem credenciais. Contém nomes de empresa, nomes de arquivo, tipo de serviço, avisos e classificações.

Após revisar o relatório, uma execução de gravação futura (não executar sem aprovação explícita) pode usar:

\`\`\`powershell
php bin/import-companies.php --manifest="C:\\caminho\\manifesto-aprovado.json" --report="C:\\caminho\\relatorio-apply.json" --apply
\`\`\`

O modo \`--apply\` exige ausência de ambiguidades, cria e valida backup SQLite antes de gravar, reconsulta empresas dentro de transação imediata e aborta se o conjunto de novos cadastros tiver mudado desde o planejamento. Insere somente \`name\`, \`contract_status='inexistente'\` e timestamps; os demais campos permanecem vazios. A revalidação compara o conjunto completo de chaves normalizadas e nomes de inserção sob \`BEGIN IMMEDIATE\`; uma alteração de conteúdo, mesmo que preserve a quantidade de candidatos, aborta a operação. A execução usa backup do SQLite (\`BackupService::create(false, 'cli')\`): os documentos \`.enc\` não são copiados porque a operação altera apenas \`companies\`; esse backup não substitui o backup integral previsto para mudanças que afetem documentos. O relatório é reservado por criação exclusiva antes de iniciar o backup ou qualquer escrita no banco. O diretório e todos os seus componentes são verificados contra links simbólicos e traversal; arquivos preexistentes são recusados. Se a operação falhar, o arquivo reservado é removido. A deduplicação por chave normalizada torna a rotina idempotente em reexecuções.

## Limitações conhecidas do manifesto atual

O manifesto é um dry-run antigo cuja regra declarada agrupava títulos internos exatamente iguais. Ele não contém data confiável de modificação por arquivo/registro para escolher a fonte mais recente. Como esta primeira fase não importa campos de negócio nem serviços, a data não é usada para decidir a identidade ou sobrescrever cadastro. Candidatos que exigem deduplicação além do nome normalizado ou correspondência manual devem ser revisados no relatório.

## Testes

A suíte \`tests/company_import_planner.php\` cobre consolidação entre serviços, preservação de filiais/unidades, título genérico, serviço desconhecido, correspondência com empresas existentes, revalidação de identidades diferentes com a mesma contagem e bloqueio de homônimos ambíguos.

A suíte \`tests/company_import_integration.php\` executa o comando real contra SQLite e diretórios temporários. Cobre backup anterior à gravação, validação de integridade do backup, rollback após falha de insert, revalidação concorrente com a mesma contagem e candidatos diferentes, bloqueio de ambiguidades, ausência de backup sem candidatos para criar, não sobrescrita de relatórios e rejeição de links simbólicos nos componentes do caminho.
