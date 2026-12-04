-- FitSmart migration 004: fixes app sign-up login + adds coach club codes.
-- Run in phpMyAdmin (SQL tab -> paste -> Go). Safe to run more than once.
-- Fixes "You do not have access to this." right after OTP login in the app.

-- 1) Logins saved with an empty role (because 'member' was missing) are closed.
UPDATE auth_tokens SET active_role = 'temp', revoked_at = COALESCE(revoked_at, NOW()) WHERE active_role = '';
ALTER TABLE auth_tokens
  MODIFY active_role ENUM('temp','trainer','trainee','billing','member') NOT NULL;

UPDATE activity_logs SET actor_type = 'system' WHERE actor_type = '';
ALTER TABLE activity_logs
  MODIFY actor_type ENUM('admin','trainer','trainee','member','system') NOT NULL;

-- 2) Members table (same as 003, in case it was not created).
CREATE TABLE IF NOT EXISTS members (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(80)  NULL,
  gender          ENUM('male','female','other') NULL,
  dob             DATE         NULL,
  height_cm       DECIMAL(5,1) NULL,
  weight_kg       DECIMAL(5,1) NULL,
  target_weight   DECIMAL(5,1) NULL,
  goal            ENUM('weight_loss','maintain','muscle_gain') NULL,
  activity_level  ENUM('sedentary','light','moderate','active','very_active') NULL,
  calorie_target  SMALLINT UNSIGNED NULL,
  water_target_ml SMALLINT UNSIGNED NULL,
  step_goal       MEDIUMINT UNSIGNED NOT NULL DEFAULT 10000,
  reward_points   INT UNSIGNED NOT NULL DEFAULT 0,
  onboarded_at    DATETIME     NULL,
  deleted_at      DATETIME     NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member_user (user_id),
  KEY idx_member_created (created_at),
  CONSTRAINT fk_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Club code per coach: members enter it in the app to join that coach's club.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trainers' AND COLUMN_NAME = 'club_code');
SET @sql := IF(@has = 0,
  'ALTER TABLE trainers ADD COLUMN club_code VARCHAR(8) NULL AFTER referral_code, ADD UNIQUE KEY uq_trainer_club (club_code)',
  'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

UPDATE trainers SET club_code = UPPER(LEFT(MD5(CONCAT(id, '-', RAND(), '-', NOW(6))), 6)) WHERE club_code IS NULL;

INSERT IGNORE INTO schema_migrations (version) VALUES ('003_members'), ('004_member_login_fix_and_club_code');
