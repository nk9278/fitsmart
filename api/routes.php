<?php
declare(strict_types=1);

/** @var Router $r */
$T = ['role' => 'trainer'];
$E = ['role' => 'trainee'];
$TI = ['role' => 'trainer', 'idempotent' => true];
$EI = ['role' => 'trainee', 'idempotent' => true];
$M = ['role' => 'member'];

// Public
$r->get('/common/app-config', fn() => CommonController::appConfig());
$r->get('/common/tutorials', fn() => VideoController::tutorials());

// Auth
$r->post('/auth/send-otp', fn() => AuthController::sendOtp());
$r->post('/auth/verify-otp', fn() => AuthController::verifyOtp());
$r->post('/auth/set-pin', fn() => AuthController::setPin());
$r->post('/auth/login-pin', fn() => AuthController::loginPin());
$r->post('/auth/logout', fn() => AuthController::logout());

// Common (any logged-in role)
$r->get('/common/me', fn() => CommonController::me());
$r->post('/common/switch-role', fn() => CommonController::switchRole());
$r->post('/common/fcm-token', fn() => CommonController::fcmToken());
$r->get('/common/notifications', fn() => CommonController::notifications());
$r->post('/common/notifications/read', fn() => CommonController::notificationsRead());
$r->get('/common/notification-prefs', fn() => CommonController::prefs());
$r->put('/common/notification-prefs', fn() => CommonController::prefsUpdate());
$r->get('/common/consents', fn() => CommonController::consents());
$r->post('/common/consents', fn() => CommonController::consentsGrant());
$r->post('/common/consents/withdraw', fn() => CommonController::consentsWithdraw());
$r->post('/common/account/delete-otp', fn() => CommonController::deleteOtp());
$r->post('/common/account/delete', fn() => CommonController::deleteAccount());
$r->get('/common/export', fn() => CommonController::export());
$r->get('/common/branding', fn() => CommonController::branding());
$r->post('/sync/batch', fn() => CommonController::syncBatch());

