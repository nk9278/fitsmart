-- =====================================================================
-- FitSmart - Database schema (v2)
-- MySQL 8 / MariaDB 10.6+, InnoDB, utf8mb4
-- Import in phpMyAdmin: select your database -> Import -> this file.
-- Then import seed.sql.
-- All DATETIME values are stored in IST (Asia/Kolkata).
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+05:30';
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Housekeeping
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
  version      VARCHAR(50)  NOT NULL PRIMARY KEY,
  applied_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  setting_key    VARCHAR(80)  NOT NULL PRIMARY KEY,
  setting_value  TEXT         NULL,
  setting_group  VARCHAR(30)  NOT NULL DEFAULT 'general',
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS job_runs (
  job               VARCHAR(60) NOT NULL PRIMARY KEY,
  locked_until      DATETIME    NULL,
  last_started_at   DATETIME    NULL,
  last_finished_at  DATETIME    NULL,
  last_status       VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  rl_key        VARCHAR(190) NOT NULL PRIMARY KEY,
  hits          INT UNSIGNED NOT NULL DEFAULT 0,
  window_start  DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_type   ENUM('admin','trainer','trainee','member','system') NOT NULL,
  actor_id     BIGINT UNSIGNED NULL,
  action       VARCHAR(80)  NOT NULL,
  entity       VARCHAR(60)  NULL,
  entity_id    BIGINT UNSIGNED NULL,
  meta         JSON         NULL,
  ip           VARCHAR(45)  NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_act_actor (actor_type, actor_id, created_at),
  KEY idx_act_entity (entity, entity_id),
  KEY idx_act_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Owner admins
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admins (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(100) NOT NULL,
  email               VARCHAR(150) NOT NULL,
  password_hash       VARCHAR(255) NOT NULL,
  role                ENUM('super','finance','support') NOT NULL DEFAULT 'support',
  totp_secret         VARCHAR(255) NULL,
  totp_enabled        TINYINT(1)   NOT NULL DEFAULT 0,
  failed_login_count  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until        DATETIME     NULL,
  last_login_at       DATETIME     NULL,
  status              ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Identity (one row per phone number)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  phone              VARCHAR(15)  NOT NULL,
  pin_hash           VARCHAR(255) NULL,
  pin_failed_count   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  pin_total_failed   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until       DATETIME     NULL,
  is_reviewer        TINYINT(1)   NOT NULL DEFAULT 0,
  first_login_at     DATETIME     NULL,
  last_active_at     DATETIME     NULL,
  status             ENUM('active','blocked','deleted') NOT NULL DEFAULT 'active',
  deleted_at         DATETIME     NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otp_requests (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  phone        VARCHAR(15)  NOT NULL,
  otp_hash     VARCHAR(255) NOT NULL,
  purpose      ENUM('login','reset_pin','delete_account','billing') NOT NULL DEFAULT 'login',
  expires_at   DATETIME     NOT NULL,
  attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ip           VARCHAR(45)  NULL,
  verified_at  DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_otp_phone (phone, created_at),
  KEY idx_otp_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_logs (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  phone              VARCHAR(15)  NOT NULL,
  template           VARCHAR(60)  NOT NULL,
  status             VARCHAR(30)  NOT NULL,
  provider_response  TEXT         NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sms_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_tokens (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id        BIGINT UNSIGNED NOT NULL,
  active_role    ENUM('temp','trainer','trainee','billing','member') NOT NULL,
  profile_id     BIGINT UNSIGNED NULL,
  token_hash     CHAR(64)     NOT NULL,
  device_name    VARCHAR(120) NULL,
  platform       ENUM('android','ios','web') NULL,
  fcm_token      VARCHAR(255) NULL,
  last_used_at   DATETIME     NULL,
  expires_at     DATETIME     NOT NULL,
  revoked_at     DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_token_hash (token_hash),
  KEY idx_token_user (user_id, revoked_at),
  CONSTRAINT fk_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idem_key       VARCHAR(64)  NOT NULL,
  user_id        BIGINT UNSIGNED NOT NULL,
  endpoint       VARCHAR(120) NOT NULL,
  response_code  SMALLINT     NOT NULL,
  response_body  MEDIUMTEXT   NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (idem_key, user_id),
  KEY idx_idem_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consents (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  purpose         ENUM('terms_privacy','health_data','ai_photos','body_photos','trainer_dpa') NOT NULL,
  policy_version  VARCHAR(20)  NOT NULL,
  granted_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  withdrawn_at    DATETIME     NULL,
  ip              VARCHAR(45)  NULL,
  device          VARCHAR(120) NULL,
  KEY idx_consent_user (user_id, purpose),
  CONSTRAINT fk_consent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS deletion_requests (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id        BIGINT UNSIGNED NULL,
  phone          VARCHAR(15)  NOT NULL,
  source         ENUM('app','web','admin') NOT NULL,
  status         ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
  requested_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  due_at         DATETIME     NOT NULL,
  completed_at   DATETIME     NULL,
  note           VARCHAR(255) NULL,
  KEY idx_del_status (status, due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Plans, trainers, subscriptions, billing
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS plans (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code                VARCHAR(30)  NOT NULL,
  name                VARCHAR(60)  NOT NULL,
  min_trainees        INT UNSIGNED NOT NULL DEFAULT 0,
  max_trainees        INT UNSIGNED NOT NULL,
  price_monthly       DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'GST inclusive',
  price_annual        DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'GST inclusive',
  gst_percent         DECIMAL(5,2) NOT NULL DEFAULT 18.00,
  ai_photos_per_day   TINYINT UNSIGNED NOT NULL DEFAULT 6,
  video_limit         INT UNSIGNED NOT NULL DEFAULT 50,
  tutorials_enabled   TINYINT(1)   NOT NULL DEFAULT 1,
  is_trial            TINYINT(1)   NOT NULL DEFAULT 0,
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order          INT          NOT NULL DEFAULT 0,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_plan_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainers (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id              BIGINT UNSIGNED NOT NULL,
  name                 VARCHAR(100) NOT NULL,
  center_name          VARCHAR(150) NOT NULL,
  email                VARCHAR(150) NULL,
  address              VARCHAR(255) NULL,
  city                 VARCHAR(80)  NULL,
  state_code           CHAR(2)      NULL COMMENT 'GST state code e.g. 09 = Uttar Pradesh',
  pincode              VARCHAR(10)  NULL,
  gstin                VARCHAR(15)  NULL,
  logo_path            VARCHAR(255) NULL,
  brand_color          VARCHAR(7)   NULL,
  plan_id              INT UNSIGNED NULL,
  billing_cycle        ENUM('monthly','annual') NOT NULL DEFAULT 'monthly',
  sub_status           ENUM('trial','active','grace','expired','blocked') NOT NULL DEFAULT 'trial',
  trial_ends_at        DATE         NULL,
  sub_end_date         DATE         NULL,
  grace_ends_at        DATE         NULL,
  auto_renew           TINYINT(1)   NOT NULL DEFAULT 0,
  mandate_id           VARCHAR(100) NULL,
  referral_code        VARCHAR(12)  NOT NULL,
  club_code            VARCHAR(8)   NULL COMMENT 'members enter this in the app to join the club',
  referred_by          BIGINT UNSIGNED NULL,
  signup_source        VARCHAR(40)  NULL,
  default_shake_price  DECIMAL(10,2) NOT NULL DEFAULT 250.00,
  onboarding_step      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  peak_trainees        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'peak active trainees in current cycle',
  last_active_at       DATETIME     NULL,
  created_by_admin     INT UNSIGNED NULL,
  deleted_at           DATETIME     NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_trainer_user (user_id),
  UNIQUE KEY uq_trainer_ref (referral_code),
  UNIQUE KEY uq_trainer_club (club_code),
  KEY idx_trainer_status (sub_status, sub_end_date),
  KEY idx_trainer_city (city),
  KEY idx_trainer_plan (plan_id),
  CONSTRAINT fk_trainer_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_trainer_plan FOREIGN KEY (plan_id) REFERENCES plans(id),
  CONSTRAINT fk_trainer_ref FOREIGN KEY (referred_by) REFERENCES trainers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS coupons (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(30)  NOT NULL,
  discount_type  ENUM('percent','flat') NOT NULL,
  value          DECIMAL(10,2) NOT NULL,
  max_uses       INT UNSIGNED NULL,
  used_count     INT UNSIGNED NOT NULL DEFAULT 0,
  valid_till     DATE         NULL,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_coupon_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id          BIGINT UNSIGNED NOT NULL,
  order_no            VARCHAR(30)  NOT NULL,
  plan_id             INT UNSIGNED NOT NULL,
  billing_cycle       ENUM('monthly','annual') NOT NULL,
  purpose             ENUM('new','renewal','upgrade') NOT NULL,
  amount              DECIMAL(10,2) NOT NULL,
  prorated_credit     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  coupon_id           INT UNSIGNED NULL,
  gateway             VARCHAR(30)  NOT NULL DEFAULT 'mock',
  gateway_order_id    VARCHAR(100) NULL,
  gateway_payment_id  VARCHAR(100) NULL,
  status              ENUM('created','paid','failed','refunded') NOT NULL DEFAULT 'created',
  subscription_id     BIGINT UNSIGNED NULL,
  source              ENUM('online','manual') NOT NULL DEFAULT 'online',
  manual_mode         VARCHAR(30)  NULL,
  manual_note         VARCHAR(255) NULL,
  paid_at             DATETIME     NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pay_order (order_no),
  UNIQUE KEY uq_pay_gateway (gateway, gateway_payment_id),
  KEY idx_pay_trainer (trainer_id, created_at),
  KEY idx_pay_status (status, created_at),
  CONSTRAINT fk_pay_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id),
  CONSTRAINT fk_pay_plan FOREIGN KEY (plan_id) REFERENCES plans(id),
  CONSTRAINT fk_pay_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainer_subscriptions (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id            BIGINT UNSIGNED NOT NULL,
  plan_id               INT UNSIGNED NOT NULL,
  billing_cycle         ENUM('monthly','annual','trial') NOT NULL,
  start_date            DATE         NOT NULL,
  end_date              DATE         NOT NULL,
  amount_total          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  taxable_amount        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  gst_amount            DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  prorated_credit       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  upgrade_from_plan_id  INT UNSIGNED NULL,
  source                ENUM('online','manual','trial') NOT NULL,
  payment_id            BIGINT UNSIGNED NULL,
  status                ENUM('active','expired','cancelled','superseded') NOT NULL DEFAULT 'active',
  cancel_reason         VARCHAR(255) NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sub_trainer (trainer_id, end_date),
  KEY idx_sub_status (status, end_date),
  CONSTRAINT fk_sub_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id),
  CONSTRAINT fk_sub_plan FOREIGN KEY (plan_id) REFERENCES plans(id),
  CONSTRAINT fk_sub_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_events (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  gateway        VARCHAR(30)  NOT NULL,
  event_id       VARCHAR(120) NOT NULL,
  event_type     VARCHAR(80)  NULL,
  payload        MEDIUMTEXT   NOT NULL,
  signature_ok   TINYINT(1)   NOT NULL DEFAULT 0,
  processed_at   DATETIME     NULL,
  result         VARCHAR(255) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_webhook_event (gateway, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_sequences (
  fy       VARCHAR(9)   NOT NULL PRIMARY KEY COMMENT 'e.g. 2026-27',
  last_no  INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_no        VARCHAR(30)  NOT NULL,
  fy                VARCHAR(9)   NOT NULL,
  trainer_id        BIGINT UNSIGNED NOT NULL,
  subscription_id   BIGINT UNSIGNED NULL,
  payment_id        BIGINT UNSIGNED NULL,
  buyer_name        VARCHAR(150) NOT NULL,
  buyer_gstin       VARCHAR(15)  NULL,
  buyer_state_code  CHAR(2)      NULL,
  buyer_address     VARCHAR(255) NULL,
  place_of_supply   CHAR(2)      NULL,
  description       VARCHAR(255) NOT NULL,
  taxable           DECIMAL(10,2) NOT NULL,
  cgst              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  sgst              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  igst              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  total             DECIMAL(10,2) NOT NULL,
  issued_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invoice_no (invoice_no),
  KEY idx_inv_trainer (trainer_id, issued_at),
  CONSTRAINT fk_inv_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id),
  CONSTRAINT fk_inv_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS credit_notes (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_id  BIGINT UNSIGNED NOT NULL,
  amount      DECIMAL(10,2) NOT NULL,
  reason      VARCHAR(255) NOT NULL,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cn_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referrals (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  referrer_trainer_id   BIGINT UNSIGNED NOT NULL,
  referred_trainer_id   BIGINT UNSIGNED NOT NULL,
  status                ENUM('pending','rewarded','void') NOT NULL DEFAULT 'pending',
  rewarded_at           DATETIME     NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ref_referred (referred_trainer_id),
  CONSTRAINT fk_ref_referrer FOREIGN KEY (referrer_trainer_id) REFERENCES trainers(id),
  CONSTRAINT fk_ref_referred FOREIGN KEY (referred_trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mrr_snapshots (
  snap_date        DATE          NOT NULL PRIMARY KEY,
  mrr              DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  active_trainers  INT UNSIGNED  NOT NULL DEFAULT 0,
  trial_trainers   INT UNSIGNED  NOT NULL DEFAULT 0,
  new_mrr          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  churned_mrr      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  ai_cost          DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Trainees, packages, ledger, income
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS trainees (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id          BIGINT UNSIGNED NOT NULL,
  trainer_id       BIGINT UNSIGNED NOT NULL,
  name             VARCHAR(100) NOT NULL,
  gender           ENUM('male','female','other') NULL,
  dob              DATE         NULL,
  height_cm        DECIMAL(5,1) NULL,
  start_weight     DECIMAL(5,2) NULL,
  target_weight    DECIMAL(5,2) NULL,
  goal             ENUM('weight_loss','weight_gain','healthy_life','muscle_gain') NOT NULL DEFAULT 'weight_loss',
  activity_level   ENUM('sedentary','light','moderate','active','very_active') NOT NULL DEFAULT 'light',
  diet_type        ENUM('veg','nonveg','egg') NULL,
  address          VARCHAR(255) NULL,
  photo_path       VARCHAR(255) NULL,
  avatar_color     VARCHAR(7)   NULL,
  status           ENUM('active','paused','completed','left') NOT NULL DEFAULT 'active',
  joined_on        DATE         NOT NULL,
  onboarding_step  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  first_login_at   DATETIME     NULL,
  consent_done     TINYINT(1)   NOT NULL DEFAULT 0,
  allow_self_weight TINYINT(1)  NOT NULL DEFAULT 1,
  deleted_at       DATETIME     NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_trainee_membership (trainer_id, user_id),
  KEY idx_trainee_user (user_id),
  KEY idx_trainee_status (trainer_id, status),
  CONSTRAINT fk_trainee_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_trainee_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainee_packages (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id       BIGINT UNSIGNED NOT NULL,
  trainee_id       BIGINT UNSIGNED NOT NULL,
  package_name     VARCHAR(100) NOT NULL,
  amount           DECIMAL(10,2) NOT NULL,
  amount_received  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  shake_price      DECIMAL(10,2) NOT NULL,
  start_date       DATE         NOT NULL,
  end_date         DATE         NOT NULL,
  balance          DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'cache of package_transactions sum',
  allow_credit     TINYINT(1)   NOT NULL DEFAULT 0,
  status           ENUM('active','completed','expired','cancelled') NOT NULL DEFAULT 'active',
  deleted_at       DATETIME     NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_pkg_trainer (trainer_id, status, end_date),
  KEY idx_pkg_trainee (trainee_id, status),
  CONSTRAINT fk_pkg_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id),
  CONSTRAINT fk_pkg_trainee FOREIGN KEY (trainee_id) REFERENCES trainees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS package_transactions (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id     BIGINT UNSIGNED NOT NULL,
  trainee_id     BIGINT UNSIGNED NOT NULL,
  package_id     BIGINT UNSIGNED NOT NULL,
  type           ENUM('purchase','topup','shake','undo','refund','adjust','carry_forward') NOT NULL,
  amount         DECIMAL(10,2) NOT NULL COMMENT 'signed: credit +, debit -',
  balance_after  DECIMAL(10,2) NOT NULL,
  ref_type       VARCHAR(30)  NULL,
  ref_id         BIGINT UNSIGNED NULL,
  reason         VARCHAR(255) NULL,
  actor_type     ENUM('trainer','admin','system') NOT NULL DEFAULT 'trainer',
  actor_id       BIGINT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ptx_pkg (package_id, id),
  KEY idx_ptx_trainer (trainer_id, created_at),
  CONSTRAINT fk_ptx_pkg FOREIGN KEY (package_id) REFERENCES trainee_packages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shake_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id   BIGINT UNSIGNED NOT NULL,
  trainee_id   BIGINT UNSIGNED NOT NULL,
  package_id   BIGINT UNSIGNED NOT NULL,
  log_date     DATE         NOT NULL,
  amount       DECIMAL(10,2) NOT NULL COMMENT 'shake price snapshot',
  ticked_by    BIGINT UNSIGNED NULL,
  active_key   TINYINT      NULL DEFAULT 1 COMMENT '1 = active, NULL = undone (keeps unique per day)',
  undone_at    DATETIME     NULL,
  undo_reason  VARCHAR(255) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shake_day (trainee_id, log_date, active_key),
  KEY idx_shake_trainer (trainer_id, log_date),
  CONSTRAINT fk_shake_pkg FOREIGN KEY (package_id) REFERENCES trainee_packages(id),
  CONSTRAINT fk_shake_trainee FOREIGN KEY (trainee_id) REFERENCES trainees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id     BIGINT UNSIGNED NOT NULL,
  trainee_id     BIGINT UNSIGNED NOT NULL,
  visit_date     DATE         NOT NULL,
  check_in_time  TIME         NULL,
  source         ENUM('shake','manual') NOT NULL DEFAULT 'shake',
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_att_day (trainee_id, visit_date),
  KEY idx_att_trainer (trainer_id, visit_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainer_income (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id   BIGINT UNSIGNED NOT NULL,
  trainee_id   BIGINT UNSIGNED NULL,
  package_id   BIGINT UNSIGNED NULL,
  category     ENUM('package_fee','renewal','topup','product_sale','other') NOT NULL,
  amount       DECIMAL(10,2) NOT NULL,
  mode         ENUM('cash','upi','card','bank','other') NOT NULL DEFAULT 'cash',
  received_on  DATE         NOT NULL,
  note         VARCHAR(255) NULL,
  deleted_at   DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_inc_trainer (trainer_id, received_on),
  CONSTRAINT fk_inc_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainer_expenses (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id   BIGINT UNSIGNED NOT NULL,
  category     ENUM('rent','products','salary','utilities','marketing','other') NOT NULL DEFAULT 'other',
  amount       DECIMAL(10,2) NOT NULL,
  spent_on     DATE         NOT NULL,
  note         VARCHAR(255) NULL,
  deleted_at   DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_exp_trainer (trainer_id, spent_on),
  CONSTRAINT fk_exp_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Nutrition, meals, AI, water, body metrics
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS nutrition_targets (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id      BIGINT UNSIGNED NOT NULL,
  trainee_id      BIGINT UNSIGNED NOT NULL,
  kcal            SMALLINT UNSIGNED NOT NULL,
  protein_g       SMALLINT UNSIGNED NOT NULL,
  carbs_g         SMALLINT UNSIGNED NOT NULL,
  fat_g           SMALLINT UNSIGNED NOT NULL,
  water_ml        SMALLINT UNSIGNED NOT NULL DEFAULT 3000,
  effective_from  DATE         NOT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_nt_trainee (trainee_id, effective_from),
  CONSTRAINT fk_nt_trainee FOREIGN KEY (trainee_id) REFERENCES trainees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meal_logs (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id      BIGINT UNSIGNED NOT NULL,
  trainee_id      BIGINT UNSIGNED NOT NULL,
  log_date        DATE         NOT NULL,
  meal_type       ENUM('breakfast','lunch','tea','snacks','dinner') NOT NULL,
  photo_path      VARCHAR(255) NULL,
  thumb_path      VARCHAR(255) NULL,
  status          ENUM('pending','analysed','confirmed','failed','manual') NOT NULL DEFAULT 'pending',
  items           JSON         NULL,
  ai_kcal         SMALLINT UNSIGNED NULL,
  ai_confidence   DECIMAL(3,2) NULL,
  kcal            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  protein_g       DECIMAL(6,1) NOT NULL DEFAULT 0,
  carbs_g         DECIMAL(6,1) NOT NULL DEFAULT 0,
  fat_g           DECIMAL(6,1) NOT NULL DEFAULT 0,
  source          ENUM('ai','manual','trainer') NOT NULL DEFAULT 'ai',
  trainer_edited  TINYINT(1)   NOT NULL DEFAULT 0,
  over_target     TINYINT(1)   NOT NULL DEFAULT 0,
  note            VARCHAR(255) NULL,
  deleted_at      DATETIME     NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_meal_trainee (trainee_id, log_date),
  KEY idx_meal_trainer (trainer_id, log_date),
  CONSTRAINT fk_meal_trainee FOREIGN KEY (trainee_id) REFERENCES trainees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_requests (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id        BIGINT UNSIGNED NOT NULL,
  trainee_id        BIGINT UNSIGNED NOT NULL,
  meal_log_id       BIGINT UNSIGNED NULL,
  model             VARCHAR(60)  NOT NULL,
  input_tokens      INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens     INT UNSIGNED NOT NULL DEFAULT 0,
  price_in_per_m    DECIMAL(8,4) NOT NULL,
  price_out_per_m   DECIMAL(8,4) NOT NULL,
  usd_rate          DECIMAL(8,4) NOT NULL,
  cost_inr          DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
  latency_ms        INT UNSIGNED NULL,
  status            ENUM('success','failed','timeout') NOT NULL,
  counts_to_cap     TINYINT(1)   NOT NULL DEFAULT 1,
  error             VARCHAR(255) NULL,
  req_date          DATE         NOT NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ai_trainer (trainer_id, created_at),
  KEY idx_ai_trainee_day (trainee_id, req_date, counts_to_cap)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS water_logs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NOT NULL,
  trainee_id  BIGINT UNSIGNED NOT NULL,
  log_date    DATE         NOT NULL,
  ml          SMALLINT     NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_water_trainee (trainee_id, log_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS body_metrics (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id     BIGINT UNSIGNED NOT NULL,
  trainee_id     BIGINT UNSIGNED NOT NULL,
  measured_on    DATE         NOT NULL,
  weight         DECIMAL(5,2) NULL,
  waist          DECIMAL(5,1) NULL,
  chest          DECIMAL(5,1) NULL,
  hip            DECIMAL(5,1) NULL,
  arm            DECIMAL(5,1) NULL,
  body_fat       DECIMAL(4,1) NULL,
  visceral_fat   DECIMAL(4,1) NULL,
  muscle_pct     DECIMAL(4,1) NULL,
  metabolic_age  TINYINT UNSIGNED NULL,
  bmr            SMALLINT UNSIGNED NULL,
  body_photo_path VARCHAR(255) NULL COMMENT 'private, never sent to AI',
  entered_by     ENUM('trainer','trainee') NOT NULL DEFAULT 'trainer',
  deleted_at     DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_bm_trainee (trainee_id, measured_on),
  CONSTRAINT fk_bm_trainee FOREIGN KEY (trainee_id) REFERENCES trainees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainee_daily_summary (
  trainee_id    BIGINT UNSIGNED NOT NULL,
  sum_date      DATE         NOT NULL,
  trainer_id    BIGINT UNSIGNED NOT NULL,
  kcal          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  protein_g     DECIMAL(6,1) NOT NULL DEFAULT 0,
  carbs_g       DECIMAL(6,1) NOT NULL DEFAULT 0,
  fat_g         DECIMAL(6,1) NOT NULL DEFAULT 0,
  water_ml      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  meals_count   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  shake_taken   TINYINT(1)   NOT NULL DEFAULT 0,
  target_kcal   SMALLINT UNSIGNED NULL,
  over_target   TINYINT(1)   NOT NULL DEFAULT 0,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (trainee_id, sum_date),
  KEY idx_tds_trainer (trainer_id, sum_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Tutorials, growth features
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS videos (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id   BIGINT UNSIGNED NOT NULL,
  title        VARCHAR(150) NOT NULL,
  description  TEXT         NULL,
  category     ENUM('diet','exercise','shake','lifestyle','other') NOT NULL DEFAULT 'other',
  youtube_url  VARCHAR(255) NOT NULL,
  youtube_id   VARCHAR(20)  NOT NULL,
  assign_all   TINYINT(1)   NOT NULL DEFAULT 1,
  status       ENUM('live','hidden') NOT NULL DEFAULT 'live',
  deleted_at   DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_vid_trainer (trainer_id, status),
  CONSTRAINT fk_vid_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS video_assignments (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  video_id    BIGINT UNSIGNED NOT NULL,
  trainee_id  BIGINT UNSIGNED NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_va (video_id, trainee_id),
  CONSTRAINT fk_va_video FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS video_views (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  video_id          BIGINT UNSIGNED NOT NULL,
  trainee_id        BIGINT UNSIGNED NOT NULL,
  progress_percent  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  watched_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_vv (video_id, trainee_id),
  CONSTRAINT fk_vv_video FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leads (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id            BIGINT UNSIGNED NOT NULL,
  name                  VARCHAR(100) NOT NULL,
  phone                 VARCHAR(15)  NOT NULL,
  source                VARCHAR(40)  NULL,
  stage                 ENUM('new','trial','converted','lost') NOT NULL DEFAULT 'new',
  trial_days            TINYINT UNSIGNED NULL,
  follow_up_on          DATE         NULL,
  note                  VARCHAR(255) NULL,
  converted_trainee_id  BIGINT UNSIGNED NULL,
  deleted_at            DATETIME     NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_lead_trainer (trainer_id, stage, follow_up_on),
  CONSTRAINT fk_lead_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenges (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NOT NULL,
  title       VARCHAR(120) NOT NULL,
  start_date  DATE         NOT NULL,
  end_date    DATE         NOT NULL,
  metric      ENUM('weight_loss_pct','weight_loss_kg','logging_streak') NOT NULL DEFAULT 'weight_loss_pct',
  status      ENUM('upcoming','running','finished') NOT NULL DEFAULT 'upcoming',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ch_trainer (trainer_id, status),
  CONSTRAINT fk_ch_trainer FOREIGN KEY (trainer_id) REFERENCES trainers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenge_members (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  challenge_id  BIGINT UNSIGNED NOT NULL,
  trainee_id    BIGINT UNSIGNED NOT NULL,
  start_weight  DECIMAL(5,2) NULL,
  joined_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cm (challenge_id, trainee_id),
  CONSTRAINT fk_cm_ch FOREIGN KEY (challenge_id) REFERENCES challenges(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meal_plan_templates (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainer_id  BIGINT UNSIGNED NULL COMMENT 'NULL = global template',
  title       VARCHAR(120) NOT NULL,
  diet_type   ENUM('veg','nonveg','egg') NOT NULL DEFAULT 'veg',
  kcal        SMALLINT UNSIGNED NOT NULL,
  plan        JSON         NOT NULL COMMENT '[{meal_type, items:[...]}]',
  deleted_at  DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_mpt_trainer (trainer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trainee_meal_plans (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  trainee_id   BIGINT UNSIGNED NOT NULL,
  template_id  BIGINT UNSIGNED NOT NULL,
  assigned_on  DATE         NOT NULL,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tmp_trainee (trainee_id, is_active),
  CONSTRAINT fk_tmp_tpl FOREIGN KEY (template_id) REFERENCES meal_plan_templates(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Notifications
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     BIGINT UNSIGNED NOT NULL,
  role        ENUM('trainer','trainee') NOT NULL,
  title       VARCHAR(120) NOT NULL,
  body        VARCHAR(255) NOT NULL,
  type        VARCHAR(40)  NOT NULL,
  data        JSON         NULL,
  read_at     DATETIME     NULL,
  pushed_at   DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_notif_user (user_id, role, read_at),
  KEY idx_notif_push (pushed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_prefs (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id   BIGINT UNSIGNED NOT NULL,
  type      VARCHAR(40)  NOT NULL,
  at_time   TIME         NULL,
  enabled   TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_np (user_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;


-- Self sign-up users of the general FitSmart app (no trainer needed).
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
  kind           ENUM('text','photo') NOT NULL DEFAULT 'text',
  input_hash     CHAR(40)     NULL,
  model          VARCHAR(60)  NOT NULL,
  input_tokens   INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
  cost_inr       DECIMAL(10,4) NOT NULL DEFAULT 0,
  latency_ms     INT UNSIGNED NOT NULL DEFAULT 0,
  status         ENUM('success','failed','timeout') NOT NULL,
  error          VARCHAR(255) NULL,
  result_json    JSON         NULL,
  req_date       DATE         NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mai_member_date (member_id, req_date),
  KEY idx_mai_hash (input_hash),
  KEY idx_mai_date_kind (req_date, kind),
  CONSTRAINT fk_mai_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES
  ('member_ai_photos_per_day', '5', 'ai'), ('member_ai_text_per_day', '25', 'ai'), ('member_ai_daily_budget_inr', '150', 'ai');

-- ---- 008: sessions, stock, trainer videos (same as migrations/008) ----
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

INSERT IGNORE INTO schema_migrations (version) VALUES ('001_init');
INSERT IGNORE INTO schema_migrations (version) VALUES ('003_members');
INSERT IGNORE INTO schema_migrations (version) VALUES ('004_member_login_fix_and_club_code');
INSERT IGNORE INTO schema_migrations (version) VALUES ('005_member_days_and_club_requests');
INSERT IGNORE INTO schema_migrations (version) VALUES ('006_member_food_logs');
