-- FitSmart migration 005: daily goals with reward points + "join a club" requests from the app.
-- Run in phpMyAdmin (SQL tab -> paste -> Go) after 004. Safe to run more than once.

CREATE TABLE IF NOT EXISTS member_days (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_id      BIGINT UNSIGNED NOT NULL,
  day            DATE         NOT NULL,
  steps          INT UNSIGNED NOT NULL DEFAULT 0,
  water_glasses  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  workout_done   TINYINT(1)   NOT NULL DEFAULT 0,
  points         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member_day (member_id, day),
  CONSTRAINT fk_mday_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS club_requests (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id      BIGINT UNSIGNED NOT NULL,
  member_id    BIGINT UNSIGNED NULL,
  name         VARCHAR(80)  NOT NULL,
  phone        VARCHAR(15)  NOT NULL,
  city         VARCHAR(80)  NOT NULL,
  best_time    VARCHAR(20)  NULL,
  status       ENUM('new','contacted','joined','closed') NOT NULL DEFAULT 'new',
  note         VARCHAR(255) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_clubreq_status (status, created_at),
  CONSTRAINT fk_clubreq_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (version) VALUES ('005_member_days_and_club_requests');
