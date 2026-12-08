-- H4: apply only after explicit approval. No existing credential or financial value is rewritten.
ALTER TABLE users ADD COLUMN auth_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER is_active;
