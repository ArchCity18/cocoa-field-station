CREATE DATABASE IF NOT EXISTS cocoa_security CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cocoa_security;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(512) NOT NULL,
    role ENUM('inputer', 'admin', 'administrator', 'manager') NOT NULL DEFAULT 'inputer',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    google_sub VARCHAR(255) NULL UNIQUE,
    totp_secret_enc TEXT NULL,
    totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS login_challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    consumed_at DATETIME NULL,
    purpose ENUM('totp_setup', 'totp_login') NOT NULL DEFAULT 'totp_login',
    pending_totp_secret_enc TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_login_challenge_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_challenge_user (user_id, created_at)
);

CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_api_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token_user (user_id)
);

-- Successful sign-ins are recorded only after TOTP verification.
-- account_id is an application account ID, not a password or subscription secret.
CREATE TABLE IF NOT EXISTS login_audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    app_name ENUM('streamlit','expo') NOT NULL,
    account_id VARCHAR(255) NOT NULL,
    email VARCHAR(254) NOT NULL,
    logged_in_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_audit_app_account_time (app_name, account_id, logged_in_at),
    INDEX idx_login_audit_time (logged_in_at)
);

CREATE TABLE IF NOT EXISTS field_plots (
    plot_id VARCHAR(40) NOT NULL PRIMARY KEY,
    description VARCHAR(200) NOT NULL
);

CREATE TABLE IF NOT EXISTS field_weather (
    plot_id VARCHAR(40) NOT NULL,
    observation_date DATE NOT NULL,
    rainfall_mm DECIMAL(7,2) NOT NULL,
    humidity_pct DECIMAL(5,2) NOT NULL,
    temp_c DECIMAL(5,2) NOT NULL,
    days_since_last_spray INT NOT NULL,
    inspection_note VARCHAR(500) NULL,
    entered_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (plot_id, observation_date),
    CONSTRAINT fk_field_weather_plot FOREIGN KEY (plot_id) REFERENCES field_plots(plot_id) ON DELETE CASCADE,
    CONSTRAINT fk_field_weather_user FOREIGN KEY (entered_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS field_decisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    plot_id VARCHAR(40) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    risk_bucket ENUM('low', 'medium', 'high') NOT NULL,
    recommendation ENUM('spray', 'wait', 'inspect') NOT NULL,
    rationale TEXT NOT NULL,
    evidence_json JSON NOT NULL,
    confidence DECIMAL(4,3) NOT NULL,
    gated TINYINT(1) NOT NULL DEFAULT 0,
    human_decision ENUM('spray', 'wait', 'inspect') NULL,
    human_reason VARCHAR(1000) NULL,
    CONSTRAINT fk_field_decision_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_field_decision_plot FOREIGN KEY (plot_id) REFERENCES field_plots(plot_id),
    INDEX idx_field_decision_plot_date (plot_id, created_at),
    INDEX idx_field_decision_user_date (user_id, created_at)
);

CREATE TABLE IF NOT EXISTS inputer_invites (
    email VARCHAR(254) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    invited_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_invite_manager FOREIGN KEY (invited_by) REFERENCES users(id)
);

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

-- Provision elevated roles only for trusted accounts after registration.
-- Example: UPDATE users SET role='administrator' WHERE email='owner@example.com';
-- The role enum is: inputer, manager, admin, administrator.
