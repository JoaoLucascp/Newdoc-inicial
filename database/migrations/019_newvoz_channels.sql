ALTER TABLE newvoz_lines ADD COLUMN channels INTEGER
    CHECK (channels IS NULL OR channels >= 0);
