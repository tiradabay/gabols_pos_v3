-- Restore the previous auth code before removing this column. This does not restore invalidated sessions.
ALTER TABLE users DROP COLUMN auth_version;
