<?php

declare(strict_types=1);

/**
 * Homework, all the way round: set, seen, submitted, marked, read.
 *
 * Quizzes have had this walk since the start. Homework never did,
 * though it is the same shape with the same people and one extra
 * step -- a person marking by hand rather than the system doing it --
 * and that step is where a mark can land on the wrong submission or
 * not be shown to the child at all.
 *
 * So: a teacher sets a piece of homework and publishes it, the
 * student finds it and writes an answer, the teacher gives it a mark
 * and a line of feedback, and the student reads both back. Then the
 * fee gate is checked from the other side: a piece belonging to an
 * unpaid month must not open.
 *
 * Everything it writes, it removes: the homework, the submission, and
 * the notifications publishing it raised.
 *
 * Development databases only -- between publishing and cleaning up,
 * the class really is told.
 *
 * Usage:  php tests/homework_journey.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-homework/1.0';
$tag  = 'ZZHW' . date('His');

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
    printf("  %-52s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

function sessionFor(array $who): string
{
    $sid = 'hw' . bin2hex(random_bytes(9));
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

// A class whose fee is settled for some month, with a teacher and a
// student: an unpaid student is locked out by design and would prove
// nothing about homework. The homework is then given a due date inside
// that settled month, which is how a real month's work behaves.
$month = (string) ($db->query(
    "SELECT MAX(month_year) FROM payments WHERE payment_status IN ('paid', 'waived')"
)->fetchColumn() ?: date('Y-m-01'));

$case = $db->prepare(
    "SELECT c.id AS class_id, c.class_name, c.teacher_id,
            s.id AS student_id, s.full_name AS student_name,
            COALESCE(s.credential_version, 1) AS student_cv
       FROM classes c
       JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
       JOIN students s ON s.id = e.student_id AND s.status = 'active'
       JOIN payments p ON p.class_id = c.id AND p.student_id = s.id
                      AND p.month_year = :m AND p.payment_status IN ('paid', 'waived')
      WHERE c.status = 'active' AND c.teacher_id IS NOT NULL
   ORDER BY c.id LIMIT 1"
);
$case->execute([':m' => $month]);
$row = $case->fetch(PDO::FETCH_ASSOC);

if ($row === false) {
    echo "No class has a student with a settled fee; the content gate would block everything.\n";
    exit(2);
}

$classId = (int) $row['class_id'];
$studentId = (int) $row['student_id'];

$t = $db->prepare("SELECT id, full_name, COALESCE(credential_version,1) cv FROM users WHERE id = :i");
$t->execute([':i' => (int) $row['teacher_id']]);
$teacher = $t->fetch(PDO::FETCH_ASSOC);

$teacherSid = sessionFor(['id' => (int) $teacher['id'], 'name' => $teacher['full_name'],
                          'role' => 'teacher', 'type' => 'user', 'cv' => (int) $teacher['cv']]);
$studentSid = sessionFor(['id' => $studentId, 'name' => $row['student_name'],
                          'role' => 'student', 'type' => 'student', 'cv' => (int) $row['student_cv']]);

printf(
    "Class #%d %s\n  teacher %s\n  student %s\n  settled month %s\n\n",
    $classId,
    $row['class_name'],
    $teacher['full_name'],
    $row['student_name'],
    date('F Y', strtotime($month))
);

$title = 'ZZ Homework ' . $tag;
$lockedTitle = 'ZZ Homework locked ' . $tag;
$spanTitle = 'ZZ Homework month end ' . $tag;
$answerMark = 'ZZANSWER' . $tag;
$assignmentId = 0;
$lockedId = 0;
$spanId = 0;
$submissionId = 0;
$gateApplies = false;
$gateDue = date('Y-m-01', strtotime('+1 month'));

/** The page as a person reads it, so a mark split across tags still matches. */
function plain(string $html): string
{
    return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
}

