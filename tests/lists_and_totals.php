<?php

declare(strict_types=1);

/**
 * Office lists that left people out, and totals that left money out.
 *
 *  - The student list showed the first fifteen and no way to the rest: the
 *    page waited for $totalPages and nobody gave it. Nor the branches, the
 *    classes, the search words or which card a child has.
 *  - A part payment was in no total, and a fee for December paid in January
 *    was in both months, in the teacher's share as well.
 *  - The audit log put its whole history on one page.
 *
 * Changes nothing it does not put back. Run:  php tests/lists_and_totals.php
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/app.php';
require_once $root . '/config/database.php';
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

// ---- a list that can turn its pages is told how many there are --------
$deaf = [];
$controllers = '';
foreach (glob($root . '/app/Controllers/*.php') ?: [] as $f) { $controllers .= (string) file_get_contents($f); }
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views', FilesystemIterator::SKIP_DOTS)) as $file) {
    $view = (string) file_get_contents($file->getPathname());
    if (!str_contains($view, 'components/pagination.php')) { continue; }
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/app/Views/'), -4));
    $at = strpos($controllers, "view('{$name}'");
    $given = $at === false ? '' : substr($controllers, $at, 1800);
    $given = substr($given, 0, strpos($given, ']);') ?: null);
    if (!str_contains($given, "'totalPages'") || !str_contains($given, "'currentPage'")) { $deaf[] = $name; }
}
$ok('every list that turns pages knows how many there are', $deaf === [], implode(', ', $deaf));
$students = $read('app/Controllers/StudentController.php');
foreach (['institutes', 'classes', 'totalStudents'] as $v) {
    $ok("the student list is given \${$v}", (bool) preg_match("/view\('students\/index', \[[^;]*'{$v}'/s", $students));
}
$ok('and keeps the words that were searched for', (bool) preg_match("/'filters'\s*=>\s*\[\s*'search'/", $students));
$ok('its bin does not go to an address that is not there', !str_contains($read('app/Views/students/index.php'), "/delete'; })"));

// ---- money ------------------------------------------------------------
$db = Database::connect();
$db->beginTransaction();
try {
    $class = (int) $db->query("SELECT id FROM classes WHERE status = 'active' LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO students (student_id_display, full_name, password_hash, status, created_at, updated_at) VALUES ('ZZTLIST1', 'ZZ List', '-', 'active', NOW(), NOW())");
    $student = (int) $db->lastInsertId();
    $db->exec("INSERT INTO enrollments (student_id, class_id, enrollment_status, scholarship_type) VALUES ($student, $class, 'active', 'full_payment')");
    $enrolment = (int) $db->lastInsertId();
    $payments = new Payment();
    $was = $payments->getRevenueStats('2031-03');
    $db->exec("INSERT INTO payments (student_id, class_id, enrollment_id, month_year, amount_due, amount_paid, payment_status, paid_at) VALUES ($student, $class, $enrolment, '2031-03-01', 2500, 1000, 'pending', '2031-04-02 10:00:00')");
    $now = $payments->getRevenueStats('2031-03');
    $ok('a part payment is counted as collected', $now['total_collected'] - $was['total_collected'] === 1000.0);
    $ok('and the rest as still to come', $now['total_pending'] - $was['total_pending'] === 1500.0);
    // Nobody who has left, and no class that has stopped, is billed.
    $billed = static function () use ($payments, $db, $class, $student, $enrolment): bool {
        $db->exec("DELETE FROM payments WHERE enrollment_id = $enrolment AND month_year = '2031-08-01'");
        $payments->generateMonthlyPayments('2031-08', [$class]);

        return (int) $db->query("SELECT COUNT(*) FROM payments WHERE student_id = $student AND month_year = '2031-08-01'")->fetchColumn() === 1;
    };
    $ok('an active child in an active class is billed', $billed());
    $db->exec("UPDATE students SET status = 'deactivated' WHERE id = $student");
    $ok('a deactivated child is not', !$billed());
    $db->exec("UPDATE students SET status = 'active' WHERE id = $student");
    $db->exec("UPDATE classes SET status = 'inactive' WHERE id = $class");
    $ok('nor a child in a class that is switched off', !$billed());
    $db->exec("UPDATE classes SET status = 'active' WHERE id = $class");
    $ok('and back again, billed', $billed());
    $ok('for its own month only', $payments->getRevenueStats('2031-04')['total_collected'] === 0.0);

    $found = (new Student())->search('', ['institute_id' => (int) $db->query("SELECT institute_id FROM classes WHERE id = $class")->fetchColumn()]);
    $ok('the branch filter finds a child of that branch', in_array($student, array_map('intval', array_column($found, 'id')), true));
} catch (Throwable $e) {
    $ok('money', false, $e->getMessage());
}
$db->rollBack();
$ok('the report does not count another month\'s fee', !str_contains($read('app/Controllers/ReportController.php'), "OR DATE_FORMAT(p.paid_at"));
$ok('nor does the dashboard', !str_contains($read('app/Controllers/DashboardController.php'), 'LIKE \'{$currentMonth}%\' OR'));

// ---- the audit log ----------------------------------------------------
$log = new AuditLog();
$all = $log->countFound();
$ok('the audit log comes a page at a time', count($log->search([], 5)) === min(5, $all));
$second = $log->search([], 5, 5);
$ok('and the second page is not the first', $all < 10 || $second[0]['id'] !== $log->search([], 5)[0]['id']);

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
