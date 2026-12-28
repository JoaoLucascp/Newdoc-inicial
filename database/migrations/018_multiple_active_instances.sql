-- Permite múltiplas instâncias ativas Newsic e Newbot por empresa.
-- Os índices comuns por company_id permanecem; somente a unicidade parcial é removida.
DROP INDEX IF EXISTS newsic_instances_one_active_per_company_idx;
DROP INDEX IF EXISTS newbot_instances_one_active_per_company_idx;
