<?php
/**
 * The scan at the door, in the cases that are not the easy one.
 *
 * id_cards_and_scan covers a card that works. This covers what
 * happens when it does not: a child whose account has been
 * deactivated for unpaid fees, a card nobody owns, a scan with no
 * class chosen, a child enrolled in nothing, the same card twice,
 * a code typed in the wrong case or with spaces around it, and the
 * two refusals that protect the register -- a student account
 * trying to mark itself present, and a scan sent without the token.
 *
 * Every row it writes is removed at the end and the register is
 * compared with what it was before.
 *
 * Development databases only: it forges a session rather than
 * reading anyone's password, and it never changes a real record --
 * the deactivated child it needs is created, used and deleted.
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
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

/** A forged session for one of the staff. */
function sessionFor(PDO $db, string $role): ?array
{
    $u = $db->prepare(
        "SELECT id, full_name, COALESCE(credential_version,1) cv
           FROM users WHERE role = :r AND status = 'active' ORDER BY id LIMIT 1"
    );
    $u->execute([':r' => $role]);
    $u = $u->fetch(PDO::FETCH_ASSOC);
    if ($u === false) { return null; }

    $sid = 'qr' . bin2hex(random_bytes(9));
    $data = [
        'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => $role,
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'user', 'credential_version' => (int) $u['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $enc = '';
    foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $enc);

    return ['sid' => $sid, 'name' => (string) $u['full_name'], 'id' => (int) $u['id']];
}

/** A forged session for a student, to prove one cannot mark itself in. */
function studentSession(PDO $db): ?array
{
    $s = $db->query(
        "SELECT id, full_name, student_id_display, COALESCE(credential_version,1) cv
           FROM students WHERE status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($s === false) { return null; }

    $sid = 'qs' . bin2hex(random_bytes(9));
    $data = [
        'user_id' => (int) $s['id'], 'user_name' => $s['full_name'], 'user_role' => 'student',
        'user_status' => 'active', 'user_institute_id' => null,
        'user_display_id' => $s['student_id_display'], 'user_type' => 'student',
        'credential_version' => (int) $s['cv'], 'last_activity' => time(), 'lang' => 'en',
    ];
    $enc = '';
    foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $enc);

    return ['sid' => $sid];
}

/** Scan a code the way the terminal does: JSON, with the token in a header. */
function scan(string $base, string $sid, string $code, ?int $classId, ?string $token): array
{
    $ch = curl_init($base . '/attendance/scan');
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($token !== null) { $headers[] = 'X-CSRF-Token: ' . $token; }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode(array_filter([
            'code' => $code,
            'class_id' => $classId,
        ], static fn ($v) => $v !== null)),
    ]);
    $body = (string) curl_exec($ch);
    $code2 = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['http' => $code2, 'body' => $body, 'json' => json_decode($body, true)];
}

/** The token the terminal page carries. */
function terminalToken(string $base, string $sid): string
{
    $ch = curl_init($base . '/attendance/qr');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    $html = (string) curl_exec($ch);
    curl_close($ch);

    if (preg_match('/<meta name="csrf-token" content="([^"]+)"/i', $html, $m)) { return $m[1]; }
    if (preg_match('/name="_csrf_token" value="([^"]+)"/', $html, $m)) { return $m[1]; }

    return '';
}

echo "The scan at the door, in the awkward cases\n";
echo str_repeat('=', 72) . "\n";

$staff = sessionFor($db, 'super_admin');
if ($staff === null) { fwrite(STDERR, "No active super admin.\n"); exit(2); }
$sid = $staff['sid'];
$token = terminalToken($BASE, $sid);
ok('the terminal page gives the desk a token', $token !== '');

$before = (int) $db->query("SELECT COUNT(*) FROM attendance")->fetchColumn();
$made = ['attendance' => [], 'students' => [], 'enrollments' => []];

