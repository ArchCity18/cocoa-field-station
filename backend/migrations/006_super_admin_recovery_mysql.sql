-- Super-admin dashboard + password recovery (MySQL / XAMPP).
-- Run once against the cocoa_security database.
USE cocoa_security;

-- One-time password recovery codes. Only the SHA-256 hash is stored;
-- the code itself is emailed to the account holder and never shown
-- to any admin.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_reset_token_user (user_id, created_at)
);

-- Super-admin and recovery actions, for accountability.
CREATE TABLE IF NOT EXISTS admin_audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_email VARCHAR(254) NULL,
    action VARCHAR(64) NOT NULL,
    target_email VARCHAR(254) NULL,
    app_name ENUM('streamlit','expo') NOT NULL DEFAULT 'expo',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_admin_audit_time (created_at)
);
