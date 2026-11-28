-- Run once on an existing MySQL/MariaDB cocoa_security database.
-- Logs only completed sign-ins, written after TOTP verification.
USE cocoa_security;

CREATE TABLE IF NOT EXISTS login_audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    app_name ENUM('streamlit','expo') NOT NULL,
    account_id VARCHAR(255) NOT NULL,
    email VARCHAR(254) NOT NULL,
    logged_in_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_audit_app_account_time (app_name, account_id, logged_in_at),
    INDEX idx_login_audit_time (logged_in_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
