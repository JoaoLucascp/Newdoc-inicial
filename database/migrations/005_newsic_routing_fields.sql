CREATE TABLE newsic_routings_without_ipo (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    newsic_instance_id INTEGER NOT NULL REFERENCES newsic_instances(id) ON DELETE CASCADE,
    number TEXT,
    name TEXT,
    forwarding TEXT,
    recording TEXT,
    destination TEXT,
    notes TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

INSERT INTO newsic_routings_without_ipo
    (id, newsic_instance_id, number, name, forwarding, recording, destination, notes, created_at, updated_at)
SELECT id, newsic_instance_id, number, name, forwarding, recording, destination, notes, created_at, updated_at
FROM newsic_routings;

DROP TABLE newsic_routings;
ALTER TABLE newsic_routings_without_ipo RENAME TO newsic_routings;
CREATE INDEX newsic_routings_instance_idx ON newsic_routings(newsic_instance_id);

UPDATE newsic_routings
SET forwarding = CASE
    WHEN lower(trim(forwarding)) IN ('sim', 's', 'yes', 'y', '1', 'true') THEN 'sim'
    WHEN lower(trim(forwarding)) IN ('nao', 'não', 'n', 'no', '0', 'false') THEN 'nao'
    ELSE forwarding
END
WHERE forwarding IS NOT NULL;

UPDATE newsic_routings
SET recording = CASE
    WHEN lower(trim(recording)) IN ('sim', 's', 'yes', 'y', '1', 'true') THEN 'sim'
    WHEN lower(trim(recording)) IN ('nao', 'não', 'n', 'no', '0', 'false') THEN 'nao'
    ELSE recording
END
WHERE recording IS NOT NULL;
