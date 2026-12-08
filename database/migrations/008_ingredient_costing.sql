-- Additive costing schema. Existing stock and historic payments keep unknown costs (NULL).
ALTER TABLE ingredients ADD COLUMN average_unit_cost DECIMAL(28,12) UNSIGNED NULL DEFAULT NULL;
ALTER TABLE ingredient_movements
    ADD COLUMN purchase_cost DECIMAL(20,2) UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN unit_cost DECIMAL(28,12) UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN total_cost DECIMAL(44,15) UNSIGNED NULL DEFAULT NULL;
ALTER TABLE inventory_deduction_claims
    ADD COLUMN ingredient_cost DECIMAL(44,15) UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN cost_recorded_at TIMESTAMP NULL DEFAULT NULL;
CREATE TABLE ingredient_cost_adjustments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ingredient_id INT UNSIGNED NOT NULL,
    stock_quantity DECIMAL(12,3) UNSIGNED NOT NULL,
    previous_unit_cost DECIMAL(28,12) UNSIGNED NULL,
    new_unit_cost DECIMAL(28,12) UNSIGNED NULL,
    stock_value DECIMAL(20,2) UNSIGNED NOT NULL,
    performed_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cost_adjustment_ingredient (ingredient_id, created_at),
    CONSTRAINT fk_cost_adjustment_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients(id),
    CONSTRAINT fk_cost_adjustment_user FOREIGN KEY (performed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