// Trainer
$r->get('/trainer/home', fn() => TrainerController::home(), $T);
$r->get('/trainer/dashboard', fn() => TrainerController::dashboard(), $T);
$r->get('/trainer/trainees', fn() => TrainerController::trainees(), $T);
$r->post('/trainer/trainees', fn() => TrainerController::traineeCreate(), $TI);
$r->get('/trainer/trainees/{id}', fn($p) => TrainerController::traineeShow($p), $T);
$r->put('/trainer/trainees/{id}', fn($p) => TrainerController::traineeUpdate($p), $T);
$r->post('/trainer/trainees/{id}/status', fn($p) => TrainerController::traineeStatus($p), $T);
$r->get('/trainer/trainees/{id}/invite', fn($p) => TrainerController::traineeInvite($p), $T);
$r->get('/trainer/trainees/{id}/meals', fn($p) => TrainerController::traineeMeals($p), $T);
$r->get('/trainer/trainees/{id}/progress', fn($p) => TrainerController::traineeProgress($p), $T);
$r->post('/trainer/trainees/{id}/metrics', fn($p) => TrainerController::traineeMetrics($p), $TI);
$r->post('/trainer/trainees/{id}/body-photo', fn($p) => TrainerController::traineeBodyPhoto($p), $T);
$r->get('/trainer/trainees/{id}/targets/suggest', fn($p) => TrainerController::targetSuggest($p), $T);
$r->put('/trainer/trainees/{id}/targets', fn($p) => TrainerController::targetUpdate($p), $T);
$r->post('/trainer/trainees/{id}/packages', fn($p) => TrainerController::packageCreate($p), $TI);
$r->post('/trainer/trainees/{id}/meal-plan', fn($p) => TrainerController::mealPlanAssign($p), $T);
$r->put('/trainer/packages/{id}', fn($p) => TrainerController::packageUpdate($p), $T);
$r->post('/trainer/packages/{id}/topup', fn($p) => TrainerController::packageTopup($p), $TI);
$r->post('/trainer/packages/{id}/refund', fn($p) => TrainerController::packageRefund($p), $TI);
$r->post('/trainer/packages/{id}/adjust', fn($p) => TrainerController::packageAdjust($p), $TI);
$r->get('/trainer/packages/{id}/ledger', fn($p) => TrainerController::packageLedger($p), $T);
$r->put('/trainer/meals/{id}', fn($p) => TrainerController::mealUpdate($p), $T);
$r->get('/trainer/shakes', fn() => TrainerController::shakes(), $T);
$r->post('/trainer/shakes', fn() => TrainerController::shakeTick(), $TI);
$r->post('/trainer/shakes/bulk', fn() => TrainerController::shakeBulk(), $TI);
$r->delete('/trainer/shakes/{id}', fn($p) => TrainerController::shakeUndo($p), $T);
$r->get('/trainer/income', fn() => TrainerController::income(), $T);
$r->post('/trainer/income', fn() => TrainerController::incomeCreate(), $TI);
$r->put('/trainer/income/{id}', fn($p) => TrainerController::incomeUpdate($p), $T);
$r->delete('/trainer/income/{id}', fn($p) => TrainerController::incomeDelete($p), $T);
$r->get('/trainer/expenses', fn() => TrainerController::expenses(), $T);
$r->post('/trainer/expenses', fn() => TrainerController::expenseCreate(), $TI);
$r->put('/trainer/expenses/{id}', fn($p) => TrainerController::expenseUpdate($p), $T);
$r->delete('/trainer/expenses/{id}', fn($p) => TrainerController::expenseDelete($p), $T);
$r->get('/trainer/reports/income', fn() => TrainerController::incomeReport(), $T);
// Sessions: selfie check-in, session setup, stock
$r->get('/trainer/checkins', fn() => SessionController::checkins(), $T);
$r->get('/trainer/session-setup', fn() => SessionController::setup(), $T);
$r->put('/trainer/session-setup', fn() => SessionController::saveSetup(), $T);
$r->get('/trainer/products', fn() => SessionController::products(), $T);
$r->post('/trainer/products', fn() => SessionController::productCreate(), $TI);
$r->put('/trainer/products/{id}', fn($p) => SessionController::productUpdate($p), $T);
$r->delete('/trainer/products/{id}', fn($p) => SessionController::productDelete($p), $T);
$r->post('/trainer/products/{id}/stock', fn($p) => SessionController::productStock($p), $TI);
$r->get('/trainer/products/{id}/moves', fn($p) => SessionController::productMoves($p), $T);
$r->get('/trainer/videos/agreement', fn() => VideoController::agreement(), $T);
$r->post('/trainer/videos/agreement', fn() => VideoController::accept(), $T);
$r->post('/trainer/videos/upload', fn() => VideoController::start(), $TI);
$r->post('/trainer/videos/{id}/chunk', fn($p) => VideoController::chunk($p), $T);
$r->post('/trainer/videos/{id}/finish', fn($p) => VideoController::finish($p), $T);
$r->post('/trainer/videos/{id}/retry', fn($p) => VideoController::retry($p), $T);
$r->get('/trainer/videos', fn() => TrainerController::videos(), $T);
$r->post('/trainer/videos', fn() => TrainerController::videoCreate(), $TI);
$r->put('/trainer/videos/{id}', fn($p) => TrainerController::videoUpdate($p), $T);
$r->delete('/trainer/videos/{id}', fn($p) => TrainerController::videoDelete($p), $T);
$r->get('/trainer/videos/{id}/views', fn($p) => TrainerController::videoViews($p), $T);
$r->get('/trainer/leads', fn() => TrainerController::leads(), $T);
$r->post('/trainer/leads', fn() => TrainerController::leadCreate(), $TI);
$r->put('/trainer/leads/{id}', fn($p) => TrainerController::leadUpdate($p), $T);
$r->delete('/trainer/leads/{id}', fn($p) => TrainerController::leadDelete($p), $T);
$r->post('/trainer/leads/{id}/convert', fn($p) => TrainerController::leadConvert($p), $TI);
$r->get('/trainer/challenges', fn() => TrainerController::challenges(), $T);
$r->post('/trainer/challenges', fn() => TrainerController::challengeCreate(), $TI);
$r->get('/trainer/challenges/{id}', fn($p) => TrainerController::challengeShow($p), $T);
$r->post('/trainer/challenges/{id}/members', fn($p) => TrainerController::challengeMembers($p), $T);
$r->get('/trainer/meal-plans', fn() => TrainerController::mealPlans(), $T);
$r->post('/trainer/meal-plans', fn() => TrainerController::mealPlanCreate(), $TI);
$r->get('/trainer/plan', fn() => TrainerController::plan(), $T);
$r->get('/trainer/invoices', fn() => TrainerController::invoices(), $T);
$r->get('/trainer/profile', fn() => TrainerController::profile(), $T);
$r->put('/trainer/profile', fn() => TrainerController::profileUpdate(), $T);
$r->post('/trainer/profile/logo', fn() => TrainerController::profileLogo(), $T);
$r->get('/trainer/referral', fn() => TrainerController::referral(), $T);
$r->get('/trainer/club-code', fn() => TrainerController::clubCode(), $T);

