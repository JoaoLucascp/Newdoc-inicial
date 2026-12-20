ALTER TABLE newvoz_lines ADD COLUMN channels INTEGER
    CHECK (channels IS NULL OR channels >= 0);
ALTER TABLE newvoz_lines ADD COLUMN portability_scheduled_at TEXT;
ALTER TABLE newvoz_lines ADD COLUMN trunk_number TEXT;
ALTER TABLE newvoz_lines ADD COLUMN sip_server TEXT;
ALTER TABLE newvoz_lines ADD COLUMN sip_port INTEGER
    CHECK (sip_port IS NULL OR sip_port BETWEEN 1 AND 65535);
ALTER TABLE newvoz_lines ADD COLUMN sip_login TEXT;
ALTER TABLE newvoz_lines ADD COLUMN sip_password_encrypted TEXT;
ALTER TABLE newvoz_lines ADD COLUMN primary_codec TEXT;
ALTER TABLE newvoz_lines ADD COLUMN secondary_codec TEXT;
ALTER TABLE newvoz_lines ADD COLUMN ported_numbers TEXT;
