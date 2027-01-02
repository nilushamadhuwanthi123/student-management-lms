<?php

declare(strict_types=1);

/**
 * Settings that said "saved" and then did nothing.
 *
 *  - Deletion settings, and the three deactivation numbers: nothing read them.
 *  - The teacher's photo on Website Content: the upload was dropped.
 *  - The eye beside the Classes, Events and Downloads headings, and two of
 *    the three letterings.
 *  - Dashboard items for students and parents, who have another home page.
 *  - Notices set for later, on a server with no timer of its own.
 *
 * Changes nothing it does not put back. Run:  php tests/settings_do_something.php
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/app.php';
require_once $root . '/config/database.php';
require_once $root . '/config/lang.php';
spl_autoload_register(static function (string $class) use ($root): void {
    $f = str_starts_with($class, 'App\\') ? $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php' : $root . '/app/Models/' . $class . '.php';
    if (is_file($f)) { require_once $f; }
});

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $more = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $more === '' ? '' : '   -- ' . $more);
};
$read = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);
$db = Database::connect();

// ---- Website Content --------------------------------------------------
$settings = $read('app/Controllers/SettingsController.php');
$ok('the teacher\'s photo or video is stored', (bool) preg_match('/in_array\([^)]*TYPE_IMAGE[^)]*TYPE_MEDIA/', $settings));
$blind = [];
foreach (['classes-landing', 'events', 'downloads'] as $page) {
    if (str_contains($read("app/Views/public/{$page}.php"), '$sc->get(')) { $blind[] = $page; }
}
$ok('every page asks whether a line is hidden', $blind === [], implode(', ', $blind));
$fonts = App\Services\SiteContentService::FONTS;
$ok('the letterings are not the same one twice', count(array_unique(array_map(static fn (array $f): string => $f[1] . $f[2], $fonts))) === count($fonts));
$ok('each lettering is fetched when it is chosen', str_contains($read('app/Views/layouts/public.php'), "=== 'poppins' ? '&family=Poppins"));
$ok('and nothing on the page overrules it', !preg_match("/\\.public-layout[^{]*\\{\\s*font-family:\\s*'Inter'/", $read('app/Views/public/_site.php')));

// ---- who sees what ----------------------------------------------------
$nav = $read('app/Views/layouts/admin.php');
foreach (array_keys(Setting::FEATURE_ROLES) as $key) {
    if (!str_contains($nav, "\$featureOn('{$key}')")) { $ok("feature {$key} changes the menu", false); }
}
$ok('the assistant is offered only to those who have it', Setting::FEATURE_ROLES['ai_assistant'] === ['student', 'parent']);
$dash = $read('app/Views/dashboard/index.php');
$unused = array_filter(array_keys(Setting::DASHBOARD_WIDGETS), static fn (string $k): bool => preg_match('/if \(\$canSee\(\'' . $k . '\'\)\)/', $dash) !== 1);
$ok('every dashboard item has its own switch', $unused === [], implode(', ', $unused));
$ok('deletion settings are read when a student is deleted', str_contains($read('app/Controllers/StudentController.php'), 'getDeletionSettings()'));

// ---- unpaid months: a child, a class, and bills ------------------------
$db->beginTransaction();
try {
    $class = (int) $db->query("SELECT id FROM classes WHERE status = 'active' LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO students (student_id_display, full_name, password_hash, status, created_at, updated_at) VALUES ('ZZTSET1', 'ZZ Settings', '-', 'active', NOW(), NOW())");
    $student = (int) $db->lastInsertId();
    $db->exec("INSERT INTO enrollments (student_id, class_id, enrollment_status, scholarship_type) VALUES ($student, $class, 'active', 'full_payment')");
    $enrolment = (int) $db->lastInsertId();
    $risk = new FeeRisk();
    $ok('a child who has just joined owes nothing', $risk->standing($student) === []);
    for ($i = 2; $i <= 4; $i++) {
        $month = date('Y-m-01', strtotime("first day of -{$i} month"));
        $db->exec("INSERT INTO payments (student_id, class_id, enrollment_id, month_year, amount_due, amount_paid, payment_status) VALUES ($student, $class, $enrolment, '$month', 1000, 0, 'pending')");
    }
    $row = $risk->standing($student)[0] ?? [];
    $limits = $risk->limits();
    $want = 3 >= $limits['auto'] ? 'deactivated' : (3 >= $limits['high'] ? 'high_risk' : (3 >= $limits['grace'] ? 'grace' : 'safe'));
    $ok('three unpaid bills are three months', (int) ($row['months'] ?? 0) === 3);
    $ok('and the numbers in Settings decide what that means', ($row['state'] ?? '') === $want, ($row['state'] ?? '-') . ' not ' . $want);
    $risk->checkAndUpdateRiskStates($student);
    $ok('looking at one student never switches them off', $db->query("SELECT status FROM students WHERE id = $student")->fetchColumn() === 'active');
    $db->exec("UPDATE enrollments SET scholarship_type = 'free_card' WHERE id = $enrolment");
    $ok('a free card is never behind', $risk->standing($student) === []);
} catch (Throwable $e) {
    $ok('unpaid months', false, $e->getMessage());
}
$db->rollBack();

// ---- switched off for unpaid months, and let back in by the office -----
$db->beginTransaction();
try {
    $db->exec("INSERT INTO students (student_id_display, full_name, password_hash, status, created_at, updated_at) VALUES ('ZZTSET2', 'ZZ Nights', '-', 'active', NOW(), NOW())");
    $student = (int) $db->lastInsertId();
    $db->exec("INSERT INTO enrollments (student_id, class_id, enrollment_status, scholarship_type) VALUES ($student, $class, 'active', 'full_payment')");
    $enrolment = (int) $db->lastInsertId();
    $db->exec("INSERT INTO deactivation_settings (setting_key, setting_value) VALUES ('auto_deactivation_on', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
    $risk = new FeeRisk();
    for ($i = 2; $i < 2 + $risk->limits()['auto']; $i++) {
        $month = date('Y-m-01', strtotime("first day of -{$i} month"));
        $db->exec("INSERT INTO payments (student_id, class_id, enrollment_id, month_year, amount_due, amount_paid, payment_status) VALUES ($student, $class, $enrolment, '$month', 1000, 0, 'pending')");
    }
    $status = static fn (): string => (string) $db->query("SELECT status FROM students WHERE id = $student")->fetchColumn();
    $risk->checkAndUpdateRiskStates();
    $ok('the limit is reached: switched off', $status() === 'deactivated', $status());
    $risk->checkAndUpdateRiskStates();
    (new Student())->reactivate($student);
    $risk->checkAndUpdateRiskStates();
    $ok('the office lets them back in, and the next night leaves them in', $status() === 'active', $status());
} catch (Throwable $e) {
    $ok('switched off and back', false, $e->getMessage());
}
$db->rollBack();

// ---- a seminar with more seats, and a quiz with one question fewer -----
$db->beginTransaction();
try {
    $by = (int) $db->query("SELECT id FROM users WHERE role = 'super_admin' ORDER BY id LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO seminars (title, event_date, target_scope, registration_required, max_capacity, status, created_by) VALUES ('ZZ seats', '2031-01-01', 'all', 1, 1, 'published', $by)");
    $seminar = (int) $db->lastInsertId();
    $seats = new App\Services\SeminarService($db);
    foreach ([1, 2, 3] as $who) { $seats->register($seminar, 'student', 99000000 + $who); }
    $db->exec("UPDATE seminars SET max_capacity = 2 WHERE id = $seminar");
    $seats->seatTheWaiting($seminar);
    $ok('one more seat goes to the one who waited longest', $seats->registrationCount($seminar) === 2 && $seats->waitlistCount($seminar) === 1
        && $seats->registrationStatus($seminar, 'student', 99000002) === 'registered');
    $ok('and the seminar form does that', str_contains($read('app/Controllers/SeminarController.php'), '->seatTheWaiting('));
    $ok('an answer to a question taken out is not a database error', str_contains($read('app/Services/QuizService.php'), 'This question is not in the quiz any more.'));
} catch (Throwable $e) {
    $ok('seats', false, $e->getMessage());
}
$db->rollBack();

// ---- an approval whose approver has gone, and a parent's reset code ----
$db->beginTransaction();
try {
    $boss = (int) $db->query("SELECT id FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO users (user_id_display, role, full_name, password_hash, status) VALUES ('ZZTSET4', 'coordinator', 'ZZ Gone', 'x', 'active')");
    $gone = (int) $db->lastInsertId();
    $flow = new Workflow();
    $ok('the one it waits for may answer, the super admin may not yet', $flow->mayDecide($gone, $gone) && !$flow->mayDecide($gone, $boss));
    $db->exec("UPDATE users SET status = 'inactive' WHERE id = $gone");
    $ok('switched off: the super admin answers instead', $flow->mayDecide($gone, $boss));
    $db->exec("DELETE FROM users WHERE id = $gone");
    $ok('deleted: the same', $flow->mayDecide($gone, $boss) && !$flow->mayDecide($gone, $gone + 1));
    $db->exec("INSERT INTO students (student_id_display, full_name, password_hash, status, created_at, updated_at) VALUES ('ZZTSET3', 'ZZ Mail', '-', 'active', NOW(), NOW())");
    $kid = (int) $db->lastInsertId();
    $db->exec("INSERT INTO parents (student_id, parent_name, phone1, email, password_hash, status) VALUES ($kid, 'ZZ Mum', '0709999931', 'zz-mum@example.invalid', 'x', 'active')");
    $to = (new App\Services\AccountService($db))->recoveryTarget('0709999931');
    $ok('a parent with an email address can be sent the code there', ($to['email'] ?? null) === 'zz-mum@example.invalid');
} catch (Throwable $e) {
    $ok('approvals and codes', false, $e->getMessage());
}
$db->rollBack();

// ---- a job is run by one visitor, once --------------------------------
$db->beginTransaction();
try {
    $jobs = new App\Services\TimedJobs($db);
    $set = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES ('jobs_last_run', :v, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $set->execute([':v' => date('Y-m-d H:i:s', time() - 60)]);
    $ok('a minute after the last run nothing runs', $jobs->runIfDue() === false);
    $ok('the site runs them when the server does not', str_contains($read('public/index.php'), 'TimedJobs())->runIfDue()'));
    $ok('System check says when they last ran', str_contains($read('app/Views/settings/system.php'), 'jobRuns'));
} catch (Throwable $e) {
    $ok('timed jobs', false, $e->getMessage());
}
$db->rollBack();

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
