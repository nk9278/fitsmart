-- FitSmart migration 008: selfie check-in sessions, trainer inventory, welcome credit,
-- and trainer videos recorded in the app (uploaded to FitSmart's own YouTube channel as unlisted).
-- Run in phpMyAdmin (SQL tab -> paste -> Go) after 007. Safe to run more than once.

-- 1) Trainer products (stock is kept in the product's own unit, e.g. "serving")
CREATE TABLE IF NOT EXISTS trainer_products (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NOT NULL,
  name        VARCHAR(80)   NOT NULL,
  unit        VARCHAR(20)   NOT NULL DEFAULT 'serving',
  stock       DECIMAL(10,2) NOT NULL DEFAULT 0,
  low_stock   DECIMAL(10,2) NOT NULL DEFAULT 5,
  price       DECIMAL(10,2) NULL COMMENT 'sale price, optional',
  status      ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_tp_trainer (trainer_id, status),
  CONSTRAINT fk_tp_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What one session includes (e.g. 1 Shake + 1 Fresh tea)
CREATE TABLE IF NOT EXISTS session_items (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NOT NULL,
  product_id  BIGINT UNSIGNED NOT NULL,
  qty         DECIMAL(6,2)  NOT NULL DEFAULT 1,
  UNIQUE KEY uq_si (trainer_id, product_id),
  CONSTRAINT fk_si_product FOREIGN KEY (product_id) REFERENCES trainer_products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every stock change
CREATE TABLE IF NOT EXISTS stock_moves (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NOT NULL,
  product_id  BIGINT UNSIGNED NOT NULL,
  qty         DECIMAL(10,2) NOT NULL COMMENT 'signed: + in, - out',
  stock_after DECIMAL(10,2) NOT NULL,
  reason      ENUM('add','session','undo','adjust','sale') NOT NULL,
  ref_id      BIGINT UNSIGNED NULL,
  note        VARCHAR(150) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sm_product (product_id, id),
  KEY idx_sm_trainer (trainer_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Session details on the daily shake/session log (selfie check-in)
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shake_logs' AND COLUMN_NAME = 'source');
SET @sql := IF(@has = 0,
  'ALTER TABLE shake_logs
     ADD COLUMN source ENUM(''trainer'',''selfie'') NOT NULL DEFAULT ''trainer'' AFTER amount,
     ADD COLUMN selfie_path VARCHAR(255) NULL AFTER source,
     ADD COLUMN selfie_thumb VARCHAR(255) NULL AFTER selfie_path,
     ADD COLUMN lat DECIMAL(10,7) NULL AFTER selfie_thumb,
     ADD COLUMN lng DECIMAL(10,7) NULL AFTER lat,
     ADD COLUMN distance_m INT UNSIGNED NULL AFTER lng,
     ADD COLUMN items_json JSON NULL AFTER distance_m',
  'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- attendance source gets 'selfie'
ALTER TABLE attendance MODIFY source ENUM('shake','manual','selfie') NOT NULL DEFAULT 'shake';

-- 3) Club location for the selfie check-in
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trainers' AND COLUMN_NAME = 'club_lat');
SET @sql := IF(@has = 0,
  'ALTER TABLE trainers
     ADD COLUMN club_lat DECIMAL(10,7) NULL,
     ADD COLUMN club_lng DECIMAL(10,7) NULL,
     ADD COLUMN club_radius_m SMALLINT UNSIGNED NOT NULL DEFAULT 200',
  'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- 4) Trainer videos recorded in the app
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'videos' AND COLUMN_NAME = 'source');
SET @sql := IF(@has = 0,
  'ALTER TABLE videos
     MODIFY youtube_url VARCHAR(255) NULL,
     MODIFY youtube_id VARCHAR(20) NULL,
     ADD COLUMN source ENUM(''link'',''upload'') NOT NULL DEFAULT ''link'' AFTER category,
     ADD COLUMN upload_status ENUM(''receiving'',''queued'',''uploading'',''ready'',''failed'') NULL AFTER source,
     ADD COLUMN file_path VARCHAR(255) NULL AFTER upload_status,
     ADD COLUMN file_size BIGINT UNSIGNED NULL AFTER file_path,
     ADD COLUMN bytes_received BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER file_size,
     ADD COLUMN duration_sec SMALLINT UNSIGNED NULL AFTER bytes_received,
     ADD COLUMN upload_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER duration_sec,
     ADD COLUMN upload_error VARCHAR(255) NULL AFTER upload_attempts,
     ADD COLUMN published TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
     ADD COLUMN published_at DATETIME NULL AFTER published,
     ADD COLUMN removal_requested_at DATETIME NULL AFTER published_at,
     ADD COLUMN removal_reason VARCHAR(255) NULL AFTER removal_requested_at,
     ADD KEY idx_vid_upload (upload_status),
     ADD KEY idx_vid_published (published, status)',
  'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'videos' AND COLUMN_NAME = 'admin_hidden');
SET @sql := IF(@has = 0, 'ALTER TABLE videos ADD COLUMN admin_hidden TINYINT(1) NOT NULL DEFAULT 0 AFTER published', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- 5) Agreement for trainer videos
ALTER TABLE consents MODIFY purpose ENUM('terms_privacy','health_data','ai_photos','body_photos','trainer_dpa','trainer_videos') NOT NULL;

-- 6) Defaults (change any time in Admin -> Settings)
INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES
  ('join_credit_inr',     '500', 'sessions'),  -- free credit when someone joins a club with the club code
  ('join_credit_days',    '30',  'sessions'),  -- the welcome credit can be used within these days
  ('video_max_seconds',   '120', 'videos'),    -- longest trainer video
  ('video_max_mb',        '300', 'videos'),
  ('youtube_client_id',   '',    'videos'),
  ('youtube_client_secret', '',  'videos'),
  ('youtube_refresh_token', '',  'videos'),
  ('youtube_channel_title', '',  'videos');

INSERT IGNORE INTO schema_migrations (version) VALUES ('008_sessions_inventory_videos');
