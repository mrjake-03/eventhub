-- EventHub Step 2 migration
-- Adds course & section to users, expands email_queue types, and adds otp_codes table.
-- Safe to run multiple times on MariaDB 10.4+ (XAMPP default).

USE eventhub;

-- 1. Add course and section columns to users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS course VARCHAR(100) NULL AFTER contact_number,
    ADD COLUMN IF NOT EXISTS section VARCHAR(50) NULL AFTER course;

-- 2. Expand email_queue.email_type to support account credentials & OTP emails
ALTER TABLE email_queue
    MODIFY COLUMN email_type ENUM(
        'registration_confirmation',
        'event_reminder',
        'event_status',
        'password_reset',
        'account_credentials',
        'otp',
        'general'
    ) NOT NULL DEFAULT 'general';

-- 3. Create otp_codes table for 6-digit OTP verification (e.g. password reset)
CREATE TABLE IF NOT EXISTS otp_codes (
    otp_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL,
    purpose    ENUM('password_reset','login') NOT NULL DEFAULT 'password_reset',
    code_hash  CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_otp_user_purpose (user_id, purpose, expires_at),
    CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
