<?php

declare(strict_types=1);

/**
 * The three promises on the acceptance list that nothing had tested.
 *
 * Each one costs the school something real when it breaks: a private
 * meeting link reaching someone who has not paid, a rejected bank slip
 * that never tells the family why, and two classes booked into one
 * hall at the same hour.
 *
 * Development databases only. The class it borrows to test the
 * meeting link is put back exactly as it was.
 *
 * Usage:  php tests/money_and_access.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-access/1.0';
$tag  = 'ZZACC' . date('His');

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

function sessionFor(array $who): string
{
    $sid = 'acc' . bin2hex(random_bytes(9));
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

[$officeSid, $who] = cmsSignIn($db, 'acc');

echo "Three promises nothing had checked\n" . str_repeat('=', 68) . "\n\n";

$restoreClass = null;
$slipId = 0;
$createdClassId = 0;

try {
    // ------------------------------------------------------------------
    echo "A private meeting link\n";

    // A class with a paid student this month, and one of its students
    // whose fee for that month is settled.
    $month = (string) ($db->query(
        "SELECT MAX(month_year) FROM payments WHERE payment_status IN ('paid', 'waived')"
    )->fetchColumn() ?: date('Y-m-01'));

    $paid = $db->prepare(
        "SELECT c.id AS class_id, s.id AS student_id, s.full_name, COALESCE(s.credential_version,1) cv
           FROM classes c
           JOIN enrollments e ON e.class_id = c.id AND e.enrollment_status = 'active'
           JOIN students s ON s.id = e.student_id AND s.status = 'active'
           JOIN payments p ON p.class_id = c.id AND p.student_id = s.id
                          AND p.month_year = :m AND p.payment_status IN ('paid', 'waived')
          WHERE c.status = 'active' ORDER BY c.id LIMIT 1"
    );
    $paid->execute([':m' => $month]);
    $paid = $paid->fetch(PDO::FETCH_ASSOC);

    if ($paid === false) {
        say('a class with a settled fee to test with', false, 'none found');
    } else {
        $classId = (int) $paid['class_id'];
        $restoreClass = $db->query("SELECT delivery_mode, meeting_url FROM classes WHERE id = {$classId}")->fetch(PDO::FETCH_ASSOC);

        $link = 'https://meet.example.com/' . $tag;
        $db->prepare("UPDATE classes SET delivery_mode = 'online', meeting_url = :u WHERE id = :id")
           ->execute([':u' => $link, ':id' => $classId]);

        // The link belongs to the month being taught, so it only shows
        // on the current month and only when that month is settled. In
        // a database whose last paid month is older than today, give
        // this one child a settled fee for this month, and take it away
        // again in the cleanup.
        $thisMonth = date('Y-m-01');
        $settled = $db->prepare(
            "SELECT COUNT(*) FROM payments WHERE student_id = :s AND class_id = :c
               AND month_year = :m AND payment_status IN ('paid', 'waived')"
        );
        $settled->execute([':s' => (int) $paid['student_id'], ':c' => $classId, ':m' => $thisMonth]);
        if ((int) $settled->fetchColumn() === 0) {
            // A fee row belongs to an enrolment, so borrow that child's.
            $enrolment = $db->prepare(
                "SELECT id FROM enrollments WHERE student_id = :s AND class_id = :c LIMIT 1"
            );
            $enrolment->execute([':s' => (int) $paid['student_id'], ':c' => $classId]);
            $enrolmentId = (int) ($enrolment->fetchColumn() ?: 0);

            $db->prepare(
                "INSERT INTO payments (enrollment_id, student_id, class_id, month_year, amount_due, amount_paid, payment_status, paid_at, created_at)
                 VALUES (:e, :s, :c, :m, 0, 0, 'waived', NOW(), NOW())"
            )->execute([
                ':e' => $enrolmentId, ':s' => (int) $paid['student_id'], ':c' => $classId, ':m' => $thisMonth,
            ]);
            $borrowedPayment = (int) $db->lastInsertId();
        }

        $paidSid = sessionFor(['id' => (int) $paid['student_id'], 'name' => $paid['full_name'],
                               'role' => 'student', 'type' => 'student', 'cv' => (int) $paid['cv']]);

        $page = cmsReq($base . '/my/classes/' . $classId, $paidSid, $ua);
        $visible = str_contains($page['body'], $link);
        say('a student who has paid can see the join link', $visible, 'HTTP ' . $page['status']);

        // Someone else's child: not enrolled in this class at all.
        $stranger = $db->prepare(
            "SELECT s.id, s.full_name, COALESCE(s.credential_version,1) cv FROM students s
              WHERE s.status = 'active'
                AND s.id NOT IN (SELECT e.student_id FROM enrollments e WHERE e.class_id = :c)
           ORDER BY s.id LIMIT 1"
        );
        $stranger->execute([':c' => $classId]);
        $stranger = $stranger->fetch(PDO::FETCH_ASSOC);

        if ($stranger !== false) {
            $sxSid = sessionFor(['id' => (int) $stranger['id'], 'name' => $stranger['full_name'],
                                 'role' => 'student', 'type' => 'student', 'cv' => (int) $stranger['cv']]);
            $peek = cmsReq($base . '/my/classes/' . $classId, $sxSid, $ua);
            say('a student not in the class cannot see it', !str_contains($peek['body'], $link), 'HTTP ' . $peek['status']);
            cmsSignOut($sxSid);
        }

        // An enrolled student whose fee for this month is NOT settled.
        $unpaid = $db->prepare(
            "SELECT s.id, s.full_name, COALESCE(s.credential_version,1) cv
               FROM students s
               JOIN enrollments e ON e.student_id = s.id AND e.class_id = :c AND e.enrollment_status = 'active'
              WHERE s.status = 'active'
                AND NOT EXISTS (SELECT 1 FROM payments p
                                 WHERE p.student_id = s.id AND p.class_id = :c2
                                   AND p.payment_status IN ('paid', 'waived'))
           ORDER BY s.id LIMIT 1"
        );
        $unpaid->execute([':c' => $classId, ':c2' => $classId]);
        $unpaid = $unpaid->fetch(PDO::FETCH_ASSOC);

        if ($unpaid !== false) {
            $upSid = sessionFor(['id' => (int) $unpaid['id'], 'name' => $unpaid['full_name'],
                                 'role' => 'student', 'type' => 'student', 'cv' => (int) $unpaid['cv']]);
            $shut = cmsReq($base . '/my/classes/' . $classId, $upSid, $ua);
            say('a student who has not paid cannot see it', !str_contains($shut['body'], $link), 'HTTP ' . $shut['status']);
            cmsSignOut($upSid);
        } else {
            printf("  %-58s %s\n", '--. a student who has not paid cannot see it', 'skipped (everyone has paid)');
        }

        // And nobody outside the portal at all.
        $publicPage = cmsVisit($base . '/timetable', $ua);
        say('the link is nowhere on the public website', !str_contains($publicPage['body'], $link));

        cmsSignOut($paidSid);
    }

    // ------------------------------------------------------------------
    echo "\nA rejected bank slip\n";

    $fee = $db->query(
        "SELECT p.*, s.full_name, COALESCE(s.credential_version,1) cv
           FROM payments p
           JOIN students s ON s.id = p.student_id AND s.status = 'active'
          WHERE p.payment_status IN ('pending', 'overdue') AND (p.amount_due - p.amount_paid) > 0
            AND NOT EXISTS (SELECT 1 FROM payment_slips ps WHERE ps.payment_id = p.id AND ps.status = 'pending')
       ORDER BY p.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($fee === false) {
        say('an unpaid fee to send a slip for', false, 'none found');
    } else {
        $paymentId = (int) $fee['id'];
        $beforeFee = $db->query("SELECT amount_paid, payment_status FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);

        $slipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_acc_' . $tag . '.png';
        file_put_contents($slipFile, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/wFhUb0bAAAAAElFTkSuQmCC'
        ));

        $familySid = sessionFor(['id' => (int) $fee['student_id'], 'name' => $fee['full_name'],
                                 'role' => 'student', 'type' => 'student', 'cv' => (int) $fee['cv']]);

        $page = cmsReq($base . '/my/payments', $familySid, $ua);
        preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $t);

        $ch = curl_init($base . '/my/payments/slip');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_POST => true,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $familySid . '; lms_lang=en',
            CURLOPT_POSTFIELDS => [
                '_csrf_token' => $t[1] ?? '', 'payment_id' => (string) $paymentId,
                'amount' => (string) round((float) $fee['amount_due'] - (float) $fee['amount_paid'], 2),
                'paid_on' => date('Y-m-d'), 'method' => 'bank_deposit', 'reference' => $tag,
                'bank_name' => 'ZZ Bank', 'slip' => new CURLFile($slipFile, 'image/png', 'slip.png'),
            ],
        ]);
        curl_exec($ch);
        curl_close($ch);

        $slip = $db->prepare("SELECT id FROM payment_slips WHERE bank_reference = :r");
        $slip->execute([':r' => $tag]);
        $slipId = (int) ($slip->fetchColumn() ?: 0);
        say('the family can send a slip', $slipId > 0);

        if ($slipId > 0) {
            $queue = cmsReq($base . '/payments/slips', $officeSid, $ua);
            preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $queue['body'], $qt);

            // No reason given: the office must not be able to reject blindly.
            cmsReq($base . '/payments/slips/' . $slipId . '/reject', $officeSid, $ua, [
                '_csrf_token' => $qt[1] ?? '', 'reason' => '',
            ]);
            $state = (string) $db->query("SELECT status FROM payment_slips WHERE id = {$slipId}")->fetchColumn();
            say('rejecting without a reason is refused', $state === 'pending', $state);

            $reason = 'The amount on the slip does not match the fee. ' . $tag;
            $queue = cmsReq($base . '/payments/slips', $officeSid, $ua);
            preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $queue['body'], $qt2);
            cmsReq($base . '/payments/slips/' . $slipId . '/reject', $officeSid, $ua, [
                '_csrf_token' => $qt2[1] ?? '', 'reason' => $reason,
            ]);

            $after = $db->query("SELECT status, review_note, reviewed_by FROM payment_slips WHERE id = {$slipId}")->fetch(PDO::FETCH_ASSOC);
            say('with a reason, the slip is rejected', ($after['status'] ?? '') === 'rejected', (string) ($after['status'] ?? ''));
            say('the reason is kept with it', str_contains((string) ($after['review_note'] ?? ''), $tag));
            say('who rejected it is recorded', (int) ($after['reviewed_by'] ?? 0) > 0);

            $feeNow = $db->query("SELECT amount_paid, payment_status FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);
            say('the fee itself is untouched',
                (float) $feeNow['amount_paid'] === (float) $beforeFee['amount_paid']
                && $feeNow['payment_status'] === $beforeFee['payment_status']);

            $told = (int) $db->query(
                "SELECT COUNT(*) FROM notifications WHERE related_entity_type = 'payment_slip'
                   AND related_entity_id = {$slipId} AND recipient_type IN ('student','parent')"
            )->fetchColumn();
            say('the family is told', $told > 0, $told . ' notified');

            $family = cmsReq($base . '/my/payments', $familySid, $ua);
            say('and the family can read the reason on their own page', str_contains($family['body'], $tag));
        }

        @unlink($slipFile);
        cmsSignOut($familySid);
    }

    // ------------------------------------------------------------------
    echo "\nTwo classes in one hall\n";

    $busy = $db->query(
        "SELECT * FROM classes
          WHERE status = 'active' AND room IS NOT NULL AND room <> ''
            AND start_time IS NOT NULL AND end_time IS NOT NULL
       ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($busy === false) {
        printf("  %-58s %s\n", '--. a clashing class is refused', 'skipped (no class has a hall and times)');
    } else {
        $days = json_decode((string) ($busy['schedule_days'] ?? '[]'), true) ?: ['Saturday'];
        $form = cmsReq($base . '/classes/create', $officeSid, $ua);
        preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $form['body'], $ct);

        $post = [
            '_csrf_token' => $ct[1] ?? '',
            'class_name'  => 'ZZ Clash ' . $tag,
            'subject'     => 'Science',
            'medium'      => 'English',
            'grade'       => 'Grade 6',
            'institute_id' => (string) $busy['institute_id'],
            'room'        => (string) $busy['room'],
            'start_time'  => substr((string) $busy['start_time'], 0, 5),
            'end_time'    => substr((string) $busy['end_time'], 0, 5),
            'monthly_fee' => '1000',
            'status'      => 'active',
        ];
        foreach ($days as $i => $d) {
            $post['schedule_days[' . $i . ']'] = $d;
        }

        cmsReq($base . '/classes/create', $officeSid, $ua, $post);

        $made = $db->prepare("SELECT id FROM classes WHERE class_name = :n");
        $made->execute([':n' => 'ZZ Clash ' . $tag]);
        $createdClassId = (int) ($made->fetchColumn() ?: 0);

        say('a class in a hall already booked at that hour is refused', $createdClassId === 0,
            $createdClassId === 0 ? 'refused' : 'it was created (#' . $createdClassId . ')');
    }
} finally {
    echo "\nPutting everything back\n";

    if ($restoreClass !== null && isset($classId)) {
        $db->prepare("UPDATE classes SET delivery_mode = :d, meeting_url = :u WHERE id = :id")->execute([
            ':d' => $restoreClass['delivery_mode'],
            ':u' => $restoreClass['meeting_url'],
            ':id' => $classId,
        ]);
        $now = $db->query("SELECT delivery_mode, meeting_url FROM classes WHERE id = {$classId}")->fetch(PDO::FETCH_ASSOC);
        say('the class is as it was found',
            $now['delivery_mode'] === $restoreClass['delivery_mode']
            && (string) $now['meeting_url'] === (string) $restoreClass['meeting_url']);
    }

    if (!empty($borrowedPayment)) {
        $db->prepare("DELETE FROM payments WHERE id = :i")->execute([':i' => $borrowedPayment]);
    }

    if ($slipId > 0) {
        $db->prepare("DELETE FROM notifications WHERE related_entity_type = 'payment_slip' AND related_entity_id = :s")
           ->execute([':s' => $slipId]);
        $db->prepare("DELETE FROM payment_slips WHERE id = :s")->execute([':s' => $slipId]);
    }
    $db->prepare("DELETE FROM payment_slips WHERE bank_reference LIKE 'ZZACC%'")->execute();
    if ($createdClassId > 0) {
        $db->prepare("DELETE FROM classes WHERE id = :i")->execute([':i' => $createdClassId]);
    }

    $strays = (int) $db->query("SELECT COUNT(*) FROM classes WHERE class_name LIKE 'ZZ Clash%'")->fetchColumn()
            + (int) $db->query("SELECT COUNT(*) FROM payment_slips WHERE bank_reference LIKE 'ZZACC%'")->fetchColumn();
    say('nothing of the test is left', $strays === 0, $strays === 0 ? '' : (string) $strays);

    cmsSignOut($officeSid);

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
