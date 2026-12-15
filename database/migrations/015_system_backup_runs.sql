CREATE TABLE system_backup_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at TEXT NOT NULL,
    completed_at TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('success', 'failure')),
    filename TEXT,
    size_bytes INTEGER CHECK (size_bytes IS NULL OR size_bytes >= 0),
    duration_ms INTEGER NOT NULL CHECK (duration_ms >= 0),
    error_message TEXT,
    source_mode TEXT NOT NULL CHECK (source_mode IN ('manual', 'scheduled', 'cli')),
    CHECK (
        (status = 'success' AND filename IS NOT NULL AND size_bytes IS NOT NULL AND error_message IS NULL)
        OR (status = 'failure' AND error_message IS NOT NULL)
    )
);

CREATE INDEX idx_system_backup_runs_started_at
    ON system_backup_runs (started_at DESC);

CREATE INDEX idx_system_backup_runs_status
    ON system_backup_runs (status, started_at DESC);
