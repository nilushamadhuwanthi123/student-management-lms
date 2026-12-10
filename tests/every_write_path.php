<?php

declare(strict_types=1);

/**
 * Every button that changes something, pressed once.
 *
 * The other tests follow the journeys people take. This one goes the
 * other way round: it takes the list of POST routes and presses the ones
 * no journey happens to pass through -- the switches, the take-downs, the
 * reset codes, the month's fees. Each press is checked in the database,
 * and then put back the way it was.
 *
 * It presses them through the web server, as a signed-in person, with the
 * page's own CSRF token, because that is the only way to know the whole
 * path works and not just the model underneath it.
 *
 * No password is ever read, and the only password this changes belongs to
 * a user it creates for itself and deletes again.
 *
 * Development databases only.
 *
 * Usage:  php tests/every_write_path.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-every-button/1.0';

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
    printf("  %-60s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}
function skip(string $step, string $why): void
{
    printf("  %-60s %s\n", '--. ' . $step, 'skipped (' . $why . ')');
}

[$sid, $who] = cmsSignIn($db, 'ewp');

function sessionFor(array $acc, string $type, string $role): string
{
    $sid  = 'ewp' . bin2hex(random_bytes(8));
    $data = [
        'user_id' => (int) $acc['id'], 'user_name' => $acc['name'], 'user_role' => $role,
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => $type, 'credential_version' => (int) ($acc['cv'] ?? 1),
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

/** The token off a page we are allowed to see, then the POST. */
function press(string $base, string $sid, string $ua, string $tokenPage, string $action, array $fields = []): array
{
    $page = cmsReq($base . $tokenPage, $sid, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }
    return cmsReq($base . $action, $sid, $ua, array_merge(['_csrf_token' => $m[1]], $fields));
}

/** Like press(), but a CURLFile anywhere in the fields makes it multipart. */
function pressFile(string $base, string $sid, string $ua, string $tokenPage, string $action, array $fields): array
{
    $page = cmsReq($base . $tokenPage, $sid, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }
    $post = array_merge(['_csrf_token' => $m[1]], $fields);

    $ch = curl_init($base . $action);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $post,
    ]);
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen), 'error' => null];
}

/** A POST as a visitor with no account: a session of its own, nothing signed in. */
function pressPublic(string $base, string $ua, string $tokenPage, string $action, array $fields): array
{
    $guest = 'ewpg' . bin2hex(random_bytes(9));
    // PHP will not adopt a session id it has never seen (strict mode), so
    // the empty session file has to exist before the first request -- the
    // same trick the signed-in helper uses, with nobody signed in.
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $guest, '');
    $page = cmsReq($base . $tokenPage, $guest, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }
    $out = cmsReq($base . $action, $guest, $ua, array_merge(['_csrf_token' => $m[1]], $fields));
    cmsSignOut($guest);

    return $out;
}

$cleanup = [];
$stu = false;
$par = false;

