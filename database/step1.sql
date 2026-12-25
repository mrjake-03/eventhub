-- EventHub complete schema (Step 1 + support tables for Steps 2-7)
-- Safe to run on an existing EventHub database created by database/users.sql.
-- Compatible with MariaDB 10.4+ (XAMPP default).

CREATE DATABASE IF NOT EXISTS eventhub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE eventhub;

-- 1. Ensure users table exists and add missing FRS columns safely
CREATE TABLE IF NOT EXISTS users (
    user_id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    full_name       VARCHAR(150) NOT NULL,
    username        VARCHAR(60) NULL UNIQUE,
    email           VARCHAR(150) NOT NULL UNIQUE,
    contact_number  VARCHAR(30) NULL,
    password_hash   VARCHAR(255) NOT NULL,
    user_role       ENUM('student','organizer','approver','admin') NOT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    failed_attempts INT NOT NULL DEFAULT 0,
    locked_until    DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS username VARCHAR(60) NULL AFTER full_name,
    ADD COLUMN IF NOT EXISTS contact_number VARCHAR(30) NULL AFTER email;

-- Backfill username from the part before @ in email for any existing accounts
UPDATE users
SET username = LOWER(SUBSTRING_INDEX(email, '@', 1))
WHERE (username IS NULL OR username = '')
  AND email LIKE '%@%';

-- Ensure unique index on username exists (ignore duplicate if already added)
ALTER TABLE users
    ADD UNIQUE INDEX IF NOT EXISTS uq_users_username (username);

-- 2. Venues
CREATE TABLE IF NOT EXISTS venues (
    venue_id    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    venue_name  VARCHAR(150) NOT NULL UNIQUE,
    location    VARCHAR(255) NOT NULL,
    capacity    INT UNSIGNED NOT NULL,
    description TEXT NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Events
CREATE TABLE IF NOT EXISTS events (
    event_id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organizer_id          BIGINT UNSIGNED NOT NULL,
    venue_id              BIGINT UNSIGNED NULL,
    title                 VARCHAR(200) NOT NULL,
    category              VARCHAR(80) NOT NULL DEFAULT 'General',
    description           TEXT NOT NULL,
    start_datetime        DATETIME NOT NULL,
    end_datetime          DATETIME NOT NULL,
    capacity              INT UNSIGNED NOT NULL,
    registration_deadline DATETIME NULL,
    status                ENUM('draft','pending','approved','rejected','cancelled') NOT NULL DEFAULT 'draft',
    approved_by           BIGINT UNSIGNED NULL,
    approved_at           DATETIME NULL,
    rejection_reason      TEXT NULL,
    submitted_at          DATETIME NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_events_venue_time (venue_id, start_datetime, end_datetime, status),
    INDEX idx_events_status_start (status, start_datetime),
    CONSTRAINT fk_events_organizer FOREIGN KEY (organizer_id) REFERENCES users(user_id),
    CONSTRAINT fk_events_venue FOREIGN KEY (venue_id) REFERENCES venues(venue_id),
    CONSTRAINT fk_events_approver FOREIGN KEY (approved_by) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Registrations
CREATE TABLE IF NOT EXISTS registrations (
    registration_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id        BIGINT UNSIGNED NOT NULL,
    student_id      BIGINT UNSIGNED NOT NULL,
    ticket_code     VARCHAR(64) NOT NULL UNIQUE,
    status          ENUM('registered','cancelled') NOT NULL DEFAULT 'registered',
    registered_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at    DATETIME NULL,
    UNIQUE KEY uq_registrations_event_student (event_id, student_id),
    INDEX idx_registrations_student (student_id, status),
    CONSTRAINT fk_registrations_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_registrations_student FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Attendance
CREATE TABLE IF NOT EXISTS attendance (
    attendance_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    registration_id BIGINT UNSIGNED NOT NULL UNIQUE,
    event_id        BIGINT UNSIGNED NOT NULL,
    student_id      BIGINT UNSIGNED NOT NULL,
    scanned_by      BIGINT UNSIGNED NOT NULL,
    check_in_method ENUM('qr','manual') NOT NULL DEFAULT 'qr',
    checked_in_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attendance_event (event_id, checked_in_at),
    CONSTRAINT fk_attendance_registration FOREIGN KEY (registration_id) REFERENCES registrations(registration_id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_student FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_scanner FOREIGN KEY (scanned_by) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Password resets
CREATE TABLE IF NOT EXISTS password_resets (
    reset_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_password_resets_user (user_id, expires_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. System audit logs
CREATE TABLE IF NOT EXISTS system_logs (
    log_id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NULL,
    action      VARCHAR(100) NOT NULL,
    entity_type VARCHAR(60) NULL,
    entity_id   BIGINT UNSIGNED NULL,
    details     TEXT NULL,
    ip_address  VARCHAR(45) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_logs_created (created_at),
    INDEX idx_logs_action (action),
    CONSTRAINT fk_logs_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Email log / outbox (supports local testing without SMTP + real mail() when enabled)
CREATE TABLE IF NOT EXISTS email_queue (
    email_id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    recipient_user_id BIGINT UNSIGNED NULL,
    recipient_email   VARCHAR(150) NOT NULL,
    email_type        ENUM('registration_confirmation','event_reminder','event_status','password_reset','general') NOT NULL DEFAULT 'general',
    event_id          BIGINT UNSIGNED NULL,
    subject           VARCHAR(255) NOT NULL,
    body_html         MEDIUMTEXT NOT NULL,
    body_text         MEDIUMTEXT NOT NULL,
    status            ENUM('logged','sent','failed') NOT NULL DEFAULT 'logged',
    error_message     TEXT NULL,
    sent_at           DATETIME NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_type_event (email_type, event_id, recipient_user_id),
    CONSTRAINT fk_email_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT fk_email_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
