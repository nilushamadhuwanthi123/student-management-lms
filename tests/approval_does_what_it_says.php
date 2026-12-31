<?php

declare(strict_types=1);

/**
 * When everybody has approved, does it happen?
 *
 * A coordinator asks for a student to be deactivated; an admin and the
 * super admin both agree. The request was filed as "completed" and the
 * student stayed active, because nothing ever acted on it. The pop-ups for
 * Deactivate, Delete and Reject were also invisible, so for most people it
 * never got that far.
 *
 * Presses the real addresses as the real approvers, on students it makes
 * itself and removes afterwards. Signs in by forging a session; no password
 * is read or changed. Development databases only.
 *
 * Run:  php tests/approval_does_what_it_says.php
 */

require __DIR__ . '/_crawl_boot.php';

$db = crawl_db();
$BASE = crawl_base_url();
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $detail === '' ? '' : '   -- ' . $detail);
};
$one = static function (string $sql, array $p = []) use ($db): mixed {
    $q = $db->prepare($sql);
    $q->execute($p);

    return $q->fetchColumn();
};

$sids = [];
$signIn = static function (int $userId) use ($db, &$sids): string {
    if (isset($sids[$userId])) { return $sids[$userId]; }
    $q = $db->prepare("SELECT id, full_name, role, COALESCE(credential_version,1) cv FROM users WHERE id = :i");
    $q->execute([':i' => $userId]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    $sid = 'ap' . bin2hex(random_bytes(9));
    $enc = '';
    foreach ([
        'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => $u['role'],
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null, 'user_type' => 'user',
        'credential_version' => (int) $u['cv'], 'last_activity' => time(), 'lang' => 'en',
    ] as $k => $v) { $enc .= $k . '|' . serialize($v); }
    file_put_contents(rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $enc);

    return $sids[$userId] = $sid;
};
$http = static function (string $url, string $sid, ?array $post = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 40,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    if ($post !== null) { curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]); }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
};
$press = static function (string $path, int $userId, array $fields = []) use ($http, $signIn, $BASE): array {
    $sid = $signIn($userId);
    $page = $http($BASE . '/workflows', $sid);
    preg_match('/name="_csrf_token" value="([^"]+)"/', $page['body'], $m);

    return $http($BASE . $path, $sid, $fields + ['_csrf_token' => $m[1] ?? '']);
};

echo "When everybody has approved, does it happen?\n" . str_repeat('=', 60) . "\n";

$coord = (int) $one("SELECT u.id FROM users u JOIN institutes i ON i.coordinator_id = u.id
                      WHERE u.role = 'coordinator' AND u.status = 'active'
                        AND EXISTS (SELECT 1 FROM classes c WHERE c.institute_id = i.id AND c.status = 'active') ORDER BY u.id LIMIT 1");
$class = (int) $one("SELECT c.id FROM classes c JOIN institutes i ON i.id = c.institute_id WHERE i.coordinator_id = :c AND c.status = 'active' LIMIT 1", [':c' => $coord]);
if ($coord === 0 || $class === 0) {
    echo "  Needs an active coordinator with a branch that has a class.\n";
    exit(2);
}

$made = [];
$flows = [];
$since = (string) $one('SELECT NOW()');
$newStudent = static function (string $tag) use ($db, $class, &$made): int {
    $db->prepare("INSERT INTO students (student_id_display, full_name, password_hash, status, created_at) VALUES (:d, :n, 'x', 'active', NOW())")
       ->execute([':d' => 'ZZAP' . random_int(100000, 999999), ':n' => "ZZ O'Test " . $tag]);
    $id = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status) VALUES (:s, :c, 'full_payment', 'active')")
       ->execute([':s' => $id, ':c' => $class]);

    return $made[] = $id;
};