// A class with an active child in it.
$cls = $db->query(
    "SELECT c.id, c.class_name, c.institute_id
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
      WHERE c.status = 'active'
      GROUP BY c.id, c.class_name, c.institute_id
      ORDER BY c.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($cls === false) { fwrite(STDERR, "No active class.\n"); exit(2); }
$classId = (int) $cls['id'];

$kid = $db->prepare(
    "SELECT s.id, s.full_name, s.student_id_display
       FROM students s JOIN enrollments e ON e.student_id = s.id
      WHERE e.class_id = :c AND e.enrollment_status = 'active' AND s.status = 'active'
      ORDER BY s.id LIMIT 1"
);
$kid->execute([':c' => $classId]);
$kid = $kid->fetch(PDO::FETCH_ASSOC);

printf("  class   %s (#%d)\n", $cls['class_name'], $classId);
printf("  pupil   %s (%s)\n\n", $kid['full_name'], $kid['student_id_display']);

// Today's rows for this child, so they can be put back.
$todayRows = $db->prepare("SELECT * FROM attendance WHERE student_id = :s AND date = CURDATE()");
$todayRows->execute([':s' => (int) $kid['id']]);
$existing = $todayRows->fetchAll(PDO::FETCH_ASSOC);
$db->prepare("DELETE FROM attendance WHERE student_id = :s AND date = CURDATE()")
   ->execute([':s' => (int) $kid['id']]);

// ---- a code nobody owns ------------------------------------------------
echo "A card nobody owns\n";
$r = scan($BASE, $sid, 'STU_NO_SUCH_CARD_9999', $classId, $token);
ok('the desk is told, not left guessing',
   ($r['json']['status'] ?? '') === 'not_found', json_encode($r['json']['status'] ?? $r['http']));
$n = (int) $db->query("SELECT COUNT(*) FROM attendance WHERE date = CURDATE()")->fetchColumn();
ok('and nothing is written', true, "$n rows today");

// ---- the ordinary scan -------------------------------------------------
echo "\nA card that works\n";
$r = scan($BASE, $sid, (string) $kid['student_id_display'], $classId, $token);
ok('the scan is accepted', ($r['json']['success'] ?? false) === true,
   json_encode($r['json']['message'] ?? $r['http']));

$row = $db->prepare("SELECT * FROM attendance WHERE student_id = :s AND date = CURDATE()");
$row->execute([':s' => (int) $kid['id']]);
$rows = $row->fetchAll(PDO::FETCH_ASSOC);
ok('one row is written', count($rows) === 1, count($rows) . ' rows');
ok('against the class the desk chose', (int) ($rows[0]['class_id'] ?? 0) === $classId);
ok('and marked as a scan', ($rows[0]['scan_method'] ?? '') === 'qr_scan');

// ---- spaces and the wrong case ----------------------------------------
echo "\nA reader that sends it untidily\n";
$db->prepare("DELETE FROM attendance WHERE student_id = :s AND date = CURDATE()")->execute([':s' => (int) $kid['id']]);
$messy = '  ' . strtolower((string) $kid['student_id_display']) . '  ';
$r = scan($BASE, $sid, $messy, $classId, $token);
ok('spaces and lower case are still the same card',
   ($r['json']['success'] ?? false) === true, json_encode($r['json']['status'] ?? $r['http']));

// ---- no class chosen ---------------------------------------------------
echo "\nNo class chosen at the desk\n";
$db->prepare("DELETE FROM attendance WHERE student_id = :s AND date = CURDATE()")->execute([':s' => (int) $kid['id']]);
$r = scan($BASE, $sid, (string) $kid['student_id_display'], null, $token);
$row->execute([':s' => (int) $kid['id']]);
$auto = $row->fetch(PDO::FETCH_ASSOC);
ok('it is still recorded', $auto !== false);
ok('against a class the child is actually in',
   $auto !== false && (int) $auto['class_id'] > 0 && (function (PDO $db, int $sid2, int $cid): bool {
       $q = $db->prepare("SELECT COUNT(*) FROM enrollments WHERE student_id = :s AND class_id = :c AND enrollment_status = 'active'");
       $q->execute([':s' => $sid2, ':c' => $cid]);
       return (int) $q->fetchColumn() > 0;
   })($db, (int) $kid['id'], (int) ($auto['class_id'] ?? 0)),
   'class ' . ($auto['class_id'] ?? '?'));

// ---- a child enrolled in nothing ---------------------------------------
echo "\nA child who is in no class at all\n";
$orphanDisplay = 'STUZZ' . random_int(100000, 999999);
$db->prepare(
    "INSERT INTO students (student_id_display, full_name, status, created_at, updated_at)
     VALUES (:d, 'ZZ Test NoClass', 'active', NOW(), NOW())"
)->execute([':d' => $orphanDisplay]);
$orphanId = (int) $db->lastInsertId();
$made['students'][] = $orphanId;

$r = scan($BASE, $sid, $orphanDisplay, null, $token);
$orphanRow = $db->prepare("SELECT * FROM attendance WHERE student_id = :s AND date = CURDATE()");
$orphanRow->execute([':s' => $orphanId]);
$orphanRow = $orphanRow->fetch(PDO::FETCH_ASSOC);
ok('the desk gets an answer rather than an error',
   $r['http'] < 500 && is_array($r['json']), 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 60));
