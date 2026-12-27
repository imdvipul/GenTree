-- ============================================================
--  GenTree Unified Family Events & Celebrations Migration
--  Non-destructive schema extension for life_events,
--  relationships, and notification_preferences
-- ============================================================

-- 1. Extend life_events with unified celebration/function metadata
ALTER TABLE life_events
    ADD COLUMN IF NOT EXISTS event_category VARCHAR(50) NOT NULL DEFAULT 'other' AFTER audience_type,
    ADD COLUMN IF NOT EXISTS start_time TIME NULL DEFAULT NULL AFTER date_precision,
    ADD COLUMN IF NOT EXISTS end_time TIME NULL DEFAULT NULL AFTER start_time,
    ADD COLUMN IF NOT EXISTS venue_name VARCHAR(255) NULL DEFAULT NULL AFTER end_time,
    ADD COLUMN IF NOT EXISTS organizer_member_id INT UNSIGNED NULL DEFAULT NULL AFTER location,
    ADD COLUMN IF NOT EXISTS is_recurring TINYINT(1) NOT NULL DEFAULT 0 AFTER emoji,
    ADD COLUMN IF NOT EXISTS recurrence_type ENUM('none', 'yearly') NOT NULL DEFAULT 'none' AFTER is_recurring,
    ADD COLUMN IF NOT EXISTS status VARCHAR(30) NOT NULL DEFAULT 'scheduled' AFTER recurrence_type,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

-- Backfill existing birthday events safely
UPDATE life_events
SET event_category = 'birthday',
    is_recurring = 1,
    recurrence_type = 'yearly'
WHERE emoji = '🎂'
  AND (event_category IS NULL OR event_category = 'other');

-- 2. Extend relationships with couple marriage_date for anniversaries
ALTER TABLE relationships
    ADD COLUMN IF NOT EXISTS marriage_date DATE NULL DEFAULT NULL AFTER relation_type;

-- 3. Create notification_preferences table
CREATE TABLE IF NOT EXISTS notification_preferences (
    user_id                INT UNSIGNED NOT NULL PRIMARY KEY,
    birthday_reminders     TINYINT(1) NOT NULL DEFAULT 1,
    anniversary_reminders  TINYINT(1) NOT NULL DEFAULT 1,
    event_reminders        TINYINT(1) NOT NULL DEFAULT 1,
    festival_reminders     TINYINT(1) NOT NULL DEFAULT 1,
    document_reminders     TINYINT(1) NOT NULL DEFAULT 1,
    reminder_days_json     VARCHAR(100) NOT NULL DEFAULT '[7,3,1,0]',
    timezone               VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
    updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
