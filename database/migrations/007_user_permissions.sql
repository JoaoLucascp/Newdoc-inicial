ALTER TABLE users ADD COLUMN can_reveal_secrets INTEGER NOT NULL DEFAULT 0 CHECK (can_reveal_secrets IN (0, 1));
ALTER TABLE users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0, 1));

UPDATE users SET can_reveal_secrets = 1 WHERE role IN ('admin', 'technician');

CREATE TABLE user_permissions (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    module TEXT NOT NULL CHECK (module IN ('companies', 'newsic', 'newbot', 'newvoz', 'documents', 'audit')),
    can_view INTEGER NOT NULL DEFAULT 0 CHECK (can_view IN (0, 1)),
    can_add INTEGER NOT NULL DEFAULT 0 CHECK (can_add IN (0, 1)),
    can_edit INTEGER NOT NULL DEFAULT 0 CHECK (can_edit IN (0, 1)),
    can_delete INTEGER NOT NULL DEFAULT 0 CHECK (can_delete IN (0, 1)),
    updated_at TEXT NOT NULL,
    PRIMARY KEY (user_id, module)
);

INSERT INTO user_permissions (user_id, module, can_view, can_add, can_edit, can_delete, updated_at)
SELECT u.id,
       m.name,
       CASE WHEN m.name = 'audit' THEN (CASE WHEN u.role IN ('admin', 'technician') THEN 1 ELSE 0 END) ELSE 1 END,
       CASE WHEN m.name <> 'audit' AND u.role IN ('admin', 'technician') THEN 1 ELSE 0 END,
       CASE WHEN m.name <> 'audit' AND u.role IN ('admin', 'technician') THEN 1 ELSE 0 END,
       CASE WHEN m.name <> 'audit' AND u.role IN ('admin', 'technician') THEN 1 ELSE 0 END,
       strftime('%Y-%m-%d %H:%M:%S', 'now', 'localtime')
FROM users u
CROSS JOIN (
    SELECT 'companies' AS name
    UNION ALL SELECT 'newsic'
    UNION ALL SELECT 'newbot'
    UNION ALL SELECT 'newvoz'
    UNION ALL SELECT 'documents'
    UNION ALL SELECT 'audit'
) m;
