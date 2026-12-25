-- EventHub Step 3 migration
-- Adds 'ended' to events.status and attendance_status ('on_time','late') to attendance.
-- Safe to run multiple times on MariaDB 10.4+ (XAMPP default).

USE eventhub;

-- 1. Add 'ended' status to events
ALTER TABLE events
    MODIFY COLUMN status ENUM('draft','pending','approved','rejected','cancelled','ended') NOT NULL DEFAULT 'draft';

-- 2. Add attendance_status column to attendance
ALTER TABLE attendance
    ADD COLUMN IF NOT EXISTS attendance_status ENUM('on_time','late') NOT NULL DEFAULT 'on_time' AFTER check_in_method;

-- 3. Immediately transition any approved events whose end schedule has passed
UPDATE events
SET status = 'ended'
WHERE status = 'approved'
  AND end_datetime <= NOW();
