-- M01: durable restock replay identity; no historical rows are changed.
CREATE TABLE inventory_restock_requests (
    request_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ingredient_id INT UNSIGNED NOT NULL,
    result_movement_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_token),
    UNIQUE KEY uq_restock_request_movement (result_movement_id),
    CONSTRAINT fk_restock_request_actor FOREIGN KEY (actor_user_id) REFERENCES users (id),
    CONSTRAINT fk_restock_request_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
    CONSTRAINT fk_restock_request_movement FOREIGN KEY (result_movement_id) REFERENCES ingredient_movements (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