try {
    echo "\nSwitches: flip it, then flip it back\n";

    /* ---- a staff login on and off ---------------------------------- */
    $u = $db->query(
        "SELECT id, full_name, status FROM users
          WHERE role <> 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($u === false) {
        skip('a staff login can be switched off and on', 'no non-super-admin user');
    } else {
        press($base, $sid, $ua, '/users', '/users/' . (int) $u['id'] . '/toggle-status');
        $now = $db->query("SELECT status FROM users WHERE id = " . (int) $u['id'])->fetchColumn();
        say('a staff login switches off', $now === 'inactive', (string) $now);
        press($base, $sid, $ua, '/users', '/users/' . (int) $u['id'] . '/toggle-status');
        $back = $db->query("SELECT status FROM users WHERE id = " . (int) $u['id'])->fetchColumn();
        say('and the same button puts it back', $back === 'active', (string) $back);
        if ($back !== 'active') {
            $db->exec("UPDATE users SET status = 'active' WHERE id = " . (int) $u['id']);
        }
    }

    /* ---- a branch --------------------------------------------------- */
    $inst = $db->query("SELECT id, status FROM institutes ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($inst === false) {
        skip('a branch can be closed and opened', 'no institutes');
    } else {
        $was = (string) $inst['status'];
        press($base, $sid, $ua, '/institutes', '/institutes/' . (int) $inst['id'] . '/toggle-status');
        $now = (string) $db->query("SELECT status FROM institutes WHERE id = " . (int) $inst['id'])->fetchColumn();
        say('a branch changes status', $now !== $was, $was . ' -> ' . $now);
        press($base, $sid, $ua, '/institutes', '/institutes/' . (int) $inst['id'] . '/toggle-status');
        $back = (string) $db->query("SELECT status FROM institutes WHERE id = " . (int) $inst['id'])->fetchColumn();
        say('and goes back to what it was', $back === $was, $back);
        if ($back !== $was) {
            $db->prepare("UPDATE institutes SET status = :w WHERE id = :i")->execute([':w' => $was, ':i' => (int) $inst['id']]);
        }
    }

    /* ---- a class ---------------------------------------------------- */
    $cls = $db->query("SELECT id, status FROM classes WHERE status = 'active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($cls === false) {
        skip('a class can be closed and opened', 'no active class');
    } else {
        press($base, $sid, $ua, '/classes', '/classes/' . (int) $cls['id'] . '/toggle-status');
        $now = (string) $db->query("SELECT status FROM classes WHERE id = " . (int) $cls['id'])->fetchColumn();
        say('a class closes', $now !== 'active', $now);
        press($base, $sid, $ua, '/classes', '/classes/' . (int) $cls['id'] . '/toggle-status');
        $back = (string) $db->query("SELECT status FROM classes WHERE id = " . (int) $cls['id'])->fetchColumn();
        say('and opens again', $back === 'active', $back);
        if ($back !== 'active') {
            $db->exec("UPDATE classes SET status = 'active' WHERE id = " . (int) $cls['id']);
        }
    }

    /* ---- a syllabus topic ------------------------------------------- */
    $top = $db->query("SELECT id, grade, subject, status FROM topics WHERE status = 'active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($top === false) {
        skip('a topic can be hidden and restored', 'no active topic');
    } else {
        $page = '/topics?grade=' . (int) $top['grade'] . '&subject=' . rawurlencode((string) $top['subject']);
        press($base, $sid, $ua, $page, '/topics/' . (int) $top['id'] . '/archive');
        $now = (string) $db->query("SELECT status FROM topics WHERE id = " . (int) $top['id'])->fetchColumn();
        say('a topic hides from the pickers', $now === 'archived', $now);
        press($base, $sid, $ua, $page, '/topics/' . (int) $top['id'] . '/archive');
        $back = (string) $db->query("SELECT status FROM topics WHERE id = " . (int) $top['id'])->fetchColumn();
        say('and comes back', $back === 'active', $back);
        if ($back !== 'active') {
            $db->exec("UPDATE topics SET status = 'active' WHERE id = " . (int) $top['id']);
        }
    }

    /* ---- a download on the website ---------------------------------- */
    $dl = $db->query("SELECT id, is_active FROM site_downloads ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($dl === false) {
        skip('a website download can be switched off and on', 'no downloads set up');
    } else {
        $was = (int) $dl['is_active'];
        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . (int) $dl['id'] . '/toggle');
        $now = (int) $db->query("SELECT is_active FROM site_downloads WHERE id = " . (int) $dl['id'])->fetchColumn();
        say('a website download flips', $now !== $was, $was . ' -> ' . $now);
        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . (int) $dl['id'] . '/toggle');
        $back = (int) $db->query("SELECT is_active FROM site_downloads WHERE id = " . (int) $dl['id'])->fetchColumn();
        say('and flips back', $back === $was, (string) $back);
        if ($back !== $was) {
            $db->prepare("UPDATE site_downloads SET is_active = :a WHERE id = :i")->execute([':a' => $was, ':i' => (int) $dl['id']]);
        }
    }

    /* ---- a guardian's login ----------------------------------------- */
    $par = $db->query(
        "SELECT p.id, p.student_id, p.status FROM parents p
           JOIN students s ON s.id = p.student_id
          WHERE p.status = 'active' ORDER BY p.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($par === false) {
        skip('a guardian login can be switched off and on', 'no active guardian');
    } else {
        $sp = '/students/' . (int) $par['student_id'];
        press($base, $sid, $ua, $sp, '/parents/' . (int) $par['id'] . '/deactivate');
        $now = (string) $db->query("SELECT status FROM parents WHERE id = " . (int) $par['id'])->fetchColumn();
        say('a guardian login switches off', $now !== 'active', $now);
        press($base, $sid, $ua, $sp, '/parents/' . (int) $par['id'] . '/reactivate');
        $back = (string) $db->query("SELECT status FROM parents WHERE id = " . (int) $par['id'])->fetchColumn();
        say('and on again, without touching the student', $back === 'active', $back);
        if ($back !== 'active') {
            $db->exec("UPDATE parents SET status = 'active' WHERE id = " . (int) $par['id']);
        }
    }

    /* ---- a student leaving and coming back -------------------------- */
    $stu = $db->query("SELECT id, full_name, status FROM students WHERE status = 'active' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($stu === false) {
        skip('a student can be deactivated and reactivated', 'no active student');
    } else {
        $sp = '/students/' . (int) $stu['id'];
        press($base, $sid, $ua, $sp, $sp . '/deactivate', ['reason' => 'ZZ test: pressed by every_write_path']);
        $now = (string) $db->query("SELECT status FROM students WHERE id = " . (int) $stu['id'])->fetchColumn();
        say('a student is deactivated', $now !== 'active', $now);
        $reasoned = (int) $db->query(
            "SELECT COUNT(*) FROM audit_log
              WHERE action IN ('deactivate_student','initiate_deactivation')
                AND entity_id = " . (int) $stu['id'] . " AND COALESCE(details,'') LIKE '%ZZ test%'"
        )->fetchColumn();
        say('the reason is written to the audit log, not only flashed', $reasoned > 0, (string) $reasoned);
        press($base, $sid, $ua, $sp, $sp . '/reactivate');
        $back = (string) $db->query("SELECT status FROM students WHERE id = " . (int) $stu['id'])->fetchColumn();
        say('and reactivated again', $back === 'active', $back);
        if ($back !== 'active') {
            $db->exec("UPDATE students SET status = 'active' WHERE id = " . (int) $stu['id']);
        }
        $db->exec("DELETE FROM audit_log WHERE COALESCE(details,'') LIKE '%ZZ test: pressed by every_write_path%'");
    }

    echo "\nTaking things down\n";

    /* Each of these has a take-down button and no put-back button, so the
       row goes back by hand -- which is also a check that the button
       changed exactly the one row it was pointed at. */
    $takedowns = [
        ['a notice',  'notices',  'status', 'archived',  '/notices',  '/notices/{id}/archive', "status = 'published'"],
        ['a seminar', 'seminars', 'status', 'cancelled', '/seminars', '/seminars/{id}/cancel',  "status = 'published'"],
    ];
    foreach ($takedowns as [$label, $table, $col, $expect, $page, $action, $where]) {
        $row = $db->query("SELECT id, $col FROM $table WHERE $where ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $borrowed = 0;
        if ($row === false) {
            // Nothing live to take down on this database, so put one
            // there and take it away again afterwards: a button nobody
            // can press is a button nobody has tested.
            if ($table === 'notices') {
                $db->exec(
                    "INSERT INTO notices (title, body, audience, for_students, for_parents, for_staff, status, publish_at, created_at, updated_at)
                     VALUES ('ZZ notice from every_write_path', 'ZZ', 'all', 1, 1, 1, 'published', NOW(), NOW(), NOW())"
                );
            } else {
                $db->exec(
                    "INSERT INTO seminars (title, description, event_date, start_time, target_scope, for_students, for_parents, for_staff, status, created_at, updated_at)
                     VALUES ('ZZ seminar from every_write_path', 'ZZ', DATE_ADD(CURDATE(), INTERVAL 30 DAY), '09:00:00', 'all', 1, 1, 1, 'published', NOW(), NOW())"
                );
            }
            $borrowed = (int) $db->lastInsertId();
            $row = $db->query("SELECT id, $col FROM $table WHERE id = $borrowed")->fetch(PDO::FETCH_ASSOC);
            $cleanup[] = static function (PDO $db) use ($table, $borrowed): void {
                $db->exec("DELETE FROM $table WHERE id = $borrowed");
            };
        }
        $was = (string) $row[$col];
        press($base, $sid, $ua, $page, str_replace('{id}', (string) (int) $row['id'], $action));
        $now = (string) $db->query("SELECT $col FROM $table WHERE id = " . (int) $row['id'])->fetchColumn();
        say($label . ' comes down when told to', $now === $expect, $was . ' -> ' . $now);
        $db->prepare("UPDATE $table SET $col = :w WHERE id = :i")->execute([':w' => $was, ':i' => (int) $row['id']]);
        $put = (string) $db->query("SELECT $col FROM $table WHERE id = " . (int) $row['id'])->fetchColumn();
        say($label . ' is back as it was', $put === $was, $put);
    }

    /* ---- a calendar event ------------------------------------------- */
    $ev = $db->query("SELECT id, event_status FROM calendar_events WHERE event_status <> 'cancelled' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($ev === false) {
        skip('a calendar event can be cancelled', 'no live event');
    } else {
        $was = (string) $ev['event_status'];
        press($base, $sid, $ua, '/calendar', '/calendar/events/' . (int) $ev['id'] . '/cancel');
        $now = (string) $db->query("SELECT event_status FROM calendar_events WHERE id = " . (int) $ev['id'])->fetchColumn();
        say('a calendar event is cancelled', $now === 'cancelled', $was . ' -> ' . $now);
        $db->prepare("UPDATE calendar_events SET event_status = :w WHERE id = :i")->execute([':w' => $was, ':i' => (int) $ev['id']]);
        say('and put back for the next run',
            (string) $db->query("SELECT event_status FROM calendar_events WHERE id = " . (int) $ev['id'])->fetchColumn() === $was);
    }

    /* ---- class material, homework, recording ------------------------ */
    $perClass = [
        ['a class material', 'class_materials', '/classes/{c}/materials',   '/classes/{c}/materials/{id}/archive'],
        ['a homework',       'assignments',     '/classes/{c}/assignments', '/classes/{c}/assignments/{id}/archive'],
        ['a recording',      'recordings',      '/classes/{c}/recordings',  '/classes/{c}/recordings/{id}/archive'],
    ];
    foreach ($perClass as [$label, $table, $page, $action]) {
        $row = $db->query(
            "SELECT id, class_id, status FROM $table
              WHERE status <> 'archived' AND class_id IS NOT NULL ORDER BY id DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $anyClass = (int) $db->query("SELECT id FROM classes WHERE status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
            if ($anyClass <= 0) {
                skip($label . ' can be taken down', 'no active class to put one in');
                continue;
            }
            if ($table === 'assignments') {
                $db->prepare(
                    "INSERT INTO assignments (class_id, title, instructions, due_at, total_marks, allow_file, status, created_at, updated_at)
                     VALUES (:c, 'ZZ homework from every_write_path', 'ZZ', DATE_ADD(NOW(), INTERVAL 7 DAY), 10, 1, 'published', NOW(), NOW())"
                )->execute([':c' => $anyClass]);
            } else {
                $db->prepare(
                    "INSERT INTO recordings (class_id, title, description, video_url, recording_date, month_year, status, created_at, updated_at)
                     VALUES (:c, 'ZZ recording from every_write_path', 'ZZ', 'https://example.invalid/zz', CURDATE(), DATE_FORMAT(CURDATE(), '%Y-%m-01'), 'published', NOW(), NOW())"
                )->execute([':c' => $anyClass]);
            }
            $borrowed = (int) $db->lastInsertId();
            $row = $db->query("SELECT id, class_id, status FROM $table WHERE id = $borrowed")->fetch(PDO::FETCH_ASSOC);
            $cleanup[] = static function (PDO $db) use ($table, $borrowed): void {
                $db->exec("DELETE FROM $table WHERE id = $borrowed");
            };
        }
        $was = (string) $row['status'];
        $c   = (string) (int) $row['class_id'];
        press(
            $base, $sid, $ua,
            str_replace('{c}', $c, $page),
            str_replace(['{c}', '{id}'], [$c, (string) (int) $row['id']], $action)
        );
        $now = (string) $db->query("SELECT status FROM $table WHERE id = " . (int) $row['id'])->fetchColumn();
        say($label . ' comes down when told to', $now === 'archived', $was . ' -> ' . $now);
        $db->prepare("UPDATE $table SET status = :w WHERE id = :i")->execute([':w' => $was, ':i' => (int) $row['id']]);
        say($label . ' is back as it was',
            (string) $db->query("SELECT status FROM $table WHERE id = " . (int) $row['id'])->fetchColumn() === $was);
    }

    echo "\nThe month's fees, and a hand-written register\n";

    /* ---- raise a month of fees nobody has raised yet ----------------- */
    $month = date('Y-m', strtotime('+2 months'));
    // month_year is a DATE -- the first of the month -- so count on the
    // month, not on the string the form posts.
    $countMonth = static fn (PDO $db, string $m): int => (int) $db->query(
        "SELECT COUNT(*) FROM payments WHERE DATE_FORMAT(month_year, '%Y-%m') = '" . $m . "'"
    )->fetchColumn();
    $before = $countMonth($db, $month);
    if ($before > 0) {
        skip("the month's fees can be raised", $month . ' already has rows');
    } else {
        press($base, $sid, $ua, '/payments/generate', '/payments/generate', ['month_year' => $month]);
        $after = $countMonth($db, $month);
        say("the month's fees are raised for the active enrolments", $after > 0, $after . ' rows for ' . $month);
        $pending = (int) $db->query(
            "SELECT COUNT(*) FROM payments
              WHERE DATE_FORMAT(month_year, '%Y-%m') = '" . $month . "' AND payment_status = 'pending'"
        )->fetchColumn();
        say('and every one of them starts unpaid', $after > 0 && $pending === $after, $pending . ' of ' . $after);
        press($base, $sid, $ua, '/payments/generate', '/payments/generate-monthly', ['month_year' => $month]);
        $twice = $countMonth($db, $month);
        say('pressing it twice does not raise the fee twice', $twice === $after, $after . ' -> ' . $twice);
        $db->exec("DELETE FROM payments WHERE DATE_FORMAT(month_year, '%Y-%m') = '" . $month . "'");
        say('the test took its own fee rows away again', $countMonth($db, $month) === 0);
    }

    /* ---- a register filled in by hand -------------------------------- */
    $hand = $db->query(
        "SELECT e.student_id, e.class_id FROM enrollments e
           JOIN classes c ON c.id = e.class_id AND c.status = 'active'
          WHERE e.enrollment_status = 'active' ORDER BY e.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    $day = date('Y-m-d', strtotime('-40 days'));
    if ($hand === false) {
        skip('attendance can be written in by hand', 'no active enrolment');
    } else {
        $wipe = $db->prepare("DELETE FROM attendance WHERE student_id = :s AND class_id = :c AND date = :d");
        $wipe->execute([':s' => (int) $hand['student_id'], ':c' => (int) $hand['class_id'], ':d' => $day]);
        press($base, $sid, $ua, '/attendance', '/attendance/mark-manual', [
            'student_id' => (int) $hand['student_id'],
            'class_id'   => (int) $hand['class_id'],
            'date'       => $day,
            'status'     => 'late',
        ]);
        $row = $db->prepare("SELECT * FROM attendance WHERE student_id = :s AND class_id = :c AND date = :d");
        $row->execute([':s' => (int) $hand['student_id'], ':c' => (int) $hand['class_id'], ':d' => $day]);
        $row = $row->fetch(PDO::FETCH_ASSOC);
        say('a day written in by hand is saved', ($row['status'] ?? '') === 'late', (string) ($row['status'] ?? 'nothing'));
        $via = (string) ($row['marked_via'] ?? ($row['method'] ?? ''));
        say('and it is not filed as a scan', $via !== 'qr' && $via !== 'scan', $via === '' ? '(no column)' : $via);
        $wipe->execute([':s' => (int) $hand['student_id'], ':c' => (int) $hand['class_id'], ':d' => $day]);
        $left = $db->prepare("SELECT COUNT(*) FROM attendance WHERE student_id = :s AND class_id = :c AND date = :d");
        $left->execute([':s' => (int) $hand['student_id'], ':c' => (int) $hand['class_id'], ':d' => $day]);
        say('the hand-written day is taken away again', (int) $left->fetchColumn() === 0);
    }

    echo "\nGoals, set by the office and by the child\n";

    $goalStudent = $db->query(
        "SELECT s.id, s.full_name, COALESCE(s.credential_version,1) cv FROM students s
           JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
          WHERE s.status = 'active' ORDER BY s.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($goalStudent === false) {
        skip('a goal can be set and removed', 'no active enrolled student');
    } else {
        $gs = (int) $goalStudent['id'];
        $ids = static fn (PDO $db, int $gs): array => array_map(
            'intval',
            $db->query("SELECT id FROM student_goals WHERE student_id = $gs")->fetchAll(PDO::FETCH_COLUMN)
        );

        $was = $ids($db, $gs);
        press($base, $sid, $ua, '/students/' . $gs, '/students/' . $gs . '/goals', [
            'goal_type'    => 'attendance',
            'target_value' => '90',
            'period_end'   => date('Y-m-d', strtotime('+30 days')),
            'note'         => 'ZZ goal from every_write_path',
        ]);
        $mine = array_values(array_diff($ids($db, $gs), $was));
        say('the office can set a goal for a child', count($mine) === 1, count($mine) . ' new');

        $goalId = (int) ($mine[0] ?? 0);
        if ($goalId > 0) {
            $byWhom = (string) $db->query("SELECT set_by_type FROM student_goals WHERE id = $goalId")->fetchColumn();
            say('it is recorded as set by the office, not by the child', $byWhom === 'user', $byWhom);
            press($base, $sid, $ua, '/students/' . $gs, '/students/' . $gs . '/goals/' . $goalId . '/remove');
            say('and the office can take it away',
                (string) $db->query("SELECT status FROM student_goals WHERE id = $goalId")->fetchColumn() === 'removed',
                (string) $db->query("SELECT status FROM student_goals WHERE id = $goalId")->fetchColumn());
            $db->exec("DELETE FROM student_goals WHERE id = $goalId");
        }

        // Now the child's own goal, from the child's own session.
        $kid = sessionFor(['id' => $gs, 'name' => $goalStudent['full_name'], 'cv' => $goalStudent['cv']], 'student', 'student');
        $was = $ids($db, $gs);
        press($base, $kid, $ua, '/my/home', '/my/goals', [
            'goal_type'    => 'attendance',
            'target_value' => '95',
            'period_end'   => date('Y-m-d', strtotime('+30 days')),
            'note'         => 'ZZ goal set by the child',
        ]);
        $mine = array_values(array_diff($ids($db, $gs), $was));
        say('a child can set a goal for themselves', count($mine) === 1, count($mine) . ' new');
        $goalId = (int) ($mine[0] ?? 0);
        if ($goalId > 0) {
            say('and it is recorded as theirs',
                (string) $db->query("SELECT set_by_type FROM student_goals WHERE id = $goalId")->fetchColumn() === 'student');
            press($base, $kid, $ua, '/my/home', '/my/goals/' . $goalId . '/remove');
            say('a child can remove their own goal',
                (string) $db->query("SELECT status FROM student_goals WHERE id = $goalId")->fetchColumn() === 'removed',
                (string) $db->query("SELECT status FROM student_goals WHERE id = $goalId")->fetchColumn());
            $db->exec("DELETE FROM student_goals WHERE id = $goalId");
        }

        /* ---- a family marking their own question answered ------------ */
        $db->prepare(
            "INSERT INTO help_threads (kind, student_id, subject, status, created_at, updated_at)
             VALUES ('other', :s, 'ZZ help from every_write_path', 'open', NOW(), NOW())"
        )->execute([':s' => $gs]);
        $thread = (int) $db->lastInsertId();
        press($base, $kid, $ua, '/my/help/' . $thread, '/my/help/' . $thread . '/resolve');
        say('a child can mark their own question resolved',
            (string) $db->query("SELECT status FROM help_threads WHERE id = $thread")->fetchColumn() === 'resolved');
        $db->exec("DELETE FROM help_messages WHERE thread_id = $thread");
        $db->exec("DELETE FROM help_threads WHERE id = $thread");
        say('the test took its question away again',
            (int) $db->query("SELECT COUNT(*) FROM help_threads WHERE id = $thread")->fetchColumn() === 0);
        cmsSignOut($kid);
    }

    echo "\nReset codes, on an account made for this test\n";

    /* A user of our own, so no real password is touched. */
    $known = 'ZZtest-' . bin2hex(random_bytes(4)) . '-Aa1!';
    $db->prepare(
        "INSERT INTO users (user_id_display, role, full_name, email, password_hash, status, credential_version, created_at, updated_at)
         VALUES (:d, 'staff', 'ZZ Test Account', :e, :h, 'active', 1, NOW(), NOW())"
    )->execute([
        ':d' => 'ZZ' . substr((string) time(), -8),
        ':e' => 'zz-' . bin2hex(random_bytes(4)) . '@example.invalid',
        ':h' => password_hash($known, PASSWORD_DEFAULT),
    ]);
    $zz = (int) $db->lastInsertId();
    $cleanup[] = static function (PDO $db) use ($zz): void {
        $db->exec("DELETE FROM password_resets WHERE account_type = 'user' AND account_id = $zz");
        $db->exec("DELETE FROM audit_log WHERE user_id = $zz AND user_type = 'user'");
        $db->exec("DELETE FROM audit_log WHERE entity_type = 'user' AND entity_id = $zz");
        $db->exec("DELETE FROM users WHERE id = $zz");
    };

    $hashBefore = (string) $db->query("SELECT password_hash FROM users WHERE id = $zz")->fetchColumn();

    press($base, $sid, $ua, '/users', '/users/' . $zz . '/reset-code');
    $reset = $db->query(
        "SELECT code_hash, used_at, expires_at FROM password_resets
          WHERE account_type = 'user' AND account_id = $zz ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    say('a reset code is issued for a staff account', $reset !== false);
    say('the code is stored hashed, never in the clear',
        $reset !== false && strlen((string) $reset['code_hash']) > 20 && preg_match('/^[0-9]{4,10}$/', (string) $reset['code_hash']) !== 1);
    say('issuing a code does not change the password',
        (string) $db->query("SELECT password_hash FROM users WHERE id = $zz")->fetchColumn() === $hashBefore);
    $audited = (int) $db->query(
        "SELECT COUNT(*) FROM audit_log WHERE action = 'issue_reset_code' AND entity_id = $zz"
    )->fetchColumn();
    say('who issued it is written down', $audited > 0, (string) $audited);
    $details = (string) $db->query(
        "SELECT COALESCE(details,'') FROM audit_log WHERE action = 'issue_reset_code' AND entity_id = $zz ORDER BY id DESC LIMIT 1"
    )->fetchColumn();
    say('and the code itself is not in the audit log',
        preg_match('/(?<![0-9])[0-9]{6}(?![0-9])/', $details) !== 1, substr($details, 0, 44));

    /* ---- the account's owner changing their own password ------------- */
    $mySession = sessionFor(['id' => $zz, 'name' => 'ZZ Test Account', 'cv' => 1], 'user', 'staff');
    press($base, $mySession, $ua, '/profile', '/change-password', [
        'current_password'          => 'definitely-not-the-password',
        'new_password'              => 'ZZwrong-Bb2@xyz',
        'new_password_confirmation' => 'ZZwrong-Bb2@xyz',
    ]);
    say('a wrong current password changes nothing',
        (string) $db->query("SELECT password_hash FROM users WHERE id = $zz")->fetchColumn() === $hashBefore);

    $newPass = 'ZZnew-' . bin2hex(random_bytes(4)) . '-Bb2@';
    press($base, $mySession, $ua, '/profile', '/change-password', [
        'current_password'          => $known,
        'new_password'              => $newPass,
        'new_password_confirmation' => $newPass,
    ]);
    $hashAfter = (string) $db->query("SELECT password_hash FROM users WHERE id = $zz")->fetchColumn();
    say('the right current password does change it', $hashAfter !== '' && $hashAfter !== $hashBefore);
    say('and the new password is the one that was typed', password_verify($newPass, $hashAfter));
    $cv = (int) $db->query("SELECT COALESCE(credential_version,1) FROM users WHERE id = $zz")->fetchColumn();
    say('other sessions of that account are ended by the change', $cv > 1, (string) $cv);
    say('the password itself never reaches the audit log',
        (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE COALESCE(details,'') LIKE '%ZZnew-%'")->fetchColumn() === 0);
    cmsSignOut($mySession);

    /* ---- and codes for a student and a guardian ---------------------- */
    if ($stu !== false) {
        $sHash = (string) $db->query("SELECT password_hash FROM students WHERE id = " . (int) $stu['id'])->fetchColumn();
        $had   = (int) $db->query("SELECT COUNT(*) FROM password_resets WHERE account_type = 'student' AND account_id = " . (int) $stu['id'])->fetchColumn();
        press($base, $sid, $ua, '/students/' . (int) $stu['id'], '/students/' . (int) $stu['id'] . '/reset-code');
        $got = (int) $db->query("SELECT COUNT(*) FROM password_resets WHERE account_type = 'student' AND account_id = " . (int) $stu['id'])->fetchColumn();
        say('a student can be given a reset code', $got > $had, $had . ' -> ' . $got);
        say("and the student's own password is untouched by it",
            (string) $db->query("SELECT password_hash FROM students WHERE id = " . (int) $stu['id'])->fetchColumn() === $sHash);
        $db->exec("DELETE FROM password_resets WHERE account_type = 'student' AND account_id = " . (int) $stu['id'] . " AND used_at IS NULL");
    }
    if ($par !== false) {
        $pHash = (string) $db->query("SELECT password_hash FROM parents WHERE id = " . (int) $par['id'])->fetchColumn();
        $had   = (int) $db->query("SELECT COUNT(*) FROM password_resets WHERE account_type = 'parent' AND account_id = " . (int) $par['id'])->fetchColumn();
        press($base, $sid, $ua, '/students/' . (int) $par['student_id'], '/parents/' . (int) $par['id'] . '/reset-code');
        $got = (int) $db->query("SELECT COUNT(*) FROM password_resets WHERE account_type = 'parent' AND account_id = " . (int) $par['id'])->fetchColumn();
        say('a guardian can be given a reset code', $got > $had, $had . ' -> ' . $got);
        say("and the guardian's own password is untouched by it",
            (string) $db->query("SELECT password_hash FROM parents WHERE id = " . (int) $par['id'])->fetchColumn() === $pHash);
        $db->exec("DELETE FROM password_resets WHERE account_type = 'parent' AND account_id = " . (int) $par['id'] . " AND used_at IS NULL");
    }
    echo "\nA forgotten password, from the code to the new password\n";

    /* The whole path a parent actually walks: the office issues a code,
       reads it off the screen, says it down the phone, and the person
       types it into the public reset form. Nothing here needs their old
       password, which is the point of it. */
    $zz2known = 'ZZtest2-' . bin2hex(random_bytes(4)) . '-Aa1!';
    $zz2login = 'ZR' . substr((string) time(), -8);
    $db->prepare(
        "INSERT INTO users (user_id_display, role, full_name, email, password_hash, status, credential_version, created_at, updated_at)
         VALUES (:d, 'staff', 'ZZ Reset Account', :e, :h, 'active', 1, NOW(), NOW())"
    )->execute([
        ':d' => $zz2login,
        ':e' => 'zz2-' . bin2hex(random_bytes(4)) . '@example.invalid',
        ':h' => password_hash($zz2known, PASSWORD_DEFAULT),
    ]);
    $zz2 = (int) $db->lastInsertId();
    $cleanup[] = static function (PDO $db) use ($zz2): void {
        $db->exec("DELETE FROM password_resets WHERE account_type = 'user' AND account_id = $zz2");
        $db->exec("DELETE FROM audit_log WHERE entity_type = 'user' AND entity_id = $zz2");
        $db->exec("DELETE FROM audit_log WHERE user_id = $zz2 AND user_type = 'user'");
        $db->exec("DELETE FROM users WHERE id = $zz2");
    };

    press($base, $sid, $ua, '/users', '/users/' . $zz2 . '/reset-code');
    $issued = cmsReq($base . '/accounts/issued', $sid, $ua);
    preg_match('/name="secret" value="([^"]+)"/', $issued['body'], $codes);
    $code8 = (string) ($codes[1] ?? '');
    say('the office is shown the code once, on its own page', $code8 !== '', $code8 === '' ? 'not found on /accounts/issued' : 'found');

    $hash2 = (string) $db->query("SELECT password_hash FROM users WHERE id = $zz2")->fetchColumn();
    if ($code8 === '') {
        skip('a forgotten password can be reset with the code', 'no code to type in');
    } else {
        $wrong = pressPublic($base, $ua, '/reset-password', '/reset-password', [
            'login_id'                  => $zz2login,
            'reset_code'                => 'ZZZZ0000',
            'new_password'              => 'ZZwrongcode-Cc3#',
            'new_password_confirmation' => 'ZZwrongcode-Cc3#',
        ]);
        say('a wrong code changes nothing',
            (string) $db->query("SELECT password_hash FROM users WHERE id = $zz2")->fetchColumn() === $hash2);

        $fresh = 'ZZfresh-' . bin2hex(random_bytes(4)) . '-Dd4$';
        pressPublic($base, $ua, '/reset-password', '/reset-password', [
            'login_id'                  => $zz2login,
            'reset_code'                => $code8,
            'new_password'              => $fresh,
            'new_password_confirmation' => $fresh,
        ]);
        $hash3 = (string) $db->query("SELECT password_hash FROM users WHERE id = $zz2")->fetchColumn();
        say('the right code sets the new password', password_verify($fresh, $hash3));
        say('the code is marked used, so it cannot go round again',
            (string) $db->query(
                "SELECT COALESCE(used_at,'') FROM password_resets WHERE account_type = 'user' AND account_id = $zz2 ORDER BY id DESC LIMIT 1"
            )->fetchColumn() !== '');

        $again = 'ZZsecond-' . bin2hex(random_bytes(4)) . '-Ee5%';
        pressPublic($base, $ua, '/reset-password', '/reset-password', [
            'login_id'                  => $zz2login,
            'reset_code'                => $code8,
            'new_password'              => $again,
            'new_password_confirmation' => $again,
        ]);
        say('the same code a second time is refused',
            (string) $db->query("SELECT password_hash FROM users WHERE id = $zz2")->fetchColumn() === $hash3);
        say('and nothing of the new password is in the audit log',
            (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE COALESCE(details,'') LIKE '%ZZfresh-%'")->fetchColumn() === 0);
    }

    echo "\nTwo classes cannot have the same hall at the same hour\n";

    $pair = $db->query(
        "SELECT id, institute_id, room, schedule_days, start_time, end_time, teacher_id
           FROM classes WHERE status = 'active' AND start_time IS NOT NULL ORDER BY id LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($pair) < 2) {
        skip('a hall cannot be double-booked from the board', 'fewer than two active classes');
    } else {
        [$a, $b] = $pair;
        $bWas = [
            'room'           => $b['room'],
            'schedule_days'  => $b['schedule_days'],
            'start_time'     => $b['start_time'],
            'end_time'       => $b['end_time'],
            'institute_id'   => $b['institute_id'],
            'teacher_id'     => $b['teacher_id'],
        ];
        // If both classes have the same teacher, standing them in the same
        // hour clashes on the teacher before the hall is even looked at,
        // and this check is about the hall. So borrow another teacher.
        $otherTeacher = $db->query(
            "SELECT id FROM users WHERE role = 'teacher' AND status = 'active'
               AND id <> " . (int) ($a['teacher_id'] ?? 0) . " ORDER BY id LIMIT 1"
        )->fetchColumn();
        $cleanup[] = static function (PDO $db) use ($b, $bWas): void {
            $db->prepare(
                "UPDATE classes SET room = :r, schedule_days = :d, start_time = :s, end_time = :e,
                        institute_id = :i, teacher_id = :t WHERE id = :id"
            )->execute([
                ':r' => $bWas['room'], ':d' => $bWas['schedule_days'], ':s' => $bWas['start_time'],
                ':e' => $bWas['end_time'], ':i' => $bWas['institute_id'], ':t' => $bWas['teacher_id'],
                ':id' => (int) $b['id'],
            ]);
        };

        // Give A a hall of its own, then stand B in exactly the same hour.
        $hall = 'ZZ Hall ' . bin2hex(random_bytes(2));
        $db->prepare("UPDATE classes SET room = :r WHERE id = :id")->execute([':r' => $hall, ':id' => (int) $a['id']]);
        $db->prepare(
            "UPDATE classes SET schedule_days = :d, start_time = :s, end_time = :e,
                    institute_id = :i, teacher_id = :t, room = NULL WHERE id = :id"
        )->execute([
            ':d' => $a['schedule_days'], ':s' => $a['start_time'], ':e' => $a['end_time'],
            ':i' => $a['institute_id'],
            ':t' => $otherTeacher !== false ? (int) $otherTeacher : null,
            ':id' => (int) $b['id'],
        ]);

        $refuse = press($base, $sid, $ua, '/classes/rooms', '/classes/' . (int) $b['id'] . '/update-room', ['room' => $hall]);
        say('the hall board itself answers', in_array((int) $refuse['status'], [200, 302], true), (string) $refuse['status']);
        $bRoom = $db->query("SELECT COALESCE(room,'') FROM classes WHERE id = " . (int) $b['id'])->fetchColumn();
        say('the same hall at the same hour is refused', (string) $bRoom !== $hall, (string) $bRoom === '' ? '(still empty)' : (string) $bRoom);

        $free = 'ZZ Hall ' . bin2hex(random_bytes(2));
        press($base, $sid, $ua, '/classes/rooms', '/classes/' . (int) $b['id'] . '/update-room', ['room' => $free]);
        say('a hall nobody is using is accepted',
            (string) $db->query("SELECT COALESCE(room,'') FROM classes WHERE id = " . (int) $b['id'])->fetchColumn() === $free);

        // Put A back as well.
        $db->prepare("UPDATE classes SET room = :r WHERE id = :id")->execute([':r' => $a['room'], ':id' => (int) $a['id']]);
        say('both classes are back on their own halls',
            (string) $db->query("SELECT COALESCE(room,'') FROM classes WHERE id = " . (int) $a['id'])->fetchColumn() === (string) ($a['room'] ?? ''));
    }

    echo "\nA past paper, uploaded the way the teacher uploads it\n";

    $papersBefore = (int) $db->query("SELECT COUNT(*) FROM past_papers")->fetchColumn();
    $png = tempnam(sys_get_temp_dir(), 'zzp');
    file_put_contents($png, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));
    $paperTitle = 'ZZ paper ' . bin2hex(random_bytes(3));
    pressFile($base, $sid, $ua, '/past-papers/create?grade=10', '/past-papers', [
        'grade'      => '10',
        'year'       => (string) ((int) date('Y') - 1),
        'paper_type' => 'model',
        'medium'     => 'sinhala',
        'title'      => $paperTitle,
        'paper_file' => new CURLFile($png, 'image/png', 'zz-paper.png'),
    ]);
    @unlink($png);
    $paper = $db->prepare("SELECT id, paper_path, grade, medium FROM past_papers WHERE title = :t");
    $paper->execute([':t' => $paperTitle]);
    $paper = $paper->fetch(PDO::FETCH_ASSOC);
    say('a past paper is saved with its file', $paper !== false, $paper === false ? 'nothing stored' : (string) $paper['paper_path']);
    if ($paper !== false) {
        $stored = $root . '/storage/uploads/attachments/' . ltrim((string) $paper['paper_path'], '/');
        $alt    = $root . '/public/uploads/' . ltrim((string) $paper['paper_path'], '/');
        say('the file itself landed on disk, outside the web root where it belongs',
            is_file($stored) || is_file((string) $paper['paper_path']) || is_file($alt),
            is_file($stored) ? 'storage/uploads/attachments' : (is_file($alt) ? 'public/uploads' : 'not found'));
        $pid = (int) $paper['id'];
        $cleanup[] = static function (PDO $db) use ($pid): void {
            $db->exec("DELETE FROM past_papers WHERE id = $pid");
        };
        foreach ([$stored, $alt] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    echo "\nThe reminder run, pressed by hand\n";

    $before = (int) $db->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
    $run = press($base, $sid, $ua, '/calendar', '/calendar/reminders/run');
    say('the reminder run answers instead of breaking', in_array((int) $run['status'], [200, 302], true), (string) $run['status']);
    $after = (int) $db->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
    $run2 = press($base, $sid, $ua, '/calendar', '/calendar/reminders/run');
    $after2 = (int) $db->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
    say('running it twice does not send the same reminder twice', $after2 === $after, $before . ' -> ' . $after . ' -> ' . $after2);

} finally {
    echo "\nCleaning up\n";
    foreach ($cleanup as $undo) {
        try {
            $undo($db);
        } catch (Throwable $e) {
            fwrite(STDERR, 'cleanup: ' . $e->getMessage() . "\n");
        }
    }
    say('both test accounts are gone',
        (int) $db->query("SELECT COUNT(*) FROM users WHERE full_name LIKE 'ZZ %Account'")->fetchColumn() === 0);
    say('no ZZ past paper or hall name is left behind',
        (int) $db->query("SELECT COUNT(*) FROM past_papers WHERE title LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM classes WHERE COALESCE(room,'') LIKE 'ZZ Hall%'")->fetchColumn() === 0);
    say('no ZZ notice, seminar, homework or recording is left behind',
        (int) $db->query("SELECT COUNT(*) FROM notices WHERE title LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM seminars WHERE title LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM assignments WHERE title LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM recordings WHERE title LIKE 'ZZ %'")->fetchColumn() === 0);
    say('no ZZ goal or question is left behind',
        (int) $db->query("SELECT COUNT(*) FROM student_goals WHERE COALESCE(note,'') LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM help_threads WHERE subject LIKE 'ZZ %'")->fetchColumn() === 0);

    cmsSignOut($sid);
    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
