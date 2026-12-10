DELETE FROM device_tokens WHERE revoked_at IS NOT NULL;

DELETE FROM device_tokens
WHERE id NOT IN (SELECT MAX(id) FROM device_tokens GROUP BY user_id, name);

CREATE UNIQUE INDEX device_tokens_user_name_idx ON device_tokens(user_id, name);

CREATE TABLE helper_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    document_id INTEGER NOT NULL REFERENCES documents(id) ON DELETE CASCADE,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT
);

CREATE INDEX helper_grants_lookup_idx ON helper_grants(user_id, document_id, used_at, expires_at);
