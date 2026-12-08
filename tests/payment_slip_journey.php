<?php

declare(strict_types=1);

/**
 * A bank slip, from the family's phone to a settled fee.
 *
 * This is the one journey in the system that moves money, and the one
 * the office will not forgive being wrong: a slip approved twice, an
 * amount larger than the fee, a fee marked settled when it is not, or
 * a class that stays locked after the money is in. Nothing covered it.
 *
 * Walks: the family uploads a slip for their own fee; the fee itself
 * does not move yet; the office finds it in the queue; approving it
 * settles the fee and opens that month; approving it a second time is
 * refused; and another family cannot fetch the slip image.
 *
 * It writes to a real fee row and puts it back exactly as it was,
 * including the notes and the paid-at timestamp. Development
 * databases only.
 *
 * Usage:  php tests/payment_slip_journey.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-slips/1.0';
$tag  = 'ZZSLIP' . date('His');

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
    $sid = 'sl' . bin2hex(random_bytes(9));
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

/** @param array<string, mixed>|null $post */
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
        // A CURLFile anywhere in the array means multipart, which is
        // what the upload form really sends.
        $multipart = false;
        foreach ($post as $v) {
            if ($v instanceof CURLFile) {
                $multipart = true;
                break;
            }
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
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

// A fee still waiting to be paid, belonging to an active student.
$fee = $db->query(
    "SELECT p.*, s.full_name AS student_name, COALESCE(s.credential_version,1) AS student_cv, c.class_name
       FROM payments p
       JOIN students s ON s.id = p.student_id AND s.status = 'active'
       JOIN classes c ON c.id = p.class_id
      WHERE p.payment_status IN ('pending', 'overdue')
        AND (p.amount_due - p.amount_paid) > 0
        AND NOT EXISTS (SELECT 1 FROM payment_slips ps WHERE ps.payment_id = p.id AND ps.status = 'pending')
   ORDER BY p.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($fee === false) {
    echo "No unpaid fee to work with; nothing to walk.\n";
    exit(2);
}

$reviewer = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv FROM users
      WHERE role IN ('super_admin', 'admin') AND status = 'active' ORDER BY FIELD(role,'super_admin','admin'), id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($reviewer === false) {
    echo "No office account to review the slip.\n";
    exit(2);
}

$paymentId = (int) $fee['id'];
$studentId = (int) $fee['student_id'];
$outstanding = round((float) $fee['amount_due'] - (float) $fee['amount_paid'], 2);

// Exactly how the fee row stands now, to be put back at the end.
$beforeFee = $db->query("SELECT * FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);

$studentSid = sessionFor(['id' => $studentId, 'name' => $fee['student_name'],
                          'role' => 'student', 'type' => 'student', 'cv' => (int) $fee['student_cv']]);
$officeSid = sessionFor(['id' => (int) $reviewer['id'], 'name' => $reviewer['full_name'],
                         'role' => 'super_admin', 'type' => 'user', 'cv' => (int) $reviewer['cv']]);

printf(
    "Fee #%d  %s  %s  %s\n  still due Rs. %s\n  reviewer %s\n\n",
    $paymentId,
    $fee['student_name'],
    $fee['class_name'],
    $fee['month_year'],
    number_format($outstanding, 2),
    $reviewer['full_name']
);

// A one-pixel PNG standing in for a photo of the slip.
$slipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_slip_' . $tag . '.png';
file_put_contents($slipFile, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/wFhUb0bAAAAAElFTkSuQmCC'
));

$slipId = 0;
$storedPath = '';

try {
    echo "The family sends the slip\n";

    $page = req($base . '/my/payments', $studentSid, $ua);
    say('the payments page opens for the student', $page['status'] === 200);
    say('the unpaid fee is listed', str_contains($page['body'], (string) $fee['month_year'])
        || str_contains($page['body'], (string) $fee['class_name']));

    req($base . '/my/payments/slip', $studentSid, $ua, [
        '_csrf_token' => token($page['body']),
        'payment_id'  => (string) $paymentId,
        'amount'      => (string) $outstanding,
        'paid_on'     => date('Y-m-d'),
        'method'      => 'bank_deposit',
        'reference'   => $tag,
        'bank_name'   => 'ZZ Bank',
        'slip'        => new CURLFile($slipFile, 'image/png', 'slip.png'),
    ]);

    $slip = $db->prepare("SELECT * FROM payment_slips WHERE bank_reference = :r");
    $slip->execute([':r' => $tag]);
    $row = $slip->fetch(PDO::FETCH_ASSOC);
    $slipId = $row !== false ? (int) $row['id'] : 0;
    $storedPath = $row !== false ? (string) $row['file_path'] : '';

    say('the slip is stored and waiting', $slipId > 0 && ($row['status'] ?? '') === 'pending',
        $slipId > 0 ? '#' . $slipId . ' ' . $row['status'] : 'not stored');
    if ($slipId === 0) {
        throw new RuntimeException('nothing to review');
    }
    $onDisk = $root . '/storage/uploads/attachments/' . ltrim($storedPath, '/\\');
    say('the image came with it', $storedPath !== '' && is_file($onDisk), $storedPath);

    // An upload is not a payment. Until the office says so, the fee and
    // the month's lock must be exactly where they were.
    $mid = $db->query("SELECT amount_paid, payment_status FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);
    say('the fee itself has not moved yet',
        (float) $mid['amount_paid'] === (float) $beforeFee['amount_paid']
        && $mid['payment_status'] === $beforeFee['payment_status'],
        $mid['payment_status']);

    $access = new \App\Services\ContentAccessService();
    say('the month is still locked',
        !$access->hasPaidFor($studentId, (int) $fee['class_id'], (string) $fee['month_year']));

    // Only the family and the office may see the image.
    $stranger = $db->prepare(
        "SELECT id, full_name, COALESCE(credential_version,1) cv FROM students
          WHERE id <> :s AND status = 'active' ORDER BY id LIMIT 1"
    );
    $stranger->execute([':s' => $studentId]);
    $sx = $stranger->fetch(PDO::FETCH_ASSOC);
    if ($sx !== false) {
        $sxSid = sessionFor(['id' => (int) $sx['id'], 'name' => $sx['full_name'],
                             'role' => 'student', 'type' => 'student', 'cv' => (int) $sx['cv']]);
        $peek = req($base . '/payment-slips/' . $slipId . '/file', $sxSid, $ua);
        say('another family cannot open the slip image', $peek['status'] !== 200, 'HTTP ' . $peek['status']);
        @unlink(rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sxSid);
    }

    echo "\nThe office reviews it\n";

    $alerted = (int) $db->query(
        "SELECT COUNT(*) FROM notifications
          WHERE related_entity_type = 'payment_slip' AND related_entity_id = {$slipId}
            AND recipient_type = 'user'"
    )->fetchColumn();
    say('the office was told a slip is waiting', $alerted > 0, $alerted . ' alerted');

    $queue = req($base . '/payments/slips', $officeSid, $ua);
    say('the review queue opens', $queue['status'] === 200);
    say('the slip is in the queue', str_contains($queue['body'], $tag)
        || str_contains($queue['body'], (string) $fee['student_name']));

    // More than the fee must be refused outright.
    req($base . '/payments/slips/' . $slipId . '/approve', $officeSid, $ua, [
        '_csrf_token'     => token($queue['body']),
        'approved_amount' => (string) round($outstanding + 1000, 2),
    ]);
    $state = $db->query("SELECT status FROM payment_slips WHERE id = {$slipId}")->fetchColumn();
    $feeNow = $db->query("SELECT amount_paid FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);
    say('more than the fee is refused', $state === 'pending'
        && (float) $feeNow['amount_paid'] === (float) $beforeFee['amount_paid'], (string) $state);

    // Now the real amount.
    $queue = req($base . '/payments/slips', $officeSid, $ua);
    req($base . '/payments/slips/' . $slipId . '/approve', $officeSid, $ua, [
        '_csrf_token'     => token($queue['body']),
        'approved_amount' => (string) $outstanding,
    ]);

    $after = $db->query("SELECT * FROM payment_slips WHERE id = {$slipId}")->fetch(PDO::FETCH_ASSOC);
    $feeAfter = $db->query("SELECT * FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);

    say('the slip is approved', ($after['status'] ?? '') === 'approved', (string) ($after['status'] ?? ''));
    say('the amount lands on the fee',
        round((float) $feeAfter['amount_paid'], 2) === round((float) $beforeFee['amount_paid'] + $outstanding, 2),
        (string) $feeAfter['amount_paid']);
    say('the fee is settled', $feeAfter['payment_status'] === 'paid', (string) $feeAfter['payment_status']);
    say('who approved it is recorded', (int) $after['reviewed_by'] === (int) $reviewer['id']);

    // The whole point of paying: the month opens.
    $opened = new \App\Services\ContentAccessService();
    say('the month now opens for the student',
        $opened->hasPaidFor($studentId, (int) $fee['class_id'], (string) $fee['month_year']));

    $told = (int) $db->query(
        "SELECT COUNT(*) FROM notifications
          WHERE related_entity_type = 'payment_slip' AND related_entity_id = {$slipId}
            AND recipient_type IN ('student', 'parent')"
    )->fetchColumn();
    say('the family was told', $told > 0, $told . ' notified');

    // Twice is the mistake that matters: the money would be counted
    // again on a fee that is already settled.
    $queue = req($base . '/payments/slips', $officeSid, $ua);
    req($base . '/payments/slips/' . $slipId . '/approve', $officeSid, $ua, [
        '_csrf_token'     => token($queue['body']),
        'approved_amount' => (string) $outstanding,
    ]);
    $twice = $db->query("SELECT amount_paid FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);
    say('approving the same slip twice changes nothing',
        round((float) $twice['amount_paid'], 2) === round((float) $feeAfter['amount_paid'], 2),
        (string) $twice['amount_paid']);

    $receipt = req($base . '/my/payments', $studentSid, $ua);
    say('the family sees the settled fee', $receipt['status'] === 200);
} finally {
    echo "\nPutting the fee back\n";

    // The fee row, exactly as it was found: a test that moves money and
    // leaves it moved is worse than no test.
    $db->prepare(
        "UPDATE payments
            SET amount_paid = :paid, payment_status = :status, paid_at = :paid_at,
                marked_by = :by, notes = :notes
          WHERE id = :id"
    )->execute([
        ':paid'    => $beforeFee['amount_paid'],
        ':status'  => $beforeFee['payment_status'],
        ':paid_at' => $beforeFee['paid_at'],
        ':by'      => $beforeFee['marked_by'],
        ':notes'   => $beforeFee['notes'],
        ':id'      => $paymentId,
    ]);

    if ($slipId > 0) {
        $db->prepare("DELETE FROM payment_slips WHERE id = :i")->execute([':i' => $slipId]);
    }
    $db->prepare("DELETE FROM payment_slips WHERE bank_reference = :r")->execute([':r' => $tag]);
    if ($slipId > 0) {
        $db->prepare(
            "DELETE FROM notifications WHERE related_entity_type = 'payment_slip' AND related_entity_id = :s"
        )->execute([':s' => $slipId]);
    }

    if ($storedPath !== '') {
        @unlink($root . '/storage/uploads/attachments/' . ltrim($storedPath, '/\\'));
    }
    @unlink($slipFile);

    $now = $db->query("SELECT amount_paid, payment_status, paid_at, notes FROM payments WHERE id = {$paymentId}")->fetch(PDO::FETCH_ASSOC);
    $restored = (float) $now['amount_paid'] === (float) $beforeFee['amount_paid']
        && $now['payment_status'] === $beforeFee['payment_status']
        && (string) $now['paid_at'] === (string) $beforeFee['paid_at']
        && (string) $now['notes'] === (string) $beforeFee['notes'];
    say('the fee is exactly as it was found', $restored,
        $restored ? '' : $now['payment_status'] . ' / ' . $now['amount_paid']);

    $left = (int) $db->query("SELECT COUNT(*) FROM payment_slips WHERE bank_reference LIKE 'ZZSLIP%'")->fetchColumn();
    say('no test slip is left behind', $left === 0, $left === 0 ? '' : (string) $left);

    $dir = session_save_path() ?: sys_get_temp_dir();
    foreach ([$studentSid, $officeSid] as $sid) {
        @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
    }

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
