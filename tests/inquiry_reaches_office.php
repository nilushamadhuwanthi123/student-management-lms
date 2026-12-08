<?php

declare(strict_types=1);

/**
 * A parent asks to join, from the public website. Who hears about it?
 *
 * This is the first thing a new family ever does with the system, and
 * the only one where the cost of silence is a student who goes
 * somewhere else. So the whole path is walked: the form on the home
 * page, the row it writes, the office's Inquiries list, and the bell
 * notification that tells them it is there.
 *
 * The visitor really is a visitor -- no session is forged for them,
 * only a cookie jar, because the CSRF token belongs to the session
 * the form was served in and a request without it is refused.
 *
 * Development databases only. The inquiry and its notifications are
 * removed again.
 *
 * Usage:  php tests/inquiry_reaches_office.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-inquiry/1.0';
$tag  = 'ZZINQ' . date('His');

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

$jar = tempnam(sys_get_temp_dir(), 'zzinq');

/** A visitor's request: no login, but the same cookie jar throughout. */
function visitor(string $url, string $ua, string $jar, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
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

$inquiryId = 0;

// What the owner's bell says before anyone writes in.
$owner = (int) $db->query(
    "SELECT id FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetchColumn();
$unreadBefore = (int) $db->query(
    "SELECT COUNT(*) FROM notifications
      WHERE recipient_type = 'user' AND recipient_id = {$owner} AND is_read = 0"
)->fetchColumn();

try {
    echo "A parent asks to join\n";

    $home = visitor($base . '/', $ua, $jar);
    say('the home page opens for a visitor', $home['status'] === 200);

    preg_match('/<form[^>]*action="[^"]*\/inquiry"[\s\S]*?<\/form>/i', $home['body'], $f);
    $form = $f[0] ?? '';
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $form, $t);
    preg_match_all('/<option value="(\d+)"/', $form, $opts);
    $branchId = (int) ($opts[1][array_key_last($opts[1])] ?? 0);

    say('the inquiry form is on it', $form !== '' && ($t[1] ?? '') !== '');
    say('it offers a branch to choose', $branchId > 0, '#' . $branchId);

    // The form refuses anything filled in under three seconds, the way
    // a script would. A parent takes longer; so does this.
    sleep(4);

    $sent = visitor($base . '/inquiry', $ua, $jar, [
        '_csrf_token'  => $t[1] ?? '',
        'started_at'   => (string) (time() - 30),
        'website'      => '',
        'parent_name'  => 'ZZ Inquiry Parent ' . $tag,
        'phone'        => '0771234567',
        'email'        => 'zz.inquiry@example.com',
        'student_name' => 'ZZ Inquiry Child',
        'grade'        => '8',
        'branch_id'    => (string) $branchId,
        'message'      => 'Does the Grade 8 class have space? ' . $tag,
    ]);
    say('the form is accepted', in_array($sent['status'], [200, 302], true), 'HTTP ' . $sent['status']);

    $row = $db->prepare("SELECT * FROM contact_messages WHERE full_name LIKE :n ORDER BY id DESC LIMIT 1");
    $row->execute([':n' => '%' . $tag]);
    $inquiry = $row->fetch(PDO::FETCH_ASSOC);
    $inquiryId = $inquiry !== false ? (int) $inquiry['id'] : 0;

    say('the inquiry is stored', $inquiryId > 0, $inquiryId > 0 ? '#' . $inquiryId : 'nothing saved');
    if ($inquiryId === 0) {
        throw new RuntimeException('nothing to follow');
    }
    say('with the branch, grade and phone the parent gave',
        (int) $inquiry['institute_id'] === $branchId
        && (string) $inquiry['grade'] === '8'
        && (string) $inquiry['phone'] === '0771234567');
    say('and it is waiting, not already closed', (string) $inquiry['status'] === 'new');

    echo "\nThe office hears about it\n";

    [$sid, $who] = cmsSignIn($db, 'inq');

    $list = cmsReq($base . '/inquiries', $sid, $ua);
    say('it is on the office\'s Inquiries list',
        $list['status'] === 200 && str_contains($list['body'], $tag));
    say('the phone number is there to call back', str_contains($list['body'], '0771234567'));

    $bell = $db->prepare(
        "SELECT recipient_id, recipient_type, title, body FROM notifications
          WHERE related_entity_type = 'inquiry' AND related_entity_id = :i"
    );
    $bell->execute([':i' => $inquiryId]);
    $rang = $bell->fetchAll(PDO::FETCH_ASSOC);

    say('a bell notification was raised', $rang !== [], count($rang) . ' people');
    say('it says what it is and for which grade',
        $rang !== [] && str_contains((string) $rang[0]['title'], 'Grade 8'),
        (string) ($rang[0]['title'] ?? ''));
    say('it carries the name and the number, so nobody has to go looking',
        $rang !== [] && str_contains((string) $rang[0]['body'], '0771234567')
        && str_contains((string) $rang[0]['body'], $tag));

    // The owner must hear about every branch's inquiries.
    $toOwner = array_filter($rang, static fn (array $r): bool => (int) $r['recipient_id'] === $owner
        && $r['recipient_type'] === 'user');
    say('the owner is one of them', $toOwner !== []);

    // The count on the bell in the header is what anyone actually
    // notices, so it is the thing to check, not the row in the table.
    $unreadAfter = (int) $db->query(
        "SELECT COUNT(*) FROM notifications
          WHERE recipient_type = 'user' AND recipient_id = {$owner} AND is_read = 0"
    )->fetchColumn();
    say('the number on their bell went up by one', $unreadAfter === $unreadBefore + 1,
        $unreadBefore . ' -> ' . $unreadAfter);

    // And it is unread, in the inbox, where a bell is any use at all.
    // The tag, not "Grade 8": the inbox is full of other Grade 8
    // messages, and matching one of those would pass with the bell
    // switched off entirely -- which is exactly what it did once.
    $inbox = cmsReq($base . '/messages?status=unread', $sid, $ua);
    say('it is unread in the office\'s inbox', str_contains($inbox['body'], $tag));

    // Nobody outside the office hears a word about a family's phone number.
    $student = $db->query(
        "SELECT COUNT(*) FROM notifications n
          WHERE n.related_entity_type = 'inquiry' AND n.related_entity_id = " . $inquiryId . "
            AND n.recipient_type <> 'user'"
    )->fetchColumn();
    say('no student or parent was told', (int) $student === 0);

    cmsSignOut($sid);
} finally {
    echo "\nCleaning up\n";

    if ($inquiryId > 0) {
        $db->prepare("DELETE FROM notifications WHERE related_entity_type = 'inquiry' AND related_entity_id = :i")
           ->execute([':i' => $inquiryId]);
        $db->prepare("DELETE FROM contact_messages WHERE id = :i")->execute([':i' => $inquiryId]);
    }
    $db->prepare("DELETE FROM contact_messages WHERE full_name LIKE 'ZZ Inquiry Parent%'")->execute();

    $left = (int) $db->query("SELECT COUNT(*) FROM contact_messages WHERE full_name LIKE 'ZZ %'")->fetchColumn();
    say('the test removed its own inquiry', $left === 0, $left === 0 ? '' : (string) $left);

    @unlink($jar);

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
