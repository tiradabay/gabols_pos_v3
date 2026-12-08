-- Legacy amounts and timestamps are preserved; only their rate snapshot is filled.
ALTER TABLE cashier_orders
    ADD COLUMN tax_rate DECIMAL(5,2) UNSIGNED NULL DEFAULT NULL AFTER subtotal,
    DROP CONSTRAINT chk_cashier_orders_tax,
    ADD CONSTRAINT chk_cashier_orders_tax_rate CHECK (tax_rate IS NULL OR tax_rate <= 100.00),
    ADD CONSTRAINT chk_cashier_orders_tax CHECK (
        (tax_rate IS NULL AND (tax_amount = 0.00 OR tax_amount = ROUND(subtotal * 0.12, 2)))
        OR (tax_rate IS NOT NULL AND tax_amount = ROUND(subtotal * tax_rate / 100, 2))
    );
UPDATE cashier_orders SET tax_rate = CASE WHEN tax_amount = 0.00 THEN 0.00 ELSE 12.00 END, updated_at = updated_at;
ALTER TABLE cashier_orders MODIFY COLUMN tax_rate DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 12.00;
