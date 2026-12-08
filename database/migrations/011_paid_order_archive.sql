-- Paid status and all financial values remain unchanged. Apply explicitly after backup.
ALTER TABLE cashier_orders
    ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER is_archived;

ALTER TABLE cashier_payments
    ADD INDEX idx_cashier_payments_archive_age (status, verified_at, created_at, order_id);
