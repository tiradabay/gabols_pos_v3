-- M04: recovery email and one-time password-reset OTP storage.
ALTER TABLE users
    ADD COLUMN recovery_email varchar(254) NULL AFTER username,
    ADD UNIQUE KEY uq_users_recovery_email (recovery_email);

CREATE TABLE password_reset_otps (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    user_id int(10) unsigned NOT NULL,
    otp_hmac char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at datetime NOT NULL,
    incorrect_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
    is_consumed tinyint(1) NOT NULL DEFAULT 0,
    created_at timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (id),
    KEY idx_password_reset_otps_user_active (user_id, is_consumed, expires_at),
    KEY idx_password_reset_otps_expires_at (expires_at),
    CONSTRAINT fk_password_reset_otps_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_password_reset_otps_incorrect_attempts CHECK (incorrect_attempts BETWEEN 0 AND 5),
    CONSTRAINT chk_password_reset_otps_is_consumed CHECK (is_consumed IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
