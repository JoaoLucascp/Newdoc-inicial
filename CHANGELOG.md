# Changelog

## 2027-01-02 — Regra global de visualização de credenciais

- Administradores passam a visualizar automaticamente as credenciais protegidas de Newsic e Newbot, sem ação no olho.
- Demais usuários dependem da opção individual `can_reveal_secrets`, inicialmente desativada para novas contas, e da permissão `Visualizar` no módulo correspondente.
- As credenciais são carregadas por POST autenticado e auditado; não são inseridas no HTML inicial nem registradas na auditoria.
- Incluída a credencial de supervisor Newbot no endpoint compartilhado.
- Newvoz permanece sem credenciais armazenadas no schema atual; a regra ficará pronta para quando existirem credenciais nesse módulo.


## 2026-12-31 — Entrega concluída

### Newbot — senha de atendentes (migration 019)

- Adicionado o campo `password_encrypted` em `newbot_attendants`, preservando `notes`.
- Senha armazenada criptografada e mascarada na interface.
- Edição sem nova senha preserva a credencial existente.
- Auditoria não registra senha em texto puro.
- Validação de banco e fluxo funcional concluída; checklist integralmente aprovado em 2026-12-31.

## Em desenvolvimento

### Múltiplas instâncias ativas por empresa

- Regra de negócio: cada empresa pode ter múltiplas instâncias Newsic e múltiplas instâncias Newbot ativas ao mesmo tempo.
- A migration `018_multiple_active_instances.sql` remove as restrições de unicidade parcial por empresa; registros dependentes continuam isolados pelo ID da instância.
- Controladores deixam de tratar a antiga restrição de uma instância ativa por empresa como conflito de negócio.

### Ações granulares em Newsic e Newbot

- Adicionar, editar e excluir passam a ser conferidos separadamente nos controladores e nas rotas; o endpoint que grava registros exige Adicionar para criar e Editar para alterar.
- Botões e campos de Newsic e Newbot seguem a ação exata (novo, salvar, editar e excluir).
- Tentativas negadas em Newsic e Newbot são registradas na auditoria como `acesso_negado`, sem valores e sem senhas.
- Nova suíte `tests/action_permissions.php`.
- Visualizar passa a bastar para consultar os dados técnicos de Newsic e Newbot, em modo leitura.
- O ícone de revelar senha passa a depender só da opção de revelar credenciais (antes dependia de qualquer permissão de escrita).
- No Newbot, o usuário só com Visualizar e com a opção de revelar passa a ter o olho de revelar senha dentro do campo Senha da tabela, como no Newsic.

### Usuários e permissões

- Gestão de usuários em **Configurações > Usuários** (somente `admin`): resumo, busca, filtros por perfil e status, paginação, último acesso, criação, edição, ativação/desativação e redefinição manual de senha com indicador de força.
- Matriz de permissões por módulo (Empresas, Newsic, Newbot, Newvoz, Documentos e Auditoria) com Visualizar, Adicionar, Editar e Excluir, com predefinição pelo perfil ajustável no formulário.
- `Auth::can()`, `Permissions` e `RouteGuard` aplicam as permissões nas rotas, controladores, menu e botões principais.
- Opções por usuário: poder visualizar senhas e credenciais sensíveis e exigir alteração de senha no próximo login (tela `/senha`).
- Sessão sincronizada com o banco a cada requisição: desativação, mudança de perfil e revogação de permissões valem sem novo login.
- Proteções: ninguém desativa o próprio usuário e o último administrador ativo não é desativado nem rebaixado.
- Migration `007_user_permissions.sql`: usuários existentes recebem permissões equivalentes ao comportamento anterior.
- Auditoria de criação, campos alterados, permissões por módulo e redefinição de senha, sem valores e sem senhas.

### Newsic

- Abas, grades editáveis de ramais, troncos, direcionamentos e opções de URA, e redes em cards.
- Importação de ramais em lote por CSV com prévia protegida; exclusão em lote com confirmação e auditoria.
- Exportação da ficha técnica em CSV e PDF, com seleção de seções e senhas mascaradas.
- Migrations `005` (roteamento) e `006` (detalhes de rede).
- Unificação do JavaScript e da view de grades e exclusão (PRs #47 a #51), sem mudança de comportamento.

### Newbot

- Página única da instância com tabelas e pop-ups de cadastro, ID textual, link de acesso, supervisores e hora de ativação (migration `004`).
- Criação da instância com registros filhos em transação única; exclusão de registros com confirmação e auditoria.

### Auditoria e geral

- Busca única da auditoria por usuário, ação, registro, campo e empresa, com paginação.
- Consulta auditada de credenciais, sob demanda.
- Tela de Configurações com modo da barra lateral (automático ou manual).
- Módulo Newsic/IPBX e módulo Newbot iniciais, com credenciais criptografadas e auditoria sem valores sensíveis (Fases 2 e 3).

## 1.0.0 - 2026-11-16

- Estrutura MVC PHP 8.3 com rotas web e migrations SQLite.
- Autenticação por sessão, hash de senha, CSRF e limitação de tentativas.
- Cadastro, edição, listagem, busca e filtros de empresas, permitindo homônimos.
- Acervo de documentos com status manual, hash SHA-256 e armazenamento criptografado.
- Mapeamento de campos e auditoria preparados no schema; sem importação automática.
- Criptografia de credenciais com Sodium e chave externa ao banco e ao código.
- Layout responsivo em português, documentação e backup SQLite.
