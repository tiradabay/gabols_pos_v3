-- M03: measured list access paths; no row/column/business-value changes.
ALTER TABLE cashier_orders
    ADD INDEX idx_cashier_orders_status_created (status, created_at, id),
    ADD INDEX idx_cashier_orders_owner_created (cashier_id, created_at, id);
