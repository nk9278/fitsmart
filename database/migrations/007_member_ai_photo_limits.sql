-- FitSmart migration 007: food photo check for app members + limits that protect the AI key.
-- Run in phpMyAdmin (SQL tab -> paste -> Go) after 006. Safe to run more than once.

-- 1) kind (text or photo), a hash of the input (for repeat answers without a new AI call) and the saved result.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_ai_requests' AND COLUMN_NAME = 'kind');
SET @sql := IF(@has = 0,
  'ALTER TABLE member_ai_requests
     ADD COLUMN kind ENUM(''text'',''photo'') NOT NULL DEFAULT ''text'' AFTER member_id,
     ADD COLUMN input_hash CHAR(40) NULL AFTER kind,
     ADD COLUMN result_json JSON NULL AFTER error,
     ADD KEY idx_mai_hash (input_hash),
     ADD KEY idx_mai_date_kind (req_date, kind)',
  'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- 2) Default limits (change any time in the settings table).
INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES
  ('member_ai_photos_per_day', '5',   'ai'),   -- photo checks per member per day
  ('member_ai_text_per_day',   '25',  'ai'),   -- AI text checks per member per day (after that: built-in list)
  ('member_ai_daily_budget_inr', '150', 'ai'); -- all members together, per day; above it photos pause, text uses the built-in list

INSERT IGNORE INTO schema_migrations (version) VALUES ('007_member_ai_photo_limits');
