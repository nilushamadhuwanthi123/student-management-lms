<?php

declare(strict_types=1);

/**
 * The cards the office prints, and the scan at the door.
 *
 * These two only mean anything together: a card with a code nobody
 * reads is paper, and a scanner with no cards is a box. So this walks
 * both ends -- print a class's cards, then take the number out of one
 * of those codes and scan it the way the terminal does.
 *
 * It also holds the two scan rules that were wrong until now: a child
 * who sits two classes in a day is marked for both, and attendance is
 * never filed against a class the child has left.
 *
 * Development databases only: attendance rows are written and then
 * removed again.
 *
 * Usage:  php tests/id_cards_and_scan.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-cards/1.0';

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
    printf("  %-58s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

[$sid, $who] = cmsSignIn($db, 'crd');

$case = $db->query(
    "SELECT c.id, c.class_name, COUNT(e.id) AS pupils
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
      WHERE c.status = 'active'
   GROUP BY c.id HAVING pupils > 1 ORDER BY c.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($case === false) {
    echo "No active class with students.\n";
    exit(2);
}

$classId = (int) $case['id'];
// A child who sits more than one class, if there is one: the rule
// worth testing here only shows itself on the second class of the day.
$student = $db->prepare(
    "SELECT s.id, s.full_name, s.student_id_display,
            (SELECT COUNT(*) FROM enrollments e2
               JOIN classes c2 ON c2.id = e2.class_id AND c2.status = 'active'
              WHERE e2.student_id = s.id AND e2.enrollment_status = 'active') AS classes
       FROM students s
       JOIN enrollments e ON e.student_id = s.id AND e.class_id = :c AND e.enrollment_status = 'active'
      WHERE s.status = 'active'
   ORDER BY classes DESC, s.id LIMIT 1"
);
$student->execute([':c' => $classId]);
$student = $student->fetch(PDO::FETCH_ASSOC);
$studentId = (int) $student['id'];

printf("Class #%d %s\n  student %s (%s)\n  office  %s\n\n", $classId, $case['class_name'], $student['full_name'], $student['student_id_display'], $who);

$written = [];

try {
    echo "The sheet the office prints\n";

    $sheet = cmsReq($base . '/classes/' . $classId . '/id-cards', $sid, $ua);
    say('the sheet opens', $sheet['status'] === 200, 'HTTP ' . $sheet['status']);
    say('it has a card for this student', str_contains($sheet['body'], (string) $student['full_name']));
    say('the number is printed under the code', str_contains($sheet['body'], (string) $student['student_id_display']));
    say('each card carries a drawn code, not a linked image',
        substr_count($sheet['body'], '<svg xmlns="http://www.w3.org/2000/svg"') >= (int) $case['pupils']);
    say('nothing on the card is fetched from the internet',
        !preg_match('#(src|href)="https?://(?!www\.w3\.org)#i', $sheet['body']));
    say('it is laid out for A4', str_contains($sheet['body'], 'size:A4'));

    // The code on the card has to be the number the scanner expects:
    // read it back out of the SVG's label.
    preg_match_all('/aria-label="([^"]+)"/', $sheet['body'], $labels);
    $codes = $labels[1] ?? [];
    say('the code encodes the student number itself',
        in_array((string) $student['student_id_display'], $codes, true),
        implode(', ', array_slice($codes, 0, 2)));

    // A class that is not a teacher's own is not theirs to print.
    $teacher = $db->query(
        "SELECT u.id, u.full_name, COALESCE(u.credential_version,1) cv FROM users u
          WHERE u.role = 'teacher' AND u.status = 'active' ORDER BY u.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    $notTheirs = false;
    if ($teacher !== false) {
        $pick = $db->prepare(
            "SELECT c.id FROM classes c
              WHERE c.status = 'active'
                AND COALESCE(c.teacher_id, 0) <> :t
                AND c.id NOT IN (SELECT uc.class_id FROM user_classes uc WHERE uc.user_id = :t2)
                AND c.institute_id NOT IN (SELECT ui.institute_id FROM user_institutes ui WHERE ui.user_id = :t3)
           ORDER BY c.id LIMIT 1"
        );
        $pick->execute([':t' => (int) $teacher['id'], ':t2' => (int) $teacher['id'], ':t3' => (int) $teacher['id']]);
        $notTheirs = $pick->fetchColumn();
    }

    if ($notTheirs !== false && $notTheirs !== null) {
        $tsid = 'crd' . bin2hex(random_bytes(9));
        $data = ['user_id' => (int) $teacher['id'], 'user_name' => $teacher['full_name'], 'user_role' => 'teacher',
                 'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
                 'user_type' => 'user', 'credential_version' => (int) $teacher['cv'],
                 'last_activity' => time(), 'lang' => 'en'];
        $encoded = '';
        foreach ($data as $k => $v) {
            $encoded .= $k . '|' . serialize($v);
        }
        $dir = session_save_path() ?: sys_get_temp_dir();
        file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $tsid, $encoded);

        $peek = cmsReq($base . '/classes/' . (int) $notTheirs . '/id-cards', $tsid, $ua);
        say('a class that is not theirs will not print', $peek['status'] !== 200, 'HTTP ' . $peek['status']);

        @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $tsid);
    } else {
        printf("  %-58s %s\n", '--. a class that is not theirs will not print', 'skipped (no class outside their reach)');
    }

    echo "\nThe scan at the door\n";

    $code = (string) $student['student_id_display'];
    $today = date('Y-m-d');

    // What was there before, so only what this test writes is removed.
    $before = $db->prepare("SELECT id FROM attendance WHERE student_id = :s AND date = :d");
    $before->execute([':s' => $studentId, ':d' => $today]);
    $existing = array_map('intval', $before->fetchAll(PDO::FETCH_COLUMN));

    $page = cmsReq($base . '/attendance/qr', $sid, $ua);
    say('the scan terminal opens', $page['status'] === 200);
    say('it offers the camera as well as a scanner', str_contains($page['body'], 'cameraToggle'));

    // The three things that make a real scanner gun work at a real
    // desk. They are browser behaviour, checked by hand in a browser;
    // what can be checked from here is that they are still on the page.
    say('a stray click cannot leave the scanner typing into nothing',
        str_contains($page['body'], "document.addEventListener('click'"));
    say('a reader that sends no Enter still registers',
        str_contains($page['body'], "input.addEventListener('input'"));
    say('a reader firing twice on one card counts once',
        str_contains($page['body'], 'now - lastAt < 3000'));
    say('the desk can see whether the scanner is listening', str_contains($page['body'], 'scannerReady'));
    say('the camera stays off until someone asks for it', str_contains($page['body'], 'id="cameraBox" style="display:none;'));

    preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $tok);
    $csrf = $tok[1] ?? '';

    $scan = static function (string $code, ?int $classId) use ($base, $sid, $ua, $csrf): array {
        $ch = curl_init($base . '/attendance/scan');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['code' => $code, 'class_id' => $classId]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
            CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
        ]);
        $body = (string) curl_exec($ch);
        curl_close($ch);

        return json_decode($body, true) ?: ['status' => 'no answer', 'raw' => substr($body, 0, 120)];
    };

    $first = $scan($code, $classId);
    say('the number from the card is accepted', ($first['status'] ?? '') === 'present'
        || ($first['status'] ?? '') === 'already_checked_in', (string) ($first['status'] ?? ''));
    say('the screen shows who it is', ($first['student']['full_name'] ?? '') === $student['full_name']);

    $rowFor = static function (int $studentId, int $classId, string $today) use ($db): ?array {
        $q = $db->prepare(
            "SELECT * FROM attendance WHERE student_id = :s AND date = :d AND class_id = :c ORDER BY id DESC LIMIT 1"
        );
        $q->execute([':s' => $studentId, ':d' => $today, ':c' => $classId]);

        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    };

    $row = $rowFor($studentId, $classId, $today);
    say('it is written against the class that was chosen', $row !== null && (int) $row['class_id'] === $classId);
    say('and marked as a scan, not as a hand entry', $row !== null && $row['scan_method'] === 'qr_scan');

    $again = $scan($code, $classId);
    say('the same card again does not double it', ($again['status'] ?? '') === 'already_checked_in',
        (string) ($again['status'] ?? ''));

    // The rule that was wrong: a second class on the same day.
    $second = $db->prepare(
        "SELECT c.id, c.class_name FROM classes c
           JOIN enrollments e ON e.class_id = c.id AND e.student_id = :s AND e.enrollment_status = 'active'
          WHERE c.status = 'active' AND c.id <> :c ORDER BY c.id LIMIT 1"
    );
    $second->execute([':s' => $studentId, ':c' => $classId]);
    $second = $second->fetch(PDO::FETCH_ASSOC);

    // In a database where every child sits one class, the rule cannot
    // show itself. So give this one a second class for the length of
    // the test, and take it away again in the cleanup.
    $borrowedEnrolment = 0;
    if ($second === false) {
        $spare = $db->prepare(
            "SELECT id, class_name FROM classes
              WHERE status = 'active' AND id <> :c ORDER BY id LIMIT 1"
        );
        $spare->execute([':c' => $classId]);
        $spare = $spare->fetch(PDO::FETCH_ASSOC);
        if ($spare !== false) {
            $db->prepare(
                "INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status, enrolled_at, updated_at)
                 VALUES (:s, :c, 'full_payment', 'active', NOW(), NOW())"
            )->execute([':s' => $studentId, ':c' => (int) $spare['id']]);
            $borrowedEnrolment = (int) $db->lastInsertId();
            $second = $spare;
        }
    }

    if ($second !== false) {
        $other = $scan($code, (int) $second['id']);
        $otherRow = $rowFor($studentId, (int) $second['id'], $today);
        say('a second class on the same day is marked too',
            ($other['status'] ?? '') === 'present' && $otherRow !== null,
            (string) ($other['status'] ?? '') . ' / ' . $second['class_name']);
    } else {
        printf("  %-58s %s\n", '--. a second class on the same day is marked too', 'skipped (student has one class)');
    }

    // And the rule about a class they have left.
    $left = $db->query(
        "SELECT COUNT(*) FROM attendance a
           JOIN enrollments e ON e.student_id = a.student_id AND e.class_id = a.class_id
          WHERE a.date = '" . $today . "' AND e.enrollment_status <> 'active'"
    )->fetchColumn();
    say('nothing was filed against a class anyone has left', (int) $left === 0);

    /* ---- the reader at the office counter -------------------------- */
    // The same hand-held reader is used at the counter, not only at the
    // door. There it types into the student search box and presses Enter,
    // and the person behind the counter wants that child's page, not a
    // list with one row in it.
    $redirectFor = static function (string $term) use ($base, $sid, $ua): array {
        $ch = curl_init($base . '/students?search=' . urlencode($term));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => false,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
        ]);
        $raw  = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr($raw, 0, $hlen);
        $to   = preg_match('/^location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : '';
        return ['status' => $code, 'to' => $to, 'body' => substr($raw, $hlen)];
    };

    $jump = $redirectFor($code);
    say('a card scanned at the counter opens that child\'s page',
        $jump['status'] === 302 && str_ends_with($jump['to'], '/students/' . $studentId),
        $jump['status'] . ' -> ' . ($jump['to'] !== '' ? $jump['to'] : '(no redirect)'));

    $lower = $redirectFor(strtolower($code));
    say('it does not matter that the reader typed it in lower case',
        $lower['status'] === 302 && str_ends_with($lower['to'], '/students/' . $studentId),
        $lower['status'] . ' -> ' . ($lower['to'] !== '' ? $lower['to'] : '(no redirect)'));

    // A name, or half an id, is still a search: nobody wants to be thrown
    // onto one child's page because two letters matched.
    $byName = $redirectFor(substr((string) $student['full_name'], 0, 4));
    say('typing a name still searches instead of jumping',
        $byName['status'] === 200, (string) $byName['status']);

    $nobody = $redirectFor('STU99999999');
    say('an id that belongs to nobody comes back as an empty search',
        $nobody['status'] === 200, (string) $nobody['status']);
} finally {
    echo "\nCleaning up\n";

    if (!empty($borrowedEnrolment)) {
        $db->prepare("DELETE FROM enrollments WHERE id = :i")->execute([':i' => $borrowedEnrolment]);
    }

    $after = $db->prepare("SELECT id FROM attendance WHERE student_id = :s AND date = :d");
    $after->execute([':s' => $studentId, ':d' => $today ?? date('Y-m-d')]);
    $mine = array_diff(array_map('intval', $after->fetchAll(PDO::FETCH_COLUMN)), $existing ?? []);

    foreach ($mine as $id) {
        $db->prepare("DELETE FROM attendance WHERE id = :i")->execute([':i' => $id]);
    }

    $left = $db->prepare("SELECT COUNT(*) FROM attendance WHERE student_id = :s AND date = :d");
    $left->execute([':s' => $studentId, ':d' => $today ?? date('Y-m-d')]);
    say('the register is as it was before the test', (int) $left->fetchColumn() === count($existing ?? []),
        count($mine) . ' removed');

    cmsSignOut($sid);

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
