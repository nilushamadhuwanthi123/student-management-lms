<?php

declare(strict_types=1);

/**
 * What was posted can be put right: a notice, a quiz, homework, a
 * recording, class material. A material kept as a draft can be published.
 *
 * Makes its own rows and takes them away. Run:  php tests/edit_after_posting.php
 */

require_once __DIR__ . '/_crawl_boot.php';

$db = crawl_db();
$base = crawl_base_url();
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $more = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $more === '' ? '' : '   -- ' . $more);
};

$u = $db->query("SELECT id, full_name, COALESCE(credential_version,1) cv FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$class = (int) $db->query("SELECT id FROM classes WHERE status='active' ORDER BY id LIMIT 1")->fetchColumn();
if ($u === false || $class === 0) { fwrite(STDERR, "Needs a super admin and a class.\n"); exit(2); }

$sid = 'ed' . bin2hex(random_bytes(9));
$enc = '';
foreach ([
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin', 'user_status' => 'active',
    'user_institute_id' => null, 'user_display_id' => null, 'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
] as $k => $v) { $enc .= $k . '|' . serialize($v); }
$sess = rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
file_put_contents($sess, $enc);

$send = static function (string $path, ?array $post = null) use ($base, $sid): string {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en']);
    if ($post !== null) { curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]); }
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};
preg_match('/name="_csrf_token" value="([^"]+)"/', $send('/notices/create'), $m);
$token = $m[1] ?? '';
$one = static fn (string $q) => $db->query($q)->fetchColumn();
$by = (int) $u['id'];
$made = [];

try {
    // The notice has gone out already, so nobody may hear of it again.
    $db->exec("INSERT INTO notices (title, body, audience, class_id, for_students, for_parents, for_staff, status, notified_at, created_by) VALUES ('ZZED', 'x', 'class', $class, 0, 0, 1, 'published', NOW(), $by)");
    $made['notices'] = $id = (int) $db->lastInsertId();
    $told = (int) $one('SELECT COUNT(*) FROM notifications');
    $send("/notices/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 2', 'body' => 'y']);
    $ok('a notice is put right, and nobody is told again', $one("SELECT CONCAT(title, body) FROM notices WHERE id = $id") === 'ZZED 2y' && (int) $one('SELECT COUNT(*) FROM notifications') === $told);

    $db->exec("INSERT INTO quizzes (class_id, title, opens_at, closes_at, total_marks, max_attempts, shuffle_questions, show_answers_after, month_year, quiz_status, created_by) VALUES ($class, 'ZZED', '2031-01-01 08:00:00', '2031-01-02 08:00:00', 0, 1, 0, 1, '2031-01-01', 'draft', $by)");
    $made['quizzes'] = $id = (int) $db->lastInsertId();
    $form = ['_csrf_token' => $token, 'title' => 'ZZED 2', 'opens_at' => '2031-01-01T08:00', 'closes_at' => '2031-01-09T09:30', 'max_attempts' => 2, 'month_year' => '2031-02'];
    $send("/classes/$class/quizzes/$id/update", $form);
    $ok('a quiz gets another closing time', $one("SELECT CONCAT_WS(' ', title, closes_at, max_attempts, month_year, quiz_status) FROM quizzes WHERE id = $id") === 'ZZED 2 2031-01-09 09:30:00 2 2031-02-01 draft');
    $send("/classes/$class/quizzes/$id/update", ['closes_at' => '2030-01-01T00:00'] + $form);
    $ok('but not one before it opens', $one("SELECT closes_at FROM quizzes WHERE id = $id") === '2031-01-09 09:30:00');

    $db->exec("INSERT INTO assignments (class_id, title, due_at, total_marks, allow_file, status, created_by) VALUES ($class, 'ZZED', '2031-01-02 08:00:00', 10, 1, 'draft', $by)");
    $made['assignments'] = $id = (int) $db->lastInsertId();
    $send("/classes/$class/assignments/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 2', 'due_at' => '2031-01-05T18:00', 'total_marks' => 25]);
    $ok('homework gets another due date', $one("SELECT CONCAT_WS(' ', title, due_at, total_marks, allow_file) FROM assignments WHERE id = $id") === 'ZZED 2 2031-01-05 18:00:00 25.00 0');

    $db->exec("INSERT INTO recordings (class_id, title, video_url, month_year, status, created_by) VALUES ($class, 'ZZED', 'https://example.invalid/a', '2031-01-01', 'draft', $by)");
    $made['recordings'] = $id = (int) $db->lastInsertId();
    $send("/classes/$class/recordings/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 2', 'video_url' => 'https://example.invalid/b', 'month_year' => '2031-03']);
    $ok('a recording gets another link', $one("SELECT CONCAT_WS(' ', title, video_url, month_year) FROM recordings WHERE id = $id") === 'ZZED 2 https://example.invalid/b 2031-03-01');
    $send("/classes/$class/recordings/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 3', 'video_url' => 'javascript:alert(1)', 'month_year' => '2031-03']);
    $ok('but only a web address', $one("SELECT title FROM recordings WHERE id = $id") === 'ZZED 2');

    $db->exec("INSERT INTO class_materials (class_id, title, material_type, external_url, month_year, sort_order, status, uploaded_by) VALUES ($class, 'ZZED', 'link', 'https://example.invalid/a', '2031-01-01', 0, 'draft', $by)");
    $made['class_materials'] = $id = (int) $db->lastInsertId();
    $send("/classes/$class/materials/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 2', 'external_url' => 'https://example.invalid/b', 'month_year' => 'March']);
    $ok('a month that is not one changes nothing', $one("SELECT title FROM class_materials WHERE id = $id") === 'ZZED');
    $send("/classes/$class/materials/$id/update", ['_csrf_token' => $token, 'title' => 'ZZED 2', 'external_url' => 'https://example.invalid/b', 'month_year' => '2031-04']);
    $ok('material is put right and stays a draft', $one("SELECT CONCAT_WS(' ', title, external_url, month_year, status) FROM class_materials WHERE id = $id") === 'ZZED 2 https://example.invalid/b 2031-04-01 draft');
} finally {
    foreach ($made as $table => $id) { $db->exec("DELETE FROM $table WHERE id = $id"); }
    $db->exec("DELETE FROM audit_log WHERE action IN ('update_notice', 'update_assignment') AND entity_id IN (" . ((int) ($made['notices'] ?? 0)) . ',' . ((int) ($made['assignments'] ?? 0)) . ')');
    @unlink($sess);
}

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
