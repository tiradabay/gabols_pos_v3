-- M05: recovery email verification, OTP purposes, and privacy-preserving throttling.
ALTER TABLE users
    ADD COLUMN recovery_email_verified_at datetime NULL AFTER recovery_email;

ALTER TABLE password_reset_otps
    ADD COLUMN purpose enum('email_verification','password_reset') NOT NULL DEFAULT 'password_reset' AFTER user_id,
    ADD KEY idx_password_reset_otps_user_purpose_active (user_id, purpose, is_consumed, expires_at),
    ADD CONSTRAINT chk_password_reset_otps_purpose CHECK (purpose IN ('email_verification', 'password_reset'));

CREATE TABLE password_reset_rate_limits (
    operation enum('email_verification_request','email_verification_verify','password_reset_request','password_reset_verify') NOT NULL,
    scope enum('account','ip') NOT NULL,
    key_hmac char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_started_at datetime NOT NULL,
    attempt_count int(10) unsigned NOT NULL DEFAULT 0,
    blocked_until datetime DEFAULT NULL,
    updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (operation, scope, key_hmac),
    KEY idx_password_reset_rate_limits_blocked_until (blocked_until),
    KEY idx_password_reset_rate_limits_updated_at (updated_at),
    CONSTRAINT chk_password_reset_rate_limits_operation CHECK (operation IN ('email_verification_request', 'email_verification_verify', 'password_reset_request', 'password_reset_verify')),
    CONSTRAINT chk_password_reset_rate_limits_scope CHECK (scope IN ('account', 'ip')),
    CONSTRAINT chk_password_reset_rate_limits_attempt_count CHECK (attempt_count <= 1000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
