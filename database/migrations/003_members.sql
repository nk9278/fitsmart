-- FitSmart migration 003: general app sign-up (members).
-- Run ONCE in phpMyAdmin on a database that already has schema.sql + seed.sql imported.
-- New installs do not need this file (schema.sql already includes it).

ALTER TABLE auth_tokens
  MODIFY active_role ENUM('temp','trainer','trainee','billing','member') NOT NULL;

ALTER TABLE activity_logs
  MODIFY actor_type ENUM('admin','trainer','trainee','member','system') NOT NULL;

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

INSERT IGNORE INTO schema_migrations (version) VALUES ('003_members');
