ALTER TABLE cashier_orders
    MODIFY status ENUM('Pending', 'Cancelled', 'Paid') NOT NULL DEFAULT 'Pending';

CREATE TABLE cashier_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    cashier_id INT UNSIGNED NOT NULL,
    method ENUM('Cash', 'GCash') NOT NULL,
    amount DECIMAL(12,2) UNSIGNED NOT NULL,
    cash_received DECIMAL(12,2) UNSIGNED NULL,
    change_due DECIMAL(12,2) UNSIGNED NULL,
    gcash_reference VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status ENUM('PendingVerification', 'Successful', 'Rejected') NOT NULL,
    active_order_id BIGINT UNSIGNED NULL,
    successful_order_id BIGINT UNSIGNED NULL,
    request_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    verified_by INT UNSIGNED NULL,
    verified_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cashier_payments_request_token (request_token),
    UNIQUE KEY uq_cashier_payments_gcash_reference (gcash_reference),
    UNIQUE KEY uq_cashier_payments_active_order (active_order_id),
    UNIQUE KEY uq_cashier_payments_successful_order (successful_order_id),
    KEY idx_cashier_payments_order (order_id, created_at, id),
    KEY idx_cashier_payments_status (method, status, created_at),
    CONSTRAINT chk_cashier_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_cashier_payments_method_fields CHECK (
        (method = 'Cash' AND status = 'Successful'
         AND cash_received IS NOT NULL AND change_due IS NOT NULL
         AND change_due = cash_received - amount AND gcash_reference IS NULL)
        OR
        (method = 'GCash' AND cash_received IS NULL AND change_due IS NULL
         AND gcash_reference IS NOT NULL)
    ),
    CONSTRAINT chk_cashier_payments_order_state CHECK (
        (status = 'PendingVerification'
         AND active_order_id = order_id AND successful_order_id IS NULL
         AND verified_by IS NULL AND verified_at IS NULL)
        OR
        (status = 'Successful'
         AND active_order_id IS NULL AND successful_order_id = order_id
         AND ((method = 'Cash' AND verified_by IS NULL AND verified_at IS NULL)
              OR (method = 'GCash' AND verified_by IS NOT NULL AND verified_at IS NOT NULL)))
        OR
        (status = 'Rejected'
         AND active_order_id IS NULL AND successful_order_id IS NULL
         AND verified_by IS NOT NULL AND verified_at IS NOT NULL)
    ),
    CONSTRAINT fk_cashier_payments_order FOREIGN KEY (order_id) REFERENCES cashier_orders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cashier_payments_cashier FOREIGN KEY (cashier_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cashier_payments_active_order FOREIGN KEY (active_order_id) REFERENCES cashier_orders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cashier_payments_successful_order FOREIGN KEY (successful_order_id) REFERENCES cashier_orders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cashier_payments_verifier FOREIGN KEY (verified_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
