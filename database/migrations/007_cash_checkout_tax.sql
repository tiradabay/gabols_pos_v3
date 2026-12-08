-- Preserve historical order amounts with a zero-tax snapshot.
ALTER TABLE cashier_orders
    DROP CONSTRAINT chk_cashier_orders_total,
    ADD COLUMN tax_amount DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER subtotal,
    ADD CONSTRAINT chk_cashier_orders_total CHECK (total = subtotal + tax_amount),
    ADD CONSTRAINT chk_cashier_orders_tax CHECK (tax_amount = 0.00 OR tax_amount = ROUND(subtotal * 0.12, 2));
