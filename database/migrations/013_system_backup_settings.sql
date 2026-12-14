CREATE TABLE system_backup_settings (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0, 1)),
    frequency TEXT NOT NULL DEFAULT 'daily' CHECK (frequency IN ('daily', 'weekly')),
    days TEXT,
    run_time TEXT NOT NULL DEFAULT '02:00' CHECK (run_time GLOB '[0-1][0-9]:[0-5][0-9]' OR run_time GLOB '2[0-3]:[0-5][0-9]'),
    updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    updated_at TEXT NOT NULL
);

INSERT INTO system_backup_settings (id, enabled, frequency, days, run_time, updated_at)
VALUES (1, 0, 'daily', NULL, '02:00', CURRENT_TIMESTAMP);
