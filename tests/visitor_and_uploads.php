<?php

declare(strict_types=1);

/**
 * The two write paths nothing else covers: a file going up through a
 * form, and a visitor filling in the public forms.
 *
 * The client's report said an uploaded branch photo did not appear on
 * the website. The display side of that is fixed and tested, but the
 * upload itself was never exercised: every test so far set the photo
 * column straight in the database. A photo that never reaches the disk
 * looks exactly the same to a visitor as one the page forgets to draw.
 *
 * And the public enrolment and inquiry forms are the only place a
 * stranger writes to this system. If one of them silently drops a
 * message, nobody finds out -- there is no error for the parent to
 * report and no record for the office to miss.
 *
 * Everything it writes, it removes again.
 *
 * Usage:  php tests/visitor_and_uploads.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-visitor-uploads/1.0';
$tag  = 'ZZVIS' . date('His');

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

/**
 * @param array<string, string> $post
 * @param array<string, array{name: string, type: string, path: string}> $files
 */
function req(string $url, ?string $sid, string $ua, ?array $post = null, array $files = [], ?string $jar = null): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => $ua,
    ];
    if ($sid !== null) {
        $opts[CURLOPT_COOKIE] = 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en';
    } elseif ($jar !== null) {
        // A visitor's CSRF token belongs to the session the first page
        // started. Without carrying that cookie the POST is a 403, and
        // the test reads a working form as a broken one.
        $opts[CURLOPT_COOKIEJAR]  = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    } else {
        $opts[CURLOPT_COOKIE] = 'lms_lang=en';
    }
    curl_setopt_array($ch, $opts);

    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($files !== []) {
            // Multipart, so the server sees a real upload in $_FILES.
            $body = $post;
            foreach ($files as $field => $f) {
                $body[$field] = new CURLFile($f['path'], $f['type'], $f['name']);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'body' => '', 'error' => $err];
    }
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen), 'error' => null];
}

function token(string $body): string
{
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $body, $m);

    return $m[1] ?? '';
}

/** A real 2x2 PNG, written from bytes: there is no GD on this CLI. */
function testPng(string $path): void
{
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFUlEQVR42mNk'
        . 'YPhfz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC'
    ));
}

// ------------------------------------------------ a photo through the form

echo "A photo, uploaded the way the office uploads one\n";

$admin = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

