PRAGMA foreign_keys = ON;

CREATE TABLE newvoz_lines (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    company_id INTEGER NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
    phone_number TEXT NOT NULL CHECK (length(trim(phone_number)) > 0),
    extension TEXT,
    carrier TEXT,
    plan TEXT,
    minute_limit INTEGER CHECK (minute_limit IS NULL OR minute_limit >= 0),
    due_date TEXT,
    status TEXT NOT NULL DEFAULT 'ativo' CHECK (status IN ('ativo', 'inativo', 'cancelado')),
    notes TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    updated_by INTEGER REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX newvoz_lines_company_idx ON newvoz_lines(company_id);
CREATE INDEX newvoz_lines_status_idx ON newvoz_lines(status);
CREATE INDEX newvoz_lines_phone_idx ON newvoz_lines(phone_number);