try {
    foreach (['deactivation' => 'deactivate', 'deletion' => 'delete'] as $type => $verb) {
        echo "\n{$type}\n";
        $sid = $newStudent($type);
        $press("/students/{$sid}/{$verb}", $coord, ['reason' => 'automatic test']);
        $wf = (int) $one("SELECT id FROM workflows WHERE entity_id = :s AND type = :t AND status = 'pending'", [':s' => $sid, ':t' => $type]);
        $ok('the coordinator can ask', $wf > 0);
        if ($wf === 0) { continue; }
        $flows[] = $wf;
        $ok('nothing happens before anyone agrees', $one('SELECT status FROM students WHERE id = :s', [':s' => $sid]) === 'active');

        for ($turn = 0; $turn < 5 && $one('SELECT status FROM workflows WHERE id = :w', [':w' => $wf]) === 'pending'; $turn++) {
            $who = (int) $one("SELECT approver_id FROM workflow_steps WHERE workflow_id = :w AND action = 'pending' ORDER BY step_number LIMIT 1", [':w' => $wf]);
            $page = $http($BASE . '/workflows', $signIn($who));
            $ok('whoever it waits for is shown it', str_contains($page['body'], "/workflows/{$wf}/approve"), 'user ' . $who);
            $ok('the name with an apostrophe does not break the Reject button', !preg_match('/openRejectModal\(\d+, \'/', $page['body']));
            $press("/workflows/{$wf}/approve", $who);
        }
        $ok('everyone has approved', $one('SELECT status FROM workflows WHERE id = :w', [':w' => $wf]) === 'completed');
        $now = $one('SELECT status FROM students WHERE id = :s', [':s' => $sid]);
        $ok($type === 'deletion' ? 'the student is gone' : 'the student is deactivated', $type === 'deletion' ? $now === false : $now === 'deactivated', var_export($now, true));
        $ok('the coordinator is told', (int) $one("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'user' AND recipient_id = :c AND related_entity_type = 'workflow' AND related_entity_id = :w", [':c' => $coord, ':w' => $wf]) > 0);
    }

    echo "\nsaying no\n";
    $sid = $newStudent('reject');
    $press("/students/{$sid}/deactivate", $coord, ['reason' => 'automatic test']);
    $wf = (int) $one("SELECT id FROM workflows WHERE entity_id = :s AND status = 'pending'", [':s' => $sid]);
    $flows[] = $wf;
    $who = (int) $one("SELECT approver_id FROM workflow_steps WHERE workflow_id = :w ORDER BY step_number LIMIT 1", [':w' => $wf]);
    $press("/workflows/{$wf}/reject", $who, ['reason' => 'no']);
    $ok('rejected', $one('SELECT status FROM workflows WHERE id = :w', [':w' => $wf]) === 'rejected');
    $ok('and the student stays', $one('SELECT status FROM students WHERE id = :s', [':s' => $sid]) === 'active');

    echo "\nthe pop-ups\n";
    $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/style.css');
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/app.js');
    preg_match("/openModal = .*?classList\.add\('([\w-]+)'\)/s", $js, $m);
    $ok('the class openModal() adds is the one that makes it visible', isset($m[1]) && preg_match('/\.modal-backdrop\.' . preg_quote($m[1], '/') . '\b[^{]*\{[^}]*visibility:\s*visible/', $css) === 1, $m[1] ?? 'not found');
    $own = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/app/Views', FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_contains((string) file_get_contents($f->getPathname()), 'function openModal(')) { $own[] = $f->getFilename(); }
    }
    $ok('no page replaces openModal() with its own', $own === [], implode(', ', $own));
} finally {
    foreach (array_filter($flows) as $w) {
        $db->prepare('DELETE FROM workflow_steps WHERE workflow_id = :w')->execute([':w' => $w]);
        $db->prepare("DELETE FROM notifications WHERE related_entity_type = 'workflow' AND related_entity_id = :w")->execute([':w' => $w]);
        $db->prepare("DELETE FROM audit_log WHERE entity_type = 'workflow' AND entity_id = :w")->execute([':w' => $w]);
        $db->prepare('DELETE FROM workflows WHERE id = :w')->execute([':w' => $w]);
    }
    foreach ($made as $s) {
        $db->prepare("DELETE FROM audit_log WHERE entity_type = 'student' AND entity_id = :s AND created_at >= :t")->execute([':s' => $s, ':t' => $since]);
        $db->prepare('DELETE FROM enrollments WHERE student_id = :s')->execute([':s' => $s]);
        $db->prepare('DELETE FROM students WHERE id = :s')->execute([':s' => $s]);
    }
    foreach ($sids as $x) { @unlink(rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $x); }
}

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
