-- FitSmart migration 006: food and drink log for app members (AI calorie estimate).
-- Run in phpMyAdmin (SQL tab -> paste -> Go) after 005. Safe to run more than once.

CREATE TABLE IF NOT EXISTS member_food_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_id    BIGINT UNSIGNED NOT NULL,
  day          DATE         NOT NULL,
  meal_type    ENUM('breakfast','lunch','snack','dinner','drink') NOT NULL,
  input_text   VARCHAR(300) NOT NULL,
  items_json   JSON         NOT NULL,
  kcal         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  protein_g    DECIMAL(6,1) NOT NULL DEFAULT 0,
  carbs_g      DECIMAL(6,1) NOT NULL DEFAULT 0,
  fat_g        DECIMAL(6,1) NOT NULL DEFAULT 0,
  source       ENUM('ai','table','manual') NOT NULL DEFAULT 'ai',
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_food_member_day (member_id, day),
  CONSTRAINT fk_food_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- AI text estimates by members (usage and cost tracking, like ai_requests for trainees).
CREATE TABLE IF NOT EXISTS member_ai_requests (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_id      BIGINT UNSIGNED NOT NULL,
  model          VARCHAR(60)  NOT NULL,
  input_tokens   INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
  cost_inr       DECIMAL(10,4) NOT NULL DEFAULT 0,
  latency_ms     INT UNSIGNED NOT NULL DEFAULT 0,
  status         ENUM('success','failed','timeout') NOT NULL,
  error          VARCHAR(255) NULL,
  req_date       DATE         NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mai_member_date (member_id, req_date),
  CONSTRAINT fk_mai_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (version) VALUES ('006_member_food_logs');
