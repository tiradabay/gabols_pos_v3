-- Disable archive-dependent application code before rollback. Metadata removal only.
ALTER TABLE cashier_payments DROP INDEX idx_cashier_payments_archive_age;
ALTER TABLE cashier_orders DROP COLUMN archived_at, DROP COLUMN is_archived;