$sid = 'vis' . bin2hex(random_bytes(9));
$sessionData = [
    'user_id' => (int) $admin['id'], 'user_name' => $admin['full_name'], 'user_role' => 'super_admin',
    'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
    'user_type' => 'user', 'credential_version' => (int) $admin['cv'],
    'last_activity' => time(), 'lang' => 'en',
];
$encoded = '';
foreach ($sessionData as $k => $v) {
    $encoded .= $k . '|' . serialize($v);
}
$sessionDir = session_save_path() ?: sys_get_temp_dir();
file_put_contents(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

$branch = $db->query(
    "SELECT id, name, location, photo, sort_order, banner_size, status, is_public
       FROM institutes WHERE status = 'active' AND is_public = 1 ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($branch === false) {
    echo "  no public branch to upload to; skipping this half\n";
} else {
    $branchId = (int) $branch['id'];
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $tag . '.png';
    testPng($tmp);

    $form = req($base . "/institutes/{$branchId}/edit", $sid, $ua);
    say('the branch Edit form opens', $form['status'] === 200);

    req($base . "/institutes/{$branchId}/edit", $sid, $ua, [
        '_csrf_token' => token($form['body']),
        'name'        => (string) $branch['name'],
        'location'    => (string) $branch['location'],
        'sort_order'  => (string) $branch['sort_order'],
        'banner_size' => (string) $branch['banner_size'],
        'status'      => (string) $branch['status'],
        'is_public'   => '1',
    ], [
        'photo' => ['name' => $tag . '.png', 'type' => 'image/png', 'path' => $tmp],
    ]);

    $stmt = $db->prepare("SELECT photo FROM institutes WHERE id = :i");
    $stmt->execute([':i' => $branchId]);
    $stored = (string) ($stmt->fetchColumn() ?: '');

    say('the upload is recorded against the branch', $stored !== '' && $stored !== (string) $branch['photo'], $stored);

    $onDisk = $root . '/public' . $stored;
    say('the file actually reached the disk', $stored !== '' && is_file($onDisk));

    $page = req($base . '/our-classes', null, $ua);
    say('a visitor sees it on the Classes page', $stored !== '' && str_contains($page['body'], $stored));

    // Put the branch back, and take the uploaded file away with it.
    $db->prepare("UPDATE institutes SET photo = :p WHERE id = :i")
       ->execute([':p' => $branch['photo'], ':i' => $branchId]);
    if ($stored !== '' && is_file($onDisk)) {
        @unlink($onDisk);
    }
    @unlink($tmp);

    $stmt->execute([':i' => $branchId]);
    say('the branch and the uploads folder are back as they were',
        (string) ($stmt->fetchColumn() ?: '') === (string) $branch['photo'] && !is_file($onDisk));
}

// --------------------------------------------- the forms a stranger fills

echo "\nEnrolling a child, as a parent would\n";

$jar = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $tag . '.cookies';

// A real class at a real public branch: the controller re-checks both
// and will not take the posted branch on trust.
$target = $db->query(
    "SELECT c.id AS class_id, c.institute_id
       FROM classes c
       JOIN institutes i ON i.id = c.institute_id
      WHERE c.status = 'active' AND i.status = 'active' AND i.is_public = 1
      ORDER BY c.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($target === false) {
    echo "  no public class to enrol into; skipping this half\n";
} else {
    $page = req($base . '/enroll', null, $ua, null, [], $jar);
    say('the enrolment page opens for a stranger', $page['status'] === 200);
    say('the form is on it', str_contains($page['body'], 'student_name'));

    // The form guards against robots with a honeypot and a three second
    // minimum. A parent trips neither, so neither does this.
    sleep(4);

    $slip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $tag . '_slip.png';
    testPng($slip);

    $sent = req($base . '/enroll', null, $ua, [
        '_csrf_token'      => token($page['body']),
        'started_at'       => (string) (time() - 30),
        'website'          => '',
        'institute_id'     => (string) $target['institute_id'],
        'class_id'         => (string) $target['class_id'],
        'student_name'     => 'ZZ Test Child ' . $tag,
        'date_of_birth'    => '2012-05-04',
        'guardian_name'    => 'ZZ Test Parent ' . $tag,
        'guardian_phone'   => '0771234567',
        'guardian_email'   => 'zz.test@example.com',
        'address'          => 'No 1, Test Lane',
        'scholarship_type' => 'full_payment',
        'amount'           => '1500',
        'paid_on'          => date('Y-m-d'),
        'bank_name'        => 'Test Bank',
        'bank_reference'   => $tag,
    ], [
        'slip' => ['name' => $tag . '_slip.png', 'type' => 'image/png', 'path' => $slip],
    ], $jar);

    say('the form is accepted', in_array($sent['status'], [200, 302], true), 'HTTP ' . $sent['status']);

    $stmt = $db->prepare("SELECT id, slip_path FROM enrollment_requests WHERE bank_reference = :r");
    $stmt->execute([':r' => $tag]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    say('it reaches the office as a pending request', $row !== false, $row ? 'request #' . $row['id'] : 'nothing was written');

    if ($row !== false) {
        // Slips live outside the web root on purpose -- a bank slip
        // is not something a stranger should be able to guess a URL
        // for -- so they are under storage/, not public/.
        $slipOnDisk = $root . '/storage/uploads/attachments/' . ltrim((string) $row['slip_path'], '/');
        say('the deposit slip was stored with it', is_file($slipOnDisk), (string) $row['slip_path']);
        say('and it is out of the public folder', !is_file($root . '/public/' . ltrim((string) $row['slip_path'], '/')));

        $queue = req($base . '/enrollment-requests', $sid, $ua);
        say('the office sees it in the queue', str_contains($queue['body'], 'ZZ Test Child'));

        if (is_file($slipOnDisk)) {
            @unlink($slipOnDisk);
        }
        // The request raised a notification for the office; deleting
        // the request alone left that behind, pointing at nothing,
        // with a ZZ name in it -- a row the office would see in their
        // bell.
        $db->prepare(
            "DELETE FROM notifications WHERE related_entity_type = 'enrollment_request' AND related_entity_id = :i"
        )->execute([':i' => (int) $row['id']]);
        $db->prepare("DELETE FROM enrollment_requests WHERE id = :i")->execute([':i' => (int) $row['id']]);
    }

    @unlink($slip);
    @unlink($jar);

    $left = (int) $db->query("SELECT COUNT(*) FROM enrollment_requests WHERE bank_reference = '{$tag}'")->fetchColumn();
    say('the test removed what it sent', $left === 0);
}

@unlink(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);

printf("\n%d checks, %d failed.\n", $n, $fail);

exit($fail > 0 ? 1 : 0);
