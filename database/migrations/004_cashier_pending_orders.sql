CREATE TABLE cashier_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_reference VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cashier_id INT UNSIGNED NOT NULL,
    status ENUM('Pending', 'Cancelled') NOT NULL DEFAULT 'Pending',
    subtotal DECIMAL(12,2) UNSIGNED NOT NULL,
    total DECIMAL(12,2) UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cashier_orders_reference (order_reference),
    KEY idx_cashier_orders_user_status (cashier_id, status, created_at),
    CONSTRAINT chk_cashier_orders_total CHECK (total = subtotal),
    CONSTRAINT fk_cashier_orders_cashier FOREIGN KEY (cashier_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cashier_order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    variant_id INT UNSIGNED NOT NULL,
    product_name_snapshot VARCHAR(150) NOT NULL,
    product_image_snapshot VARCHAR(255) NULL,
    size_snapshot VARCHAR(20) NOT NULL,
    flavor_snapshot VARCHAR(80) NOT NULL,
    unit_price_snapshot DECIMAL(10,2) UNSIGNED NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL,
    line_total DECIMAL(12,2) UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cashier_order_items_order (order_id, id),
    KEY idx_cashier_order_items_variant (variant_id),
    CONSTRAINT chk_cashier_order_items_quantity CHECK (quantity BETWEEN 1 AND 99),
    CONSTRAINT fk_cashier_order_items_order FOREIGN KEY (order_id) REFERENCES cashier_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_cashier_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cashier_order_item_addons (
    order_item_id BIGINT UNSIGNED NOT NULL,
    addon_id INT UNSIGNED NOT NULL,
    addon_name_snapshot VARCHAR(120) NOT NULL,
    unit_price_snapshot DECIMAL(10,2) UNSIGNED NOT NULL,
    PRIMARY KEY (order_item_id, addon_id),
    KEY idx_cashier_order_item_addons_addon (addon_id),
    CONSTRAINT fk_cashier_order_item_addons_item FOREIGN KEY (order_item_id) REFERENCES cashier_order_items (id) ON DELETE CASCADE,
    CONSTRAINT fk_cashier_order_item_addons_addon FOREIGN KEY (addon_id) REFERENCES addons (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cashier_order_requests (
    request_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_token),
    KEY idx_cashier_order_requests_order (order_id),
    CONSTRAINT fk_cashier_order_requests_order FOREIGN KEY (order_id) REFERENCES cashier_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