// Trainee
$r->get('/trainee/home', fn() => TraineeController::home(), $E);
$r->post('/trainee/meals/photo', fn() => TraineeController::mealPhoto(), $EI);
$r->post('/trainee/meals/manual', fn() => TraineeController::mealManual(), $EI);
$r->post('/trainee/meals/{id}/confirm', fn($p) => TraineeController::mealConfirm($p), $EI);
$r->get('/trainee/meals', fn() => TraineeController::meals(), $E);
$r->delete('/trainee/meals/{id}', fn($p) => TraineeController::mealDelete($p), $E);
$r->post('/trainee/water', fn() => TraineeController::water(), $EI);
$r->get('/trainee/progress', fn() => TraineeController::progress(), $E);
$r->post('/trainee/metrics', fn() => TraineeController::metrics(), $EI);
$r->get('/trainee/wallet', fn() => TraineeController::wallet(), $E);
$r->get('/trainee/checkin', fn() => SessionController::traineeToday(), $E);
$r->post('/trainee/checkin', fn() => SessionController::checkin(), $EI);
$r->get('/trainee/videos', fn() => TraineeController::videos(), $E);
$r->post('/trainee/videos/{id}/watched', fn($p) => TraineeController::videoWatched($p), $E);
$r->get('/trainee/meal-plan', fn() => TraineeController::mealPlan(), $E);
$r->get('/trainee/challenges', fn() => TraineeController::challenges(), $E);
$r->get('/trainee/profile', fn() => TraineeController::profile(), $E);
$r->post('/trainee/profile/photo', fn() => TraineeController::profilePhoto(), $E);

// General app (self sign-up members)
$r->get('/member/profile', fn() => MemberController::profile(), $M);
$r->post('/member/profile', fn() => MemberController::saveProfile(), $M);
$r->get('/member/home', fn() => MemberController::home(), $M);
$r->get('/member/club', fn() => MemberController::clubCheck(), $M);
$r->post('/member/club/join', fn() => MemberController::joinClub(), $M);
$r->post('/member/club/request', fn() => MemberController::clubRequest(), $M);
$r->post('/member/day', fn() => MemberController::saveDay(), $M);
$r->post('/member/become-trainer', fn() => MemberController::becomeTrainer(), $M);
$r->post('/member/food/parse', fn() => FoodController::parse(), $M);
$r->post('/member/food/photo', fn() => FoodController::photo(), $M);
$r->post('/member/food', fn() => FoodController::save(), $M);
$r->get('/member/food/today', fn() => FoodController::today(), $M);
$r->delete('/member/food/{id}', fn($p) => FoodController::delete($p), $M);
