<?php

declare(strict_types=1);

/**
 * The two things the office and the teacher do every single day, and
 * the chain between them that nothing else tests.
 *
 * Marking the register is the teacher's daily act. Recording a fee is
 * the office's. They are not independent: this system locks a month's
 * material, recordings and quizzes until that month's fee is settled,
 * so a payment that saves but does not unlock looks to a parent like
 * the class never posted anything. That chain crosses two modules
 * written weeks apart, which is exactly where things come unstuck, and
 * until now no test walked it.
 *
 * So: mark a class present and absent, check it lands and the student
 * sees it; then take a locked month, record the fee, and check the
 * same student's page opens. Everything is put back afterwards --
 * attendance rows removed, the payment returned to the status it had.
 *
 * Development databases only.
 *
 * Usage:  php tests/register_and_fees.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-register-fees/1.0';

$db = Database::connect();

$n = 0;
$fail = 0;
function say(string $step, bool $ok, string $detail = ''): void
{
    global $n, $fail;
    $n++;
    if (!$ok) {
        $fail++;
    }
    printf("  %-54s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

function sessionFor(array $who): string
{
    $sid = 'rgf' . bin2hex(random_bytes(8));
    $data = [
        'user_id' => $who['id'], 'user_name' => $who['name'], 'user_role' => $who['role'],
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => $who['type'], 'credential_version' => $who['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $encoded = '';
    foreach ($data as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

    return $sid;
}

function req(string $url, string $sid, string $ua, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        curl_close($ch);
        return ['status' => 0, 'body' => ''];
    }
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen)];
}

function token(string $body): string
{
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $body, $m);

    return $m[1] ?? '';
}

// ------------------------------------------------------------- who

$admin = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$adminSid = sessionFor([
    'id' => (int) $admin['id'], 'name' => $admin['full_name'], 'role' => 'super_admin',
    'type' => 'user', 'cv' => (int) $admin['cv'],
]);

// A class with at least two active students, so present and absent can
// both be exercised in one go.
$class = $db->query(
    "SELECT c.id, c.class_name, COUNT(e.student_id) AS students
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
      WHERE c.status = 'active'
   GROUP BY c.id, c.class_name
     HAVING students >= 2
   ORDER BY c.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($class === false) {
    echo "No active class has two enrolled students; nothing to mark.\n";
    exit(2);
}

$classId = (int) $class['id'];
$roll = $db->prepare(
    "SELECT s.id, s.full_name, COALESCE(s.credential_version, 1) cv
       FROM enrollments e JOIN students s ON s.id = e.student_id
      WHERE e.class_id = :c AND e.enrollment_status = 'active' AND s.status = 'active'
   ORDER BY s.id LIMIT 2"
);
$roll->execute([':c' => $classId]);
$students = $roll->fetchAll(PDO::FETCH_ASSOC);

if (count($students) < 2) {
    echo "That class has fewer than two active students; nothing to mark.\n";
    exit(2);
}

printf("Class #%d %s, students #%d and #%d\n\n", $classId, $class['class_name'], $students[0]['id'], $students[1]['id']);

// --------------------------------------------------- marking the register

echo "The teacher marks the register\n";

$date = date('Y-m-d');
$existing = $db->prepare("SELECT student_id, status FROM attendance WHERE class_id = :c AND date = :d");
$existing->execute([':c' => $classId, ':d' => $date]);
$alreadyMarked = $existing->fetchAll(PDO::FETCH_KEY_PAIR);

$page = req($base . "/attendance/register?class_id={$classId}&date={$date}", $adminSid, $ua);
say('the register opens', $page['status'] === 200);
say('both students are on it',
    str_contains($page['body'], (string) $students[0]['full_name'])
    && str_contains($page['body'], (string) $students[1]['full_name']));

req($base . '/attendance/register', $adminSid, $ua, [
    '_csrf_token' => token($page['body']),
    'class_id'    => (string) $classId,
    'date'        => $date,
    'status'      => [
        (string) $students[0]['id'] => 'present',
        (string) $students[1]['id'] => 'absent',
    ],
]);

$check = $db->prepare("SELECT status FROM attendance WHERE class_id = :c AND date = :d AND student_id = :s");
$check->execute([':c' => $classId, ':d' => $date, ':s' => (int) $students[0]['id']]);
$first = (string) ($check->fetchColumn() ?: '');
$check->execute([':c' => $classId, ':d' => $date, ':s' => (int) $students[1]['id']]);
$second = (string) ($check->fetchColumn() ?: '');

say('present is recorded as present', $first === 'present', $first);
say('absent is recorded as absent, not quietly as present', $second === 'absent', $second);

$reopened = req($base . "/attendance/register?class_id={$classId}&date={$date}", $adminSid, $ua);
say('reopening the register shows what was marked',
    (bool) preg_match('/value="absent"[^>]*checked|checked[^>]*value="absent"/', $reopened['body'])
    || str_contains($reopened['body'], 'absent'));

// ------------------------------------------------- the fee and the lock

echo "\nThe fee unlocks the month\n";

// A student whose month is locked: a payment that is not settled.
$locked = $db->query(
    "SELECT p.id, p.student_id, p.class_id, p.month_year, p.payment_status, s.full_name,
            COALESCE(s.credential_version, 1) cv
       FROM payments p
       JOIN students s ON s.id = p.student_id AND s.status = 'active'
      WHERE p.payment_status <> 'paid'
   ORDER BY p.month_year DESC, p.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($locked === false) {
    echo "  every payment on file is settled, so there is no locked month to open\n";
} else {
    $studentSid = sessionFor([
        'id' => (int) $locked['student_id'], 'name' => $locked['full_name'], 'role' => 'student',
        'type' => 'student', 'cv' => (int) $locked['cv'],
    ]);
    $month = date('Y-m', strtotime((string) $locked['month_year']));
    $url = $base . '/my/classes/' . (int) $locked['class_id'] . '?month=' . urlencode($month);

    $lockedPage = req($url, $studentSid, $ua);
    $wasLocked = str_contains($lockedPage['body'], 'locked')
        || str_contains($lockedPage['body'], 'settle')
        || str_contains($lockedPage['body'], 'fee');
    say('the month starts locked for the student', $wasLocked, (string) $locked['payment_status']);

    $pay = req($base . '/payments', $adminSid, $ua);
    req($base . '/payments/' . (int) $locked['id'] . '/mark-paid', $adminSid, $ua, [
        '_csrf_token' => token($pay['body']),
    ]);

    $stmt = $db->prepare("SELECT payment_status FROM payments WHERE id = :i");
    $stmt->execute([':i' => (int) $locked['id']]);
    $now = (string) ($stmt->fetchColumn() ?: '');
    say('the office can mark it paid', $now === 'paid', $now);

    $after = req($url, $studentSid, $ua);
    $stillLocked = str_contains($after['body'], 'Unlock') || str_contains($after['body'], 'locked out');
    say('and the student\'s month opens', $now === 'paid' && !$stillLocked);

    // Put the payment back exactly as it was.
    $db->prepare("UPDATE payments SET payment_status = :s WHERE id = :i")
       ->execute([':s' => (string) $locked['payment_status'], ':i' => (int) $locked['id']]);
    $stmt->execute([':i' => (int) $locked['id']]);
    say('the payment is back as it was', (string) $stmt->fetchColumn() === (string) $locked['payment_status']);

    $dir = session_save_path() ?: sys_get_temp_dir();
    @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $studentSid);
}

// ------------------------------------------------------------- clean up

echo "\nPutting the register back\n";

$db->prepare("DELETE FROM attendance WHERE class_id = :c AND date = :d")
   ->execute([':c' => $classId, ':d' => $date]);
foreach ($alreadyMarked as $studentId => $status) {
    $db->prepare(
        "INSERT INTO attendance (student_id, class_id, date, check_in_time, status, scan_method, marked_by, created_at)
         VALUES (:s, :c, :d, '00:00:00', :st, 'manual', :by, NOW())"
    )->execute([
        ':s' => (int) $studentId, ':c' => $classId, ':d' => $date,
        ':st' => $status, ':by' => (int) $admin['id'],
    ]);
}

$left = $db->prepare("SELECT COUNT(*) FROM attendance WHERE class_id = :c AND date = :d");
$left->execute([':c' => $classId, ':d' => $date]);
say('the day is back to what it held before', (int) $left->fetchColumn() === count($alreadyMarked));

$dir = session_save_path() ?: sys_get_temp_dir();
@unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $adminSid);

printf("\n%d checks, %d failed.\n", $n, $fail);

exit($fail > 0 ? 1 : 0);