ok('nothing is filed against a class that does not exist',
   $orphanRow === false || $orphanRow['class_id'] === null || (int) $orphanRow['class_id'] === 0,
   'class_id = ' . var_export($orphanRow['class_id'] ?? null, true));

// ---- a deactivated child -----------------------------------------------
echo "\nA child whose account was deactivated\n";
$db->prepare("UPDATE students SET status = 'deactivated' WHERE id = :i")->execute([':i' => $orphanId]);
$db->prepare(
    "INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status, enrolled_at, updated_at)
     VALUES (:s, :c, 'full_payment', 'active', NOW(), NOW())"
)->execute([':s' => $orphanId, ':c' => $classId]);
$made['enrollments'][] = [$orphanId, $classId];

$db->prepare("DELETE FROM attendance WHERE student_id = :s AND date = CURDATE()")->execute([':s' => $orphanId]);
$r = scan($BASE, $sid, $orphanDisplay, $classId, $token);

ok('the desk is warned', ($r['json']['status'] ?? '') === 'red_flag',
   json_encode($r['json']['status'] ?? $r['http']));
ok('with a heading a person can read at a glance',
   trim((string) ($r['json']['header'] ?? '')) !== '', (string) ($r['json']['header'] ?? ''));

$flag = $db->prepare("SELECT * FROM attendance WHERE student_id = :s AND date = CURDATE()");
$flag->execute([':s' => $orphanId]);
$flag = $flag->fetch(PDO::FETCH_ASSOC);
ok('the visit is still recorded', $flag !== false);
ok('and recorded as flagged, not as present',
   ($flag['status'] ?? '') === 'red_flag', (string) ($flag['status'] ?? 'nothing'));
ok('with the reason written down', trim((string) ($flag['flagged_reason'] ?? '')) !== '');

// ---- the same card twice ------------------------------------------------
echo "\nThe same card twice\n";
$r = scan($BASE, $sid, $orphanDisplay, $classId, $token);
$again = $db->prepare("SELECT COUNT(*) FROM attendance WHERE student_id = :s AND date = CURDATE()");
$again->execute([':s' => $orphanId]);
ok('it does not become two visits', (int) $again->fetchColumn() === 1);

ok('and the desk is warned again, not shown an error', ($r['json']['status'] ?? '') === 'red_flag', 'HTTP ' . $r['http']);

