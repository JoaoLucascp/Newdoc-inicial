-- Mantém o histórico de auditoria independente do ciclo de vida de usuários/empresas.
-- Isso permite imutabilidade sem impedir exclusões legítimas por FK.
CREATE TABLE audit_logs_immutable_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    action TEXT NOT NULL CHECK (
        action IN ('criacao', 'alteracao', 'exclusao', 'consulta', 'importacao', 'login', 'logout', 'acesso_negado')
    ),
    table_name TEXT NOT NULL,
    record_id INTEGER,
    field_name TEXT,
    old_value TEXT,
    new_value TEXT,
    sensitive_field INTEGER NOT NULL DEFAULT 0 CHECK (sensitive_field IN (0, 1)),
    company_id INTEGER,
    ip_address TEXT,
    user_agent TEXT,
    created_at TEXT NOT NULL,
    CHECK (sensitive_field = 0 OR (old_value IS NULL AND new_value IS NULL))
);
INSERT INTO audit_logs_immutable_new
SELECT id, user_id, action, table_name, record_id, field_name, old_value, new_value,
       sensitive_field, company_id, ip_address, user_agent, created_at
FROM audit_logs;
DROP TABLE audit_logs;
ALTER TABLE audit_logs_immutable_new RENAME TO audit_logs;
CREATE INDEX audit_logs_user_idx ON audit_logs(user_id);
CREATE INDEX audit_logs_company_idx ON audit_logs(company_id);
CREATE INDEX audit_logs_action_idx ON audit_logs(action);
CREATE INDEX audit_logs_created_at_idx ON audit_logs(created_at);
CREATE INDEX audit_logs_table_record_idx ON audit_logs(table_name, record_id);

CREATE TRIGGER audit_logs_prevent_update
BEFORE UPDATE ON audit_logs
BEGIN
    SELECT RAISE(ABORT, 'audit_logs are immutable');
END;

CREATE TRIGGER audit_logs_prevent_delete
BEFORE DELETE ON audit_logs
BEGIN
    SELECT RAISE(ABORT, 'audit_logs are immutable');
END;
