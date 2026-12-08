ALTER TABLE product_variants
    ADD COLUMN recipe_is_complete TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active;

CREATE TABLE inventory_deduction_claims (
    order_reference VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    performed_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (order_reference),
    KEY idx_inventory_deduction_user (performed_by),
    CONSTRAINT fk_inventory_deduction_user
        FOREIGN KEY (performed_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ingredient_movements
    MODIFY movement_type ENUM('restock', 'sale') NOT NULL,
    ADD COLUMN order_reference VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER notes,
    ADD UNIQUE KEY uq_movement_order_ingredient (order_reference, ingredient_id),
    ADD CONSTRAINT fk_movement_deduction_claim
        FOREIGN KEY (order_reference) REFERENCES inventory_deduction_claims (order_reference) ON DELETE RESTRICT;
