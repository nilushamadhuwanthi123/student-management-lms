<?php

declare(strict_types=1);

/**
 * The message inbox, for each kind of account that has one.
 *
 * A student, a parent and a staff account each number from 1, so the
 * same number means three different people. Everything the inbox does
 * has to be keyed on who as well as which, or one person's messages
 * answer to another person's clicks.
 *
 * Walks: the inbox opens for staff, student and parent; a message sent
 * to a class reaches that class; the student can mark their own
 * message read; and -- the part worth having -- a student cannot mark
 * a staff message read by posting its number.
 *
 * Development databases only. Everything it sends, it removes.
 *
 * Usage:  php tests/messages_inbox.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-messages/1.0';
$tag  = 'ZZMSG' . date('His');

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
    printf("  %-56s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

function sessionFor(array $who): string
{
    $sid = 'ms' . bin2hex(random_bytes(9));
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
        return ['status' => 0, 'body' => '', 'location' => ''];
    }
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hlen), $m);

    return ['status' => $code, 'body' => substr($raw, $hlen), 'location' => trim($m[1] ?? '')];
}

function token(string $body): string
{
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $body, $m);

    return $m[1] ?? '';
}

// One class with students, and -- for the cross-account check -- a
// staff account whose id is also a student's id.
$case = $db->query(
    "SELECT c.id AS class_id, c.class_name, COUNT(e.id) AS pupils
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
      WHERE c.status = 'active'
   GROUP BY c.id HAVING pupils > 0 ORDER BY c.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($case === false) {
    echo "No active class with students.\n";
    exit(2);
}
$classId = (int) $case['class_id'];

$student = $db->prepare(
    "SELECT s.id, s.full_name, COALESCE(s.credential_version,1) cv
       FROM students s
       JOIN enrollments e ON e.student_id = s.id AND e.class_id = :c AND e.enrollment_status = 'active'
      WHERE s.status = 'active' ORDER BY s.id LIMIT 1"
);
$student->execute([':c' => $classId]);
$student = $student->fetch(PDO::FETCH_ASSOC);

$sa = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv FROM users
      WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

$parent = $db->query(
    "SELECT id, parent_name, COALESCE(credential_version,1) cv FROM parents
      WHERE status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($student === false || $sa === false) {
    echo "Need a student and a super admin.\n";
    exit(2);
}

$adminSid = sessionFor(['id' => (int) $sa['id'], 'name' => $sa['full_name'],
                        'role' => 'super_admin', 'type' => 'user', 'cv' => (int) $sa['cv']]);
$studentSid = sessionFor(['id' => (int) $student['id'], 'name' => $student['full_name'],
                          'role' => 'student', 'type' => 'student', 'cv' => (int) $student['cv']]);
$parentSid = $parent === false ? null : sessionFor(['id' => (int) $parent['id'], 'name' => $parent['parent_name'],
                                                    'role' => 'parent', 'type' => 'parent', 'cv' => (int) $parent['cv']]);

printf("Class #%d %s\n  student %s (#%d)\n  office  %s (#%d)\n\n",
    $classId, $case['class_name'], $student['full_name'], (int) $student['id'], $sa['full_name'], (int) $sa['id']);

$sentIds = [];

try {
    echo "The inbox opens\n";

    $office = req($base . '/messages', $adminSid, $ua);
    say('for the office', $office['status'] === 200);
    say('for the student', req($base . '/messages', $studentSid, $ua)['status'] === 200);
    if ($parentSid !== null) {
        say('for a parent', req($base . '/messages', $parentSid, $ua)['status'] === 200);
    } else {
        printf("  %-56s %s\n", '--. for a parent', 'skipped (no parent account)');
    }

    echo "\nA message to one class\n";

    $title = 'ZZ Message ' . $tag;
    req($base . '/messages/send', $adminSid, $ua, [
        '_csrf_token'  => token($office['body']),
        'title'        => $title,
        'body'         => 'Class is at 8am on Saturday. ' . $tag,
        'type'         => 'info',
        'target_type'  => 'class',
        'class_id'     => (string) $classId,
        'also_parents' => '1',
    ]);

    $rows = $db->prepare(
        "SELECT id, recipient_id, recipient_type, is_read FROM notifications WHERE title = :t"
    );
    $rows->execute([':t' => $title]);
    $sent = $rows->fetchAll(PDO::FETCH_ASSOC);
    $sentIds = array_map(static fn (array $r): int => (int) $r['id'], $sent);

    say('it reached the class', $sent !== [], count($sent) . ' recipients');

    $toStudents = array_filter($sent, static fn (array $r): bool => $r['recipient_type'] === 'student');
    $toParents = array_filter($sent, static fn (array $r): bool => $r['recipient_type'] === 'parent');
    say('the students got it', $toStudents !== [], count($toStudents) . ' students');
    say('their parents got it too', $toParents !== [], count($toParents) . ' parents');

    $mine = array_values(array_filter(
        $sent,
        static fn (array $r): bool => $r['recipient_type'] === 'student' && (int) $r['recipient_id'] === (int) $student['id']
    ));
    say('this student can see it in their own inbox',
        $mine !== [] && str_contains(req($base . '/messages', $studentSid, $ua)['body'], $title));

    echo "\nReading it, and only one's own\n";

    if ($mine !== []) {
        $own = (int) $mine[0]['id'];
        $page = req($base . '/messages', $studentSid, $ua);
        req($base . '/messages/' . $own . '/read', $studentSid, $ua, ['_csrf_token' => token($page['body'])]);
        $state = $db->query("SELECT is_read FROM notifications WHERE id = {$own}")->fetchColumn();
        say('the student can mark their own message read', (int) $state === 1);
    }

    // The part that was wrong: a message addressed to a STAFF account
    // whose id happens to equal this student's id. The student posts
    // that number at the read route. It must not move.
    $staffCopy = $db->prepare(
        "INSERT INTO notifications (recipient_id, recipient_type, title, body, notification_type, is_read, created_at)
         VALUES (:r, 'user', :t, 'Staff eyes only.', 'info', 0, NOW())"
    );
    $staffCopy->execute([':r' => (int) $student['id'], ':t' => 'ZZ Staff message ' . $tag]);
    $staffId = (int) $db->lastInsertId();
    $sentIds[] = $staffId;

    $page = req($base . '/messages', $studentSid, $ua);
    say('the staff message is not in the student\'s inbox',
        !str_contains($page['body'], 'ZZ Staff message ' . $tag));

    req($base . '/messages/' . $staffId . '/read', $studentSid, $ua, ['_csrf_token' => token($page['body'])]);
    $state = (int) $db->query("SELECT is_read FROM notifications WHERE id = {$staffId}")->fetchColumn();
    say('a student cannot mark a staff message read', $state === 0, 'is_read=' . $state);

    // Mark all read is the same question asked of every row at once.
    $before = (int) $db->query(
        "SELECT COUNT(*) FROM notifications WHERE id = {$staffId} AND is_read = 0"
    )->fetchColumn();
    $page = req($base . '/messages', $studentSid, $ua);
    req($base . '/messages/mark-all-read', $studentSid, $ua, ['_csrf_token' => token($page['body'])]);
    $after = (int) $db->query("SELECT is_read FROM notifications WHERE id = {$staffId}")->fetchColumn();
    say('marking all read leaves other people\'s messages alone', $before === 1 && $after === 0);
} finally {
    echo "\nCleaning up\n";

    foreach ($sentIds as $id) {
        $db->prepare("DELETE FROM notifications WHERE id = :i")->execute([':i' => $id]);
    }
    $left = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE title LIKE 'ZZ %'")->fetchColumn();
    say('the test removed its own messages', $left === 0, $left === 0 ? '' : $left . ' left');

    $dir = session_save_path() ?: sys_get_temp_dir();
    foreach ([$adminSid, $studentSid, $parentSid] as $sid) {
        if ($sid !== null) {
            @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
        }
    }

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
