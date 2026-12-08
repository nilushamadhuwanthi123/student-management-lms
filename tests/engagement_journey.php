<?php

declare(strict_types=1);

/**
 * The parts of the system that talk to families, walked end to end:
 * the parent's own portal, the notice board, a question to the
 * teacher, and a seminar someone signs up for.
 *
 * These are the modules nothing else covered. They matter because they
 * are where a parent forms their first opinion of the place: a notice
 * the class never sees, a question the teacher never gets, a reply the
 * child cannot read back. None of that raises an error in a log.
 *
 * Development databases only -- between posting and cleaning up, the
 * class and its parents really are notified.
 *
 * Usage:  php tests/engagement_journey.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-engagement/1.0';
$tag  = 'ZZEN' . date('His');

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
    $sid = 'en' . bin2hex(random_bytes(9));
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

// A parent with a child in an active class that has a teacher: the
// whole chain needs all three people to exist.
$case = $db->prepare(
    "SELECT p.id AS parent_id, p.parent_name AS parent_name,
            COALESCE(p.credential_version, 1) AS parent_cv,
            s.id AS student_id, s.full_name AS student_name,
            COALESCE(s.credential_version, 1) AS student_cv,
            c.id AS class_id, c.class_name, c.teacher_id
       FROM parents p
       JOIN students s ON s.id = p.student_id AND s.status = 'active'
       JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
       JOIN classes c ON c.id = e.class_id AND c.status = 'active' AND c.teacher_id IS NOT NULL
      WHERE p.status = 'active'
   ORDER BY p.id LIMIT 1"
);
$case->execute();
$row = $case->fetch(PDO::FETCH_ASSOC);

if ($row === false) {
    echo "No active parent has a child in a class with a teacher; nothing to walk.\n";
    exit(2);
}

$classId = (int) $row['class_id'];
$studentId = (int) $row['student_id'];
$parentId = (int) $row['parent_id'];

$t = $db->prepare("SELECT id, full_name, role, COALESCE(credential_version,1) cv FROM users WHERE id = :i");
$t->execute([':i' => (int) $row['teacher_id']]);
$teacher = $t->fetch(PDO::FETCH_ASSOC);

// The super admin posts the notice and the seminar: a teacher may post
// for their own class too, but the office is who does it in practice.
$sa = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv FROM users
      WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($sa === false) {
    echo "No active super admin; nothing can be posted.\n";
    exit(2);
}

$teacherSid = sessionFor(['id' => (int) $teacher['id'], 'name' => $teacher['full_name'],
                          'role' => (string) $teacher['role'], 'type' => 'user', 'cv' => (int) $teacher['cv']]);
$adminSid = sessionFor(['id' => (int) $sa['id'], 'name' => $sa['full_name'],
                        'role' => 'super_admin', 'type' => 'user', 'cv' => (int) $sa['cv']]);
$studentSid = sessionFor(['id' => $studentId, 'name' => $row['student_name'],
                          'role' => 'student', 'type' => 'student', 'cv' => (int) $row['student_cv']]);
$parentSid = sessionFor(['id' => $parentId, 'name' => $row['parent_name'],
                         'role' => 'parent', 'type' => 'parent', 'cv' => (int) $row['parent_cv']]);

// A child in another class, to be sure the parent's pages are about
// their own child and nobody else's.
$otherStmt = $db->prepare(
    "SELECT s.full_name FROM students s
       JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
      WHERE s.id <> :s AND e.class_id <> :c AND s.status = 'active'
   ORDER BY s.id LIMIT 1"
);
$otherStmt->execute([':s' => $studentId, ':c' => $classId]);
$otherChild = (string) ($otherStmt->fetchColumn() ?: '');

printf(
    "Class #%d %s\n  teacher %s\n  student %s\n  parent  %s\n  posting as %s\n\n",
    $classId,
    $row['class_name'],
    $teacher['full_name'],
    $row['student_name'],
    $row['parent_name'],
    $sa['full_name']
);

$noticeId = 0;
$threadId = 0;
$seminarId = 0;

try {
    echo "The parent's own pages\n";

    $pages = [
        '/family'              => 'overview',
        '/family/marks'        => 'marks',
        '/family/fees'         => 'fees',
        '/family/assignments'  => 'homework',
        '/family/recordings'   => 'recordings',
        '/family/notices'      => 'notices',
        '/family/seminars'     => 'seminars',
        '/family/help'         => 'help',
        '/family/calendar'     => 'calendar',
        '/family/account'      => 'account',
    ];
    $broken = [];
    foreach ($pages as $path => $label) {
        $r = req($base . $path, $parentSid, $ua);
        if ($r['status'] !== 200) {
            $broken[] = $label . ' (HTTP ' . $r['status'] . ($r['location'] !== '' ? ' -> ' . $r['location'] : '') . ')';
        }
    }
    say('every page of the parent portal opens', $broken === [], implode(', ', $broken));

    $overview = req($base . '/family', $parentSid, $ua);
    say('the overview is about their own child', str_contains($overview['body'], (string) $row['student_name']));

    $marks = req($base . '/family/marks', $parentSid, $ua);
    say('the marks page is about their own child', str_contains($marks['body'], (string) $row['student_name']));

    if ($otherChild !== '' && $otherChild !== (string) $row['student_name']) {
        $leak = str_contains($marks['body'], $otherChild)
            || str_contains(req($base . '/family/fees', $parentSid, $ua)['body'], $otherChild);
        say('no other family\'s child appears', !$leak, $leak ? 'saw ' . $otherChild : '');
    } else {
        printf("  %-56s %s\n", '--. no other family\'s child appears', 'skipped (no second child)');
    }

    // A parent is not staff, whatever they type in the address bar.
    $forbidden = ['/students', '/payments', '/classes', '/notices/create'];
    $gotIn = [];
    foreach ($forbidden as $path) {
        $r = req($base . $path, $parentSid, $ua);
        if ($r['status'] === 200) {
            $gotIn[] = $path;
        }
    }
    say('staff pages stay shut to a parent', $gotIn === [], implode(', ', $gotIn));

    echo "\nA notice for the class\n";

    $noticeTitle = 'ZZ Notice ' . $tag;
    $page = req($base . '/notices/create', $adminSid, $ua);
    say('the notice form opens', $page['status'] === 200);

    req($base . '/notices/create', $adminSid, $ua, [
        '_csrf_token'  => token($page['body']),
        'title'        => $noticeTitle,
        'body'         => 'Bring your practical books tomorrow. ' . $tag,
        'audience'     => 'class',
        'class_id'     => (string) $classId,
        'publish_at'   => date('Y-m-d\TH:i'),
        'for_students' => '1',
        'for_parents'  => '1',
        'action'       => 'publish',
    ]);

    $stmt = $db->prepare("SELECT id, status FROM notices WHERE title = :t");
    $stmt->execute([':t' => $noticeTitle]);
    $notice = $stmt->fetch(PDO::FETCH_ASSOC);
    $noticeId = $notice !== false ? (int) $notice['id'] : 0;

    say('the notice is saved and published', $noticeId > 0 && ($notice['status'] ?? '') === 'published',
        $noticeId > 0 ? '#' . $noticeId . ' ' . $notice['status'] : 'not saved');

    say('the student sees it', str_contains(req($base . '/my/notices', $studentSid, $ua)['body'], $noticeTitle));
    say('the parent sees it', str_contains(req($base . '/family/notices', $parentSid, $ua)['body'], $noticeTitle));

    $heard = (int) $db->query(
        "SELECT COUNT(*) FROM notifications WHERE related_entity_type = 'notice' AND related_entity_id = " . $noticeId
    )->fetchColumn();
    say('the class and their parents were told', $heard > 0, $heard . ' notified');

    echo "\nA question to the teacher\n";

    $subject = 'ZZ Question ' . $tag;
    $ask = req($base . '/my/help', $studentSid, $ua);
    say('the question form opens for the student', $ask['status'] === 200);

    req($base . '/my/help', $studentSid, $ua, [
        '_csrf_token' => token($ask['body']),
        'kind'        => 'question',
        'class_id'    => (string) $classId,
        'subject'     => $subject,
        'body'        => 'I did not understand sum 4. ' . $tag,
    ]);

    $stmt = $db->prepare("SELECT id, status FROM help_threads WHERE subject = :s");
    $stmt->execute([':s' => $subject]);
    $thread = $stmt->fetch(PDO::FETCH_ASSOC);
    $threadId = $thread !== false ? (int) $thread['id'] : 0;
    say('the question is saved', $threadId > 0, $threadId > 0 ? '#' . $threadId : '');

    if ($threadId > 0) {
        say('it reaches the teacher\'s inbox',
            str_contains(req($base . '/help', $teacherSid, $ua)['body'], $subject));

        $open = req($base . '/help/' . $threadId, $teacherSid, $ua);
        say('the teacher can open it and read the question',
            $open['status'] === 200 && str_contains($open['body'], 'sum 4'));

        $reply = 'Read page 42 again, then try sum 4. ' . $tag;
        req($base . '/help/' . $threadId . '/reply', $teacherSid, $ua, [
            '_csrf_token' => token($open['body']),
            'body'        => $reply,
        ]);

        $stored = $db->prepare(
            "SELECT COUNT(*) FROM help_messages WHERE thread_id = :t AND body LIKE :b"
        );
        $stored->execute([':t' => $threadId, ':b' => '%page 42%']);
        say('the reply is stored', (int) $stored->fetchColumn() === 1);

        $back = req($base . '/my/help/' . $threadId, $studentSid, $ua);
        say('the student reads the reply', str_contains($back['body'], 'page 42'));

        // The thread belongs to this family. Another student must not
        // be able to open it by guessing the number.
        $stranger = $db->prepare(
            "SELECT id, full_name, COALESCE(credential_version,1) cv FROM students
              WHERE id <> :s AND status = 'active' ORDER BY id LIMIT 1"
        );
        $stranger->execute([':s' => $studentId]);
        $sx = $stranger->fetch(PDO::FETCH_ASSOC);
        if ($sx !== false) {
            $sxSid = sessionFor(['id' => (int) $sx['id'], 'name' => $sx['full_name'],
                                 'role' => 'student', 'type' => 'student', 'cv' => (int) $sx['cv']]);
            $peek = req($base . '/my/help/' . $threadId, $sxSid, $ua);
            say('another child cannot read this conversation',
                $peek['status'] !== 200 || !str_contains($peek['body'], 'sum 4'), 'HTTP ' . $peek['status']);
            @unlink(rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sxSid);
        }
    }

    echo "\nA seminar someone signs up for\n";

    $seminarTitle = 'ZZ Seminar ' . $tag;
    $page = req($base . '/seminars/create', $adminSid, $ua);
    say('the seminar form opens', $page['status'] === 200);

    req($base . '/seminars/create', $adminSid, $ua, [
        '_csrf_token'           => token($page['body']),
        'title'                 => $seminarTitle,
        'description'           => 'Revision seminar. ' . $tag,
        'event_date'            => date('Y-m-d', strtotime('+10 days')),
        'start_time'            => '09:00',
        'end_time'              => '11:00',
        'venue'                 => 'Hall',
        'target_scope'          => 'class',
        'class_id'              => (string) $classId,
        'registration_required' => '1',
        'max_capacity'          => '50',
        'for_students'          => '1',
        'for_parents'           => '1',
        'action'                => 'publish',
    ]);

    $stmt = $db->prepare("SELECT id, status, registration_required FROM seminars WHERE title = :t");
    $stmt->execute([':t' => $seminarTitle]);
    $seminar = $stmt->fetch(PDO::FETCH_ASSOC);
    $seminarId = $seminar !== false ? (int) $seminar['id'] : 0;

    say('the seminar is saved and published', $seminarId > 0 && ($seminar['status'] ?? '') === 'published',
        $seminarId > 0 ? '#' . $seminarId . ' ' . $seminar['status'] : 'not saved');

    if ($seminarId > 0) {
        $mine = req($base . '/my/seminars', $studentSid, $ua);
        say('the student sees the seminar', str_contains($mine['body'], $seminarTitle));

        req($base . '/my/seminars/' . $seminarId . '/register', $studentSid, $ua, [
            '_csrf_token' => token($mine['body']),
        ]);
        $reg = $db->prepare(
            "SELECT status FROM seminar_registrations
              WHERE seminar_id = :e AND user_type = 'student' AND user_id = :s"
        );
        $reg->execute([':e' => $seminarId, ':s' => $studentId]);
        say('signing up is recorded', (string) ($reg->fetchColumn() ?: '') === 'registered');

        $list = req($base . '/seminars/' . $seminarId . '/registrants', $adminSid, $ua);
        say('the office sees who signed up',
            $list['status'] === 200 && str_contains($list['body'], (string) $row['student_name']));

        $again = req($base . '/my/seminars', $studentSid, $ua);
        req($base . '/my/seminars/' . $seminarId . '/unregister', $studentSid, $ua, [
            '_csrf_token' => token($again['body']),
        ]);
        $reg->execute([':e' => $seminarId, ':s' => $studentId]);
        $after = (string) ($reg->fetchColumn() ?: 'gone');
        say('pulling out is recorded too', $after !== 'registered', $after);

        say('the parent sees the seminar as well',
            str_contains(req($base . '/family/seminars', $parentSid, $ua)['body'], $seminarTitle));
    }
} finally {
    echo "\nCleaning up\n";

    if ($threadId > 0) {
        $db->prepare("DELETE FROM help_messages WHERE thread_id = :t")->execute([':t' => $threadId]);
        foreach (['help', 'help_thread'] as $kind) {
            $db->prepare("DELETE FROM notifications WHERE related_entity_type = :k AND related_entity_id = :t")
               ->execute([':k' => $kind, ':t' => $threadId]);
        }
        $db->prepare("DELETE FROM help_threads WHERE id = :t")->execute([':t' => $threadId]);
    }
    if ($seminarId > 0) {
        $db->prepare("DELETE FROM seminar_registrations WHERE seminar_id = :e")->execute([':e' => $seminarId]);
        $db->prepare("DELETE FROM notifications WHERE related_entity_type = 'seminar' AND related_entity_id = :e")
           ->execute([':e' => $seminarId]);
        $db->prepare("DELETE FROM reminder_dispatches WHERE source_type = 'seminar' AND source_id = :e")
           ->execute([':e' => $seminarId]);
        $db->prepare("DELETE FROM seminars WHERE id = :e")->execute([':e' => $seminarId]);
    }
    if ($noticeId > 0) {
        $db->prepare("DELETE FROM notifications WHERE related_entity_type = 'notice' AND related_entity_id = :i")
           ->execute([':i' => $noticeId]);
        $db->prepare("DELETE FROM reminder_dispatches WHERE source_type = 'notice' AND source_id = :i")
           ->execute([':i' => $noticeId]);
        $db->prepare("DELETE FROM notices WHERE id = :i")->execute([':i' => $noticeId]);
    }

    $left = 0;
    foreach ([['notices', 'title', 'ZZ Notice%'], ['help_threads', 'subject', 'ZZ Question%'],
              ['seminars', 'title', 'ZZ Seminar%']] as [$table, $col, $like]) {
        $left += (int) $db->query("SELECT COUNT(*) FROM {$table} WHERE {$col} LIKE '{$like}'")->fetchColumn();
    }
    say('the test removed its own data', $left === 0, $left === 0 ? '' : $left . ' left');

    $dir = session_save_path() ?: sys_get_temp_dir();
    foreach ([$teacherSid, $adminSid, $studentSid, $parentSid] as $sid) {
        @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
    }

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