try {
    echo "The teacher sets it\n";

    $page = req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua);
    say('the homework form opens', $page['status'] === 200);

    req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua, [
        '_csrf_token'  => token($page['body']),
        'title'        => $title,
        'instructions' => 'Write one paragraph about photosynthesis.',
        'due_at'       => date('Y-m-28\T20:00', strtotime($month)),
        'total_marks'  => '10',
        'action'       => 'publish',
    ]);

    $stmt = $db->prepare("SELECT id, status, total_marks FROM assignments WHERE title = :t");
    $stmt->execute([':t' => $title]);
    $assignment = $stmt->fetch(PDO::FETCH_ASSOC);
    $assignmentId = $assignment !== false ? (int) $assignment['id'] : 0;

    say('the homework is saved', $assignmentId > 0, $assignmentId > 0 ? '#' . $assignmentId : '');
    if ($assignmentId === 0) {
        throw new RuntimeException('nothing to carry on with');
    }
    say('it is published, not left as a draft', ($assignment['status'] ?? '') === 'published', (string) ($assignment['status'] ?? ''));
    say('the marks out of are kept', (float) $assignment['total_marks'] === 10.0);

    echo "\nThe student finds it and answers\n";

    $mine = req($base . '/my/assignments', $studentSid, $ua);
    say('it is on the student\'s homework list', str_contains($mine['body'], $title));

    $sit = req($base . "/my/assignments/{$assignmentId}", $studentSid, $ua);
    $opened = $sit['status'] === 200 && str_contains($sit['body'], 'photosynthesis');
    say('the homework opens for the student', $opened, $opened ? '' : 'HTTP ' . $sit['status'] . ' ' . $sit['location']);

    $answer = 'Plants make food from sunlight. ' . $answerMark;
    req($base . "/my/assignments/{$assignmentId}/submit", $studentSid, $ua, [
        '_csrf_token' => token($sit['body']),
        'answer_text' => $answer,
    ]);

    $read = $db->prepare(
        "SELECT id, answer_text, marks, feedback FROM assignment_submissions
          WHERE assignment_id = :a AND student_id = :s ORDER BY id DESC LIMIT 1"
    );
    $read->execute([':a' => $assignmentId, ':s' => $studentId]);
    $submission = $read->fetch(PDO::FETCH_ASSOC);
    $submissionId = $submission !== false ? (int) $submission['id'] : 0;

    say('the answer reaches the teacher', $submissionId > 0);
    say('the words the student wrote are the words stored',
        $submission !== false && str_contains((string) $submission['answer_text'], $answerMark));

    echo "\nThe teacher marks it\n";

    // The answer itself, not the title: the title carries the same tag,
    // so looking for the tag alone would pass on an empty class list.
    $show = req($base . "/classes/{$classId}/assignments/{$assignmentId}", $teacherSid, $ua);
    say('the teacher sees the hand-in', str_contains($show['body'], $answerMark));

    req($base . "/classes/{$classId}/assignments/{$assignmentId}/mark", $teacherSid, $ua, [
        '_csrf_token'   => token($show['body']),
        'submission_id' => (string) $submissionId,
        'marks'         => '7',
        'feedback'      => 'Good, but mention chlorophyll. ' . $tag,
    ]);

    $read->execute([':a' => $assignmentId, ':s' => $studentId]);
    $marked = $read->fetch(PDO::FETCH_ASSOC);

    say('the mark lands on that hand-in', $marked !== false && (float) $marked['marks'] === 7.0,
        $marked !== false ? (string) $marked['marks'] : '');
    say('the feedback lands with it', $marked !== false && str_contains((string) $marked['feedback'], 'chlorophyll'));

    echo "\nThe student reads the mark\n";

    $after = req($base . "/my/assignments/{$assignmentId}", $studentSid, $ua);
    say('the student sees the mark', str_contains(plain($after['body']), '7 / 10'));
    say('the student sees the feedback', str_contains($after['body'], 'chlorophyll'));

    echo "\nAnd an unpaid month stays shut\n";

    // Set a second piece belonging to a month nobody has paid for. It
    // must be listed and refused, not opened: the gate is as much a
    // part of homework working correctly as the marking is.
    $paidCheck = $db->prepare(
        "SELECT COUNT(*) FROM payments
          WHERE student_id = :s AND class_id = :c AND month_year IN (:m1, :m2)
            AND payment_status IN ('paid', 'waived')"
    );
    $paidCheck->execute([':s' => $studentId, ':c' => $classId, ':m1' => $gateDue, ':m2' => date('Y-m-01')]);
    $freeCard = (string) $db->query(
        "SELECT COALESCE(scholarship_type, '') FROM enrollments
          WHERE student_id = {$studentId} AND class_id = {$classId} LIMIT 1"
    )->fetchColumn();
    $gateApplies = (int) $paidCheck->fetchColumn() === 0 && $freeCard !== 'free_card';

    $page = req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua);
    req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua, [
        '_csrf_token'  => token($page['body']),
        'title'        => $lockedTitle,
        'instructions' => 'This one belongs to an unpaid month.',
        'due_at'       => date('Y-m-20\T20:00', strtotime($gateDue)),
        'total_marks'  => '10',
        'action'       => 'publish',
    ]);
    $stmt->execute([':t' => $lockedTitle]);
    $lockedRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $lockedId = $lockedRow !== false ? (int) $lockedRow['id'] : 0;

    if ($gateApplies && $lockedId > 0) {
        $shut = req($base . "/my/assignments/{$lockedId}", $studentSid, $ua);
        $refused = $shut['status'] !== 200 || !str_contains($shut['body'], 'unpaid month');
        say('an unpaid month does not open', $refused, 'HTTP ' . $shut['status']);
    } else {
        printf("  %-52s %s\n", '--. an unpaid month does not open', 'skipped (this month is settled)');
    }
    echo "\nAnd work set before the month turned still opens\n";

    // The case that was broken: homework set in a settled month but due
    // in the next one. The fee for the due month is not owed yet, so
    // reading only the due date shut the child out of work they had
    // already been given. created_at is moved by hand because the form
    // cannot set it, which is exactly what the clock would have done.
    $page = req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua);
    req($base . "/classes/{$classId}/assignments/create", $teacherSid, $ua, [
        '_csrf_token'  => token($page['body']),
        'title'        => $spanTitle,
        'instructions' => 'Set in the settled month, due in the next one.',
        'due_at'       => date('Y-m-05\T20:00', strtotime($gateDue)),
        'total_marks'  => '10',
        'action'       => 'publish',
    ]);
    $stmt->execute([':t' => $spanTitle]);
    $spanRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $spanId = $spanRow !== false ? (int) $spanRow['id'] : 0;

    if ($gateApplies && $spanId > 0) {
        $db->prepare("UPDATE assignments SET created_at = :c WHERE id = :i")
           ->execute([':c' => date('Y-m-26 19:00', strtotime($month)), ':i' => $spanId]);

        $span = req($base . "/my/assignments/{$spanId}", $studentSid, $ua);
        say('homework set in a settled month, due in the next, opens',
            $span['status'] === 200 && str_contains($span['body'], 'due in the next one'),
            'HTTP ' . $span['status']);
    } else {
        printf("  %-52s %s\n", '--. set before the month turned', 'skipped (this month is settled)');
    }
} finally {
    echo "\nCleaning up\n";

    if ($submissionId > 0) {
        $db->prepare("DELETE FROM assignment_submissions WHERE id = :i")->execute([':i' => $submissionId]);
    }
    foreach ([$assignmentId, $lockedId, $spanId] as $id) {
        if ($id <= 0) {
            continue;
        }
        $db->prepare("DELETE FROM assignment_submissions WHERE assignment_id = :i")->execute([':i' => $id]);
        foreach (['assignment_published', 'assignment'] as $kind) {
            $db->prepare("DELETE FROM notifications WHERE related_entity_type = :k AND related_entity_id = :i")
               ->execute([':k' => $kind, ':i' => $id]);
            $db->prepare("DELETE FROM reminder_dispatches WHERE source_type = :k AND source_id = :i")
               ->execute([':k' => $kind, ':i' => $id]);
        }
        $db->prepare("DELETE FROM assignments WHERE id = :i")->execute([':i' => $id]);
    }

    $left = (int) $db->query("SELECT COUNT(*) FROM assignments WHERE title LIKE 'ZZ Homework%'")->fetchColumn();
    say('the test removed its own data', $left === 0, $left === 0 ? '' : $left . ' left');

    $dir = session_save_path() ?: sys_get_temp_dir();
    foreach ([$teacherSid, $studentSid] as $sid) {
        @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
    }

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