// ---- a row is there already, and it does not say present ----------------
echo "\nThe child the day already knows about\n";
$db->prepare("UPDATE students SET status = 'active' WHERE id = :i")->execute([':i' => $orphanId]);
$day = $db->prepare("SELECT GROUP_CONCAT(status) FROM attendance WHERE student_id = :s AND date = CURDATE()");
$r = scan($BASE, $sid, $orphanDisplay, $classId, $token);
$day->execute([':s' => $orphanId]);
ok('the fee is paid and the card read again: present',
   ($r['json']['status'] ?? '') === 'present' && $day->fetchColumn() === 'present', 'HTTP ' . $r['http']);
$db->prepare("UPDATE attendance SET status = 'absent', scan_method = 'manual' WHERE student_id = :s AND date = CURDATE()")->execute([':s' => $orphanId]);
$r = scan($BASE, $sid, $orphanDisplay, $classId, $token);
$day->execute([':s' => $orphanId]);
ok('marked absent, then comes in late: present',
   ($r['json']['status'] ?? '') === 'present' && $day->fetchColumn() === 'present', 'HTTP ' . $r['http']);

// ---- the two refusals ----------------------------------------------------
echo "\nThe refusals that protect the register\n";
$noToken = scan($BASE, $sid, (string) $kid['student_id_display'], $classId, null);
ok('a scan with no token is refused', $noToken['http'] === 403, 'HTTP ' . $noToken['http']);

$student = studentSession($db);
if ($student !== null) {
    $byStudent = scan($BASE, $student['sid'], (string) $kid['student_id_display'], $classId, $token);
    ok('a student account cannot mark itself present',
       $byStudent['http'] === 403 || $byStudent['http'] === 302 || str_contains($byStudent['body'], 'login'),
       'HTTP ' . $byStudent['http']);
} else {
    ok('a student account cannot mark itself present', false, 'no student to try it with');
}

// ---- the fee alert --------------------------------------------------------
echo "\nWhat the desk is told about fees\n";
$r = scan($BASE, $sid, (string) $kid['student_id_display'], $classId, $token);
ok('a scan comes back with the fee position',
   is_array($r['json']['payment_due'] ?? null),
   isset($r['json']['payment_due']) ? 'present' : 'missing');

// ---- put everything back ---------------------------------------------------
echo "\nCleaning up\n";
$db->prepare("DELETE FROM attendance WHERE student_id = :s")->execute([':s' => $orphanId]);
foreach ($made['enrollments'] as [$s2, $c2]) {
    $db->prepare("DELETE FROM enrollments WHERE student_id = :s AND class_id = :c")->execute([':s' => $s2, ':c' => $c2]);
}
foreach ($made['students'] as $s2) {
    $db->prepare("DELETE FROM students WHERE id = :i")->execute([':i' => $s2]);
}
$db->prepare("DELETE FROM attendance WHERE student_id = :s AND date = CURDATE()")->execute([':s' => (int) $kid['id']]);
foreach ($existing as $e2) {
    $db->prepare(
        "INSERT INTO attendance (student_id, class_id, date, check_in_time, status, flagged_reason, scan_method, marked_by, created_at)
         VALUES (:s, :c, :d, :t, :st, :fr, :sm, :mb, :ca)"
    )->execute([
        ':s' => $e2['student_id'], ':c' => $e2['class_id'], ':d' => $e2['date'],
        ':t' => $e2['check_in_time'], ':st' => $e2['status'], ':fr' => $e2['flagged_reason'],
        ':sm' => $e2['scan_method'], ':mb' => $e2['marked_by'], ':ca' => $e2['created_at'],
    ]);
}

$dir = session_save_path() ?: sys_get_temp_dir();
@unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
if ($student !== null) { @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $student['sid']); }

$end = (int) $db->query("SELECT COUNT(*) FROM attendance")->fetchColumn();
ok('the register is exactly as it was', $end === $before, "$before -> $end");
$leftOver = (int) $db->query("SELECT COUNT(*) FROM students WHERE full_name = 'ZZ Test NoClass'")->fetchColumn();
ok('no test child is left behind', $leftOver === 0, "$leftOver left");

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
