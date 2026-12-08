-- Approved MariaDB 10.4 schema through 016_role_management; no business data.

CREATE TABLE `addon_categories` (
  `addon_id` int(10) unsigned NOT NULL,
  `category_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`addon_id`,`category_id`),
  KEY `fk_addon_categories_category` (`category_id`),
  CONSTRAINT `fk_addon_categories_addon` FOREIGN KEY (`addon_id`) REFERENCES `addons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_addon_categories_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `addon_ingredients` (
  `addon_id` int(10) unsigned NOT NULL,
  `ingredient_id` int(10) unsigned NOT NULL,
  `quantity_per_serving` decimal(12,3) unsigned NOT NULL,
  PRIMARY KEY (`addon_id`,`ingredient_id`),
  KEY `fk_addon_ingredients_ingredient` (`ingredient_id`),
  CONSTRAINT `fk_addon_ingredients_addon` FOREIGN KEY (`addon_id`) REFERENCES `addons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_addon_ingredients_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `ingredients` (`id`),
  CONSTRAINT `chk_addon_ingredients_positive` CHECK (`quantity_per_serving` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `addon_products` (
  `addon_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`addon_id`,`product_id`),
  KEY `fk_addon_products_product` (`product_id`),
  CONSTRAINT `fk_addon_products_addon` FOREIGN KEY (`addon_id`) REFERENCES `addons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_addon_products_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `addons` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `price` decimal(10,2) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_addons_name` (`name`),
  KEY `idx_addons_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cashier_order_item_addons` (
  `order_item_id` bigint(20) unsigned NOT NULL,
  `addon_id` int(10) unsigned NOT NULL,
  `addon_name_snapshot` varchar(120) NOT NULL,
  `unit_price_snapshot` decimal(10,2) unsigned NOT NULL,
  PRIMARY KEY (`order_item_id`,`addon_id`),
  KEY `idx_cashier_order_item_addons_addon` (`addon_id`),
  CONSTRAINT `fk_cashier_order_item_addons_addon` FOREIGN KEY (`addon_id`) REFERENCES `addons` (`id`),
  CONSTRAINT `fk_cashier_order_item_addons_item` FOREIGN KEY (`order_item_id`) REFERENCES `cashier_order_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cashier_order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `variant_id` int(10) unsigned NOT NULL,
  `product_name_snapshot` varchar(150) NOT NULL,
  `product_image_snapshot` varchar(255) DEFAULT NULL,
  `size_snapshot` varchar(20) NOT NULL,
  `flavor_snapshot` varchar(80) NOT NULL,
  `unit_price_snapshot` decimal(10,2) unsigned NOT NULL,
  `quantity` smallint(5) unsigned NOT NULL,
  `line_total` decimal(12,2) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_cashier_order_items_order` (`order_id`,`id`),
  KEY `idx_cashier_order_items_variant` (`variant_id`),
  CONSTRAINT `fk_cashier_order_items_order` FOREIGN KEY (`order_id`) REFERENCES `cashier_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cashier_order_items_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`),
  CONSTRAINT `chk_cashier_order_items_quantity` CHECK (`quantity` between 1 and 99)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cashier_order_requests` (
  `request_token` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`request_token`),
  KEY `idx_cashier_order_requests_order` (`order_id`),
  CONSTRAINT `fk_cashier_order_requests_order` FOREIGN KEY (`order_id`) REFERENCES `cashier_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cashier_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_reference` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `cashier_id` int(10) unsigned NOT NULL,
  `status` enum('Pending','Cancelled','Paid') NOT NULL DEFAULT 'Pending',
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `archived_at` datetime DEFAULT NULL,
  `subtotal` decimal(12,2) unsigned NOT NULL,
  `tax_rate` decimal(5,2) unsigned NOT NULL DEFAULT 12.00,
  `tax_amount` decimal(12,2) unsigned NOT NULL DEFAULT 0.00,
  `total` decimal(12,2) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cashier_orders_reference` (`order_reference`),
  KEY `idx_cashier_orders_user_status` (`cashier_id`,`status`,`created_at`),
  KEY `idx_cashier_orders_status_created` (`status`,`created_at`,`id`),
  KEY `idx_cashier_orders_owner_created` (`cashier_id`,`created_at`,`id`),
  CONSTRAINT `fk_cashier_orders_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_cashier_orders_total` CHECK (`total` = `subtotal` + `tax_amount`),
  CONSTRAINT `chk_cashier_orders_tax_rate` CHECK (`tax_rate` is null or `tax_rate` <= 100.00),
  CONSTRAINT `chk_cashier_orders_tax` CHECK (`tax_rate` is null and (`tax_amount` = 0.00 or `tax_amount` = round(`subtotal` * 0.12,2)) or `tax_rate` is not null and `tax_amount` = round(`subtotal` * `tax_rate` / 100,2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cashier_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `cashier_id` int(10) unsigned NOT NULL,
  `method` enum('Cash','GCash') NOT NULL,
  `amount` decimal(12,2) unsigned NOT NULL,
  `cash_received` decimal(12,2) unsigned DEFAULT NULL,
  `change_due` decimal(12,2) unsigned DEFAULT NULL,
  `gcash_reference` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `status` enum('PendingVerification','Successful','Rejected') NOT NULL,
  `active_order_id` bigint(20) unsigned DEFAULT NULL,
  `successful_order_id` bigint(20) unsigned DEFAULT NULL,
  `request_token` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cashier_payments_request_token` (`request_token`),
  UNIQUE KEY `uq_cashier_payments_gcash_reference` (`gcash_reference`),
  UNIQUE KEY `uq_cashier_payments_active_order` (`active_order_id`),
  UNIQUE KEY `uq_cashier_payments_successful_order` (`successful_order_id`),
  KEY `idx_cashier_payments_order` (`order_id`,`created_at`,`id`),
  KEY `idx_cashier_payments_status` (`method`,`status`,`created_at`),
  KEY `fk_cashier_payments_cashier` (`cashier_id`),
  KEY `fk_cashier_payments_verifier` (`verified_by`),
  KEY `idx_cashier_payments_archive_age` (`status`,`verified_at`,`created_at`,`order_id`),
  CONSTRAINT `fk_cashier_payments_active_order` FOREIGN KEY (`active_order_id`) REFERENCES `cashier_orders` (`id`),
  CONSTRAINT `fk_cashier_payments_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_cashier_payments_order` FOREIGN KEY (`order_id`) REFERENCES `cashier_orders` (`id`),
  CONSTRAINT `fk_cashier_payments_successful_order` FOREIGN KEY (`successful_order_id`) REFERENCES `cashier_orders` (`id`),
  CONSTRAINT `fk_cashier_payments_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_cashier_payments_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_cashier_payments_method_fields` CHECK (`method` = 'Cash' and `status` = 'Successful' and `cash_received` is not null and `change_due` is not null and `change_due` = `cash_received` - `amount` and `gcash_reference` is null or `method` = 'GCash' and `cash_received` is null and `change_due` is null and `gcash_reference` is not null),
  CONSTRAINT `chk_cashier_payments_order_state_v2` CHECK (coalesce(`status` = 'PendingVerification' and `method` = 'GCash' and `active_order_id` is not null and `active_order_id` = `order_id` and `successful_order_id` is null and `verified_by` is null and `verified_at` is null or `status` = 'Successful' and `active_order_id` is null and `successful_order_id` is not null and `successful_order_id` = `order_id` and (`method` = 'Cash' and `verified_by` is null and `verified_at` is null or `method` = 'GCash' and `verified_by` is not null and `verified_at` is not null) or `status` = 'Rejected' and `method` = 'GCash' and `active_order_id` is null and `successful_order_id` is null and `verified_by` is not null and `verified_at` is not null,0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `categories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_name` (`name`),
  KEY `idx_categories_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ingredient_cost_adjustments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ingredient_id` int(10) unsigned NOT NULL,
  `stock_quantity` decimal(12,3) unsigned NOT NULL,
  `previous_unit_cost` decimal(28,12) unsigned DEFAULT NULL,
  `new_unit_cost` decimal(28,12) unsigned DEFAULT NULL,
  `stock_value` decimal(20,2) unsigned NOT NULL,
  `performed_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_cost_adjustment_ingredient` (`ingredient_id`,`created_at`),
  KEY `fk_cost_adjustment_user` (`performed_by`),
  CONSTRAINT `fk_cost_adjustment_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `ingredients` (`id`),
  CONSTRAINT `fk_cost_adjustment_user` FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ingredient_movements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ingredient_id` int(10) unsigned NOT NULL,
  `movement_type` enum('restock','sale') NOT NULL,
  `quantity` decimal(12,3) unsigned NOT NULL,
  `quantity_after` decimal(12,3) unsigned NOT NULL,
  `performed_by` int(10) unsigned NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `order_reference` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `purchase_cost` decimal(20,2) unsigned DEFAULT NULL,
  `unit_cost` decimal(28,12) unsigned DEFAULT NULL,
  `total_cost` decimal(44,15) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_movement_order_ingredient` (`order_reference`,`ingredient_id`),
  KEY `idx_movements_ingredient_created` (`ingredient_id`,`created_at`),
  KEY `idx_movements_user` (`performed_by`),
  CONSTRAINT `fk_movement_deduction_claim` FOREIGN KEY (`order_reference`) REFERENCES `inventory_deduction_claims` (`order_reference`),
  CONSTRAINT `fk_movements_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `ingredients` (`id`),
  CONSTRAINT `fk_movements_user` FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_movement_quantity_positive` CHECK (`quantity` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ingredients` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `unit` varchar(30) NOT NULL,
  `current_quantity` decimal(12,3) unsigned NOT NULL DEFAULT 0.000,
  `minimum_quantity` decimal(12,3) unsigned NOT NULL DEFAULT 0.000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `average_unit_cost` decimal(28,12) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ingredients_name` (`name`),
  KEY `idx_ingredients_stock` (`is_active`,`current_quantity`,`minimum_quantity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inventory_deduction_claims` (
  `order_reference` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `performed_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `ingredient_cost` decimal(44,15) unsigned DEFAULT NULL,
  `cost_recorded_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`order_reference`),
  KEY `idx_inventory_deduction_user` (`performed_by`),
  CONSTRAINT `fk_inventory_deduction_user` FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inventory_restock_requests` (
  `request_token` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `session_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `payload_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `ingredient_id` int(10) unsigned NOT NULL,
  `result_movement_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`request_token`),
  UNIQUE KEY `uq_restock_request_movement` (`result_movement_id`),
  KEY `fk_restock_request_actor` (`actor_user_id`),
  KEY `fk_restock_request_ingredient` (`ingredient_id`),
  CONSTRAINT `fk_restock_request_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_restock_request_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `ingredients` (`id`),
  CONSTRAINT `fk_restock_request_movement` FOREIGN KEY (`result_movement_id`) REFERENCES `ingredient_movements` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_otps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `purpose` enum('email_verification','password_reset') NOT NULL DEFAULT 'password_reset',
  `otp_hmac` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at` datetime NOT NULL,
  `incorrect_attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `is_consumed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_password_reset_otps_user_active` (`user_id`,`is_consumed`,`expires_at`),
  KEY `idx_password_reset_otps_expires_at` (`expires_at`),
  KEY `idx_password_reset_otps_user_purpose_active` (`user_id`,`purpose`,`is_consumed`,`expires_at`),
  CONSTRAINT `fk_password_reset_otps_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_password_reset_otps_incorrect_attempts` CHECK (`incorrect_attempts` between 0 and 5),
  CONSTRAINT `chk_password_reset_otps_is_consumed` CHECK (`is_consumed` in (0,1)),
  CONSTRAINT `chk_password_reset_otps_purpose` CHECK (`purpose` in ('email_verification','password_reset'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_rate_limits` (
  `operation` enum('email_verification_request','email_verification_verify','password_reset_request','password_reset_verify') NOT NULL,
  `scope` enum('account','ip') NOT NULL,
  `key_hmac` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `window_started_at` datetime NOT NULL,
  `attempt_count` int(10) unsigned NOT NULL DEFAULT 0,
  `blocked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`operation`,`scope`,`key_hmac`),
  KEY `idx_password_reset_rate_limits_blocked_until` (`blocked_until`),
  KEY `idx_password_reset_rate_limits_updated_at` (`updated_at`),
  CONSTRAINT `chk_password_reset_rate_limits_operation` CHECK (`operation` in ('email_verification_request','email_verification_verify','password_reset_request','password_reset_verify')),
  CONSTRAINT `chk_password_reset_rate_limits_scope` CHECK (`scope` in ('account','ip')),
  CONSTRAINT `chk_password_reset_rate_limits_attempt_count` CHECK (`attempt_count` <= 1000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `product_variants` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `size` varchar(20) NOT NULL DEFAULT '',
  `flavor` varchar(80) NOT NULL DEFAULT '',
  `price` decimal(10,2) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `recipe_is_complete` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_variant_combination` (`product_id`,`size`,`flavor`),
  KEY `idx_variants_active_product` (`product_id`,`is_active`),
  CONSTRAINT `fk_variants_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `products` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `base_price` decimal(10,2) unsigned NOT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_products_category` (`category_id`),
  KEY `idx_products_active_name` (`is_active`,`name`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `recipes` (
  `variant_id` int(10) unsigned NOT NULL,
  `ingredient_id` int(10) unsigned NOT NULL,
  `quantity_per_serving` decimal(12,3) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`variant_id`,`ingredient_id`),
  KEY `fk_recipes_ingredient` (`ingredient_id`),
  CONSTRAINT `fk_recipes_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `ingredients` (`id`),
  CONSTRAINT `fk_recipes_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`),
  CONSTRAINT `chk_recipes_positive` CHECK (`quantity_per_serving` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `roles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `slug` varchar(40) NOT NULL,
  `permissions` text NOT NULL,
  `scope` enum('all','own') NOT NULL DEFAULT 'all',
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_name` (`name`),
  UNIQUE KEY `uq_roles_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `full_name` varchar(150) NOT NULL,
  `username` varchar(80) NOT NULL,
  `recovery_email` varchar(254) DEFAULT NULL,
  `recovery_email_verified_at` datetime DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','cashier') NOT NULL,
  `role_id` int(10) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `deleted_at` datetime DEFAULT NULL,
  `auth_version` int(10) unsigned NOT NULL DEFAULT 1,
  `recovery_invalidated_at` datetime(6) DEFAULT NULL,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_recovery_email` (`recovery_email`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_active` (`is_active`),
  KEY `idx_users_role_id` (`role_id`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

