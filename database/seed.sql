-- =====================================================================
-- FitSmart - Seed data
-- Import AFTER schema.sql.
-- Default owner login: admin@fitsmart.local / ChangeMe@123  (change it on first login)
-- =====================================================================
SET NAMES utf8mb4;
SET time_zone = '+05:30';

-- Owner admin
INSERT INTO admins (name, email, password_hash, role) VALUES
('Owner', 'admin@fitsmart.local', '$2y$10$QjJ/DSYRr9vcWYFIL5hdPeCv5AgT.r2GbX/9xqRpXNcRJ8koil6bO', 'super');

-- Plans (prices are GST inclusive, editable in Owner panel -> Plans)
INSERT INTO plans (code, name, min_trainees, max_trainees, price_monthly, price_annual, gst_percent, ai_photos_per_day, video_limit, tutorials_enabled, is_trial, sort_order) VALUES
('trial',   'Free Trial', 0,   5,    0.00,     0.00, 18.00, 6, 10,  1, 1, 0),
('starter', 'Starter',    1,  10,  499.00,  4990.00, 18.00, 6, 50,  1, 0, 1),
('growth',  'Growth',    11,  25,  899.00,  8990.00, 18.00, 6, 100, 1, 0, 2),
('pro',     'Pro',       26,  50, 1499.00, 14990.00, 18.00, 6, 200, 1, 0, 3),
('centre',  'Centre',    51, 100, 2499.00, 24990.00, 18.00, 6, 500, 1, 0, 4);

-- Settings
INSERT INTO settings (setting_key, setting_value, setting_group) VALUES
('app_name',              'FitSmart',                     'general'),
('support_phone',         '',                          'general'),
('support_email',         '',                          'general'),
('policy_version',        '2026-11',                   'general'),
('owner_legal_name',      '',                          'billing'),
('owner_gstin',           '',                          'billing'),
('owner_state_code',      '09',                        'billing'),
('owner_address',         '',                          'billing'),
('invoice_prefix',        'FS',                        'billing'),
('trial_days',            '14',                        'billing'),
('grace_days',            '3',                         'billing'),
('purge_after_days',      '90',                        'billing'),
('ai_enabled',            '1',                         'ai'),
('ai_model',              'claude-haiku-5-5',          'ai'),
('ai_price_in_per_m',     '0.10',                      'ai'),
('ai_price_out_per_m',    '0.50',                      'ai'),
('usd_inr_rate',          '88.00',                     'ai'),
('ai_monthly_cap_inr',    '300',                       'ai'),
('calorie_floor_female',  '1200',                      'nutrition'),
('calorie_floor_male',    '1500',                      'nutrition'),
('target_tolerance_pct',  '10',                        'nutrition'),
('shake_undo_days',       '3',                         'nutrition'),
('reviewer_otp',          '123456',                    'internal');

-- Store reviewer accounts (Apple / Google review). Fixed OTP 123456 works ONLY for is_reviewer = 1.
INSERT INTO users (id, phone, is_reviewer) VALUES
(1, '9000000001', 1),
(2, '9000000002', 1);

INSERT INTO trainers (id, user_id, name, center_name, city, state_code, plan_id, sub_status, sub_end_date, referral_code, signup_source)
VALUES (1, 1, 'Demo Trainer', 'Demo Wellness Centre', 'Lucknow', '09',
        (SELECT id FROM plans WHERE code='starter'), 'active', DATE_ADD(CURDATE(), INTERVAL 365 DAY), 'DEMO0001', 'seed');

INSERT INTO trainees (id, user_id, trainer_id, name, gender, dob, height_cm, start_weight, target_weight, goal, activity_level, diet_type, status, joined_on, consent_done)
VALUES (1, 2, 1, 'Demo Trainee', 'female', '1992-05-10', 160.0, 78.00, 65.00, 'weight_loss', 'light', 'veg', 'active', CURDATE(), 0);

INSERT INTO trainee_packages (id, trainer_id, trainee_id, package_name, amount, amount_received, shake_price, start_date, end_date, balance, status)
VALUES (1, 1, 1, '20-day Wellness Package', 5000.00, 5000.00, 250.00, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 5000.00, 'active');

INSERT INTO package_transactions (trainer_id, trainee_id, package_id, type, amount, balance_after, reason, actor_type)
VALUES (1, 1, 1, 'purchase', 5000.00, 5000.00, 'Seed package', 'system');

INSERT INTO trainer_income (trainer_id, trainee_id, package_id, category, amount, mode, received_on, note)
VALUES (1, 1, 1, 'package_fee', 5000.00, 'cash', CURDATE(), 'Seed package');

INSERT INTO nutrition_targets (trainer_id, trainee_id, kcal, protein_g, carbs_g, fat_g, water_ml, effective_from)
VALUES (1, 1, 1500, 113, 150, 50, 3000, CURDATE());

INSERT INTO body_metrics (trainer_id, trainee_id, measured_on, weight, waist, entered_by)
VALUES (1, 1, CURDATE(), 78.00, 92.0, 'trainer');

-- Global meal-plan templates
INSERT INTO meal_plan_templates (trainer_id, title, diet_type, kcal, plan) VALUES
(NULL, 'Veg 1500 kcal', 'veg', 1500, '[{"meal_type":"breakfast","items":["Protein shake","1 fruit"]},{"meal_type":"lunch","items":["2 roti","1 bowl dal","1 bowl sabzi","salad"]},{"meal_type":"tea","items":["Green tea","Roasted chana 30 g"]},{"meal_type":"dinner","items":["Protein shake","1 bowl vegetable soup"]}]'),
(NULL, 'Non-veg 1800 kcal', 'nonveg', 1800, '[{"meal_type":"breakfast","items":["Protein shake","2 boiled eggs"]},{"meal_type":"lunch","items":["2 roti","150 g chicken curry","salad"]},{"meal_type":"tea","items":["Tea without sugar","1 fruit"]},{"meal_type":"dinner","items":["Grilled fish 150 g","sauteed vegetables"]}]');

INSERT IGNORE INTO schema_migrations (version) VALUES ('002_seed');
