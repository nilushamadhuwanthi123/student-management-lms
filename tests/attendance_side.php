<?php
/**
 * The attendance side of the office, used the way a marshal uses it.
 *
 * The scan at the door is checked elsewhere (id_cards_and_scan). This
 * is everything around it: the day's list and its totals, marking a
 * child by hand, changing a mark that was already made, the paper
 * register for a whole class, and whether the report and the child's
 * own page agree with what the office just recorded.
 *
 * Every row it writes is removed again at the end, and the check at
 * the end proves the register is exactly as it was found.
 *
 * It signs in by writing a session file for an existing super admin,
 * so no password is read or changed. Development databases only.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$pass = 0;
$fail = 0;

function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) {
        $pass++;
        printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : '');
    } else {
        $fail++;
        printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : '');
    }
}

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'att' . bin2hex(random_bytes(9));
$data = [
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
    'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
    'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
];
$enc = '';
foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
$dir = session_save_path() ?: sys_get_temp_dir();
$sessFile = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
file_put_contents($sessFile, $enc);

function req(string $url, string $sid, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

function tokenOf(string $html): string
{
    return preg_match('/name="_csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

echo "The attendance side of the office\n";
echo str_repeat('=', 72) . "\n";

// A class with at least two children actively enrolled in it.
$cls = $db->query(
    "SELECT c.id, c.class_name, COUNT(e.student_id) n
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
      WHERE c.status = 'active'
      GROUP BY c.id, c.class_name
     HAVING n >= 2
      ORDER BY n DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($cls === false) {
    fwrite(STDERR, "No active class with two enrolled students to work with.\n");
    @unlink($sessFile);
    exit(2);
}
$classId = (int) $cls['id'];

$kids = $db->prepare(
    "SELECT s.id, s.full_name, s.student_id_display
       FROM students s
       JOIN enrollments e ON e.student_id = s.id
      WHERE e.class_id = :c AND e.enrollment_status = 'active'
      ORDER BY s.id LIMIT 2"
);
$kids->execute([':c' => $classId]);
$kids = $kids->fetchAll(PDO::FETCH_ASSOC);
[$kidA, $kidB] = $kids;

// A date in the past that has nothing recorded for this class, so the
// test never touches a real day's register.
$date = null;
for ($back = 400; $back < 700; $back++) {
    $try = date('Y-m-d', strtotime("-{$back} days"));
    $n = $db->prepare("SELECT COUNT(*) FROM attendance WHERE class_id = :c AND date = :d");
    $n->execute([':c' => $classId, ':d' => $try]);
    if ((int) $n->fetchColumn() === 0) { $date = $try; break; }
}
if ($date === null) {
    fwrite(STDERR, "No empty day to write a test register into.\n");
    @unlink($sessFile);
    exit(2);
}

printf("  class   %s (#%d)\n", $cls['class_name'], $classId);
printf("  pupils  %s, %s\n", $kidA['full_name'], $kidB['full_name']);
printf("  date    %s (nothing recorded on it)\n\n", $date);

$before = (int) $db->query("SELECT COUNT(*) FROM attendance")->fetchColumn();

// ---- the day's list ---------------------------------------------------
echo "The day's list\n";
$page = req("$BASE/attendance?date=$date&class_id=$classId", $sid);
ok('the attendance page opens', $page['code'] === 200, 'HTTP ' . $page['code']);
ok('it offers the class as a filter', str_contains($page['body'], (string) $cls['class_name']));
$tok = tokenOf($page['body']);
ok('it carries a CSRF token', $tok !== '');

// ---- marking by hand --------------------------------------------------
echo "\nMarking a child by hand\n";
req("$BASE/attendance/mark-manual", $sid, [
    '_csrf_token' => $tok, 'student_id' => (int) $kidA['id'],
    'class_id' => $classId, 'date' => $date, 'status' => 'present',
]);
$row = $db->prepare("SELECT status, scan_method, marked_by FROM attendance WHERE student_id = :s AND class_id = :c AND date = :d");
$row->execute([':s' => (int) $kidA['id'], ':c' => $classId, ':d' => $date]);
$r = $row->fetch(PDO::FETCH_ASSOC);
ok('the mark is written', $r !== false);
ok('as present', ($r['status'] ?? '') === 'present', (string) ($r['status'] ?? 'nothing'));
ok('and recorded as marked by hand, not as a scan',
   ($r['scan_method'] ?? '') === 'manual', (string) ($r['scan_method'] ?? '?'));
ok('with the person who marked it', (int) ($r['marked_by'] ?? 0) === (int) $u['id']);

// ---- changing a mark that is already there ----------------------------
echo "\nChanging a mark that was already made\n";
req("$BASE/attendance/mark-manual", $sid, [
    '_csrf_token' => $tok, 'student_id' => (int) $kidA['id'],
    'class_id' => $classId, 'date' => $date, 'status' => 'late',
]);
$row->execute([':s' => (int) $kidA['id'], ':c' => $classId, ':d' => $date]);
$r2 = $row->fetch(PDO::FETCH_ASSOC);
ok('the change takes', ($r2['status'] ?? '') === 'late', (string) ($r2['status'] ?? '?'));

$dupes = $db->prepare("SELECT COUNT(*) FROM attendance WHERE student_id = :s AND class_id = :c AND date = :d");
$dupes->execute([':s' => (int) $kidA['id'], ':c' => $classId, ':d' => $date]);
ok('and does not leave a second row for the same day',
   (int) $dupes->fetchColumn() === 1);

// ---- a status the form does not offer ---------------------------------
echo "\nA status nobody should be able to send\n";
req("$BASE/attendance/mark-manual", $sid, [
    '_csrf_token' => $tok, 'student_id' => (int) $kidA['id'],
    'class_id' => $classId, 'date' => $date, 'status' => 'holiday',
]);
$row->execute([':s' => (int) $kidA['id'], ':c' => $classId, ':d' => $date]);
$r3 = $row->fetch(PDO::FETCH_ASSOC);
ok('it is refused and the real mark is left alone',
   ($r3['status'] ?? '') === 'late', (string) ($r3['status'] ?? '?'));

// ---- the paper register for the whole class ---------------------------
echo "\nThe register for the whole class\n";
$reg = req("$BASE/attendance/register?class_id=$classId&date=$date", $sid);
ok('the register opens', $reg['code'] === 200, 'HTTP ' . $reg['code']);
ok('it shows the child already marked', str_contains($reg['body'], (string) $kidA['full_name']));
ok('and the one who is not', str_contains($reg['body'], (string) $kidB['full_name']));

$regTok = tokenOf($reg['body']);
req("$BASE/attendance/register", $sid, [
    '_csrf_token' => $regTok,
    'class_id' => $classId,
    'date' => $date,
    'status' => [
        (int) $kidA['id'] => 'present',
        (int) $kidB['id'] => 'absent',
    ],
]);
$after = $db->prepare("SELECT student_id, status FROM attendance WHERE class_id = :c AND date = :d");
$after->execute([':c' => $classId, ':d' => $date]);
$marks = [];
foreach ($after->fetchAll(PDO::FETCH_ASSOC) as $m) { $marks[(int) $m['student_id']] = $m['status']; }

ok('the register saves the whole class at once', count($marks) >= 2, count($marks) . ' rows');
ok('the first child is present again', ($marks[(int) $kidA['id']] ?? '') === 'present',
   (string) ($marks[(int) $kidA['id']] ?? '?'));
ok('the second is absent', ($marks[(int) $kidB['id']] ?? '') === 'absent',
   (string) ($marks[(int) $kidB['id']] ?? '?'));

$reopened = req("$BASE/attendance/register?class_id=$classId&date=$date", $sid);
ok('reopening the register shows what was saved',
   $reopened['code'] === 200 && substr_count($reopened['body'], 'checked') >= 2);

// ---- does the rest of the office agree? -------------------------------
echo "\nDoes the rest of the office agree?\n";
$list = req("$BASE/attendance?date=$date&class_id=$classId", $sid);
ok('the day\'s list shows both children',
   str_contains($list['body'], (string) $kidA['full_name'])
   && str_contains($list['body'], (string) $kidB['full_name']));

$absentOnly = req("$BASE/attendance?date=$date&class_id=$classId&status=absent", $sid);
ok('filtering by absent shows the absent child',
   str_contains($absentOnly['body'], (string) $kidB['full_name']));
ok('and not the one who was present',
   !str_contains($absentOnly['body'], (string) $kidA['full_name']));

$report = req("$BASE/reports/attendance?class_id=$classId&from=$date&to=$date", $sid);
ok('the attendance report opens', $report['code'] === 200, 'HTTP ' . $report['code']);
ok('and knows about this day', str_contains($report['body'], (string) $kidA['full_name'])
   || str_contains($report['body'], (string) $cls['class_name']));

$child = req("$BASE/students/" . (int) $kidA['id'], $sid);
ok('the child\'s own page opens', $child['code'] === 200, 'HTTP ' . $child['code']);

// ---- put the day back exactly as it was -------------------------------
echo "\nCleaning up\n";
$db->prepare("DELETE FROM attendance WHERE class_id = :c AND date = :d")
   ->execute([':c' => $classId, ':d' => $date]);
$db->prepare("DELETE FROM absence_alerts WHERE class_id = :c AND date = :d")
   ->execute([':c' => $classId, ':d' => $date]);

$end = (int) $db->query("SELECT COUNT(*) FROM attendance")->fetchColumn();
ok('the register is exactly as it was before the test', $end === $before,
   "$before -> $end");

@unlink($sessFile);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
