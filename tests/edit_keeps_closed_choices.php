<?php

declare(strict_types=1);

/**
 * A branch, class, teacher or staff member that is no longer active is still
 * what a record says. The edit form has to go on showing it, ticked: left out
 * of the list, the browser picks another and changing the fee of a class moved
 * it to another branch.
 *
 * And a class everybody has left keeps its fees: it can be made inactive, not
 * deleted, because deleting it took the children's records with it.
 *
 * Makes its own rows and takes them away. Run:  php tests/edit_keeps_closed_choices.php
 */

require_once __DIR__ . '/_crawl_boot.php';

$db = crawl_db();
$base = crawl_base_url();
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};

$u = $db->query("SELECT id, full_name, COALESCE(credential_version,1) cv FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "Needs a super admin.\n"); exit(2); }

$sid = 'kc' . bin2hex(random_bytes(9));
$enc = '';
foreach ([
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin', 'user_status' => 'active',
    'user_institute_id' => null, 'user_display_id' => null, 'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
] as $k => $v) { $enc .= $k . '|' . serialize($v); }
$sess = rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
file_put_contents($sess, $enc);

$get = static function (string $path) use ($base, $sid): string {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en']);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};
$chosen = static function (string $html, string $name, int $id): bool {
    return preg_match('/<select[^>]*name="' . $name . '".*?<\/select>/s', $html, $m) === 1
        && preg_match('/<option value="' . $id . '"\s*selected/', $m[0]) === 1;
};
$made = [];
$add = static function (string $table, string $sql) use ($db, &$made): int {
    $db->exec($sql);
    $id = (int) $db->lastInsertId();
    array_unshift($made, [$table, $id]);

    return $id;
};
$press = static function (string $path) use ($base, $sid, $get): string {
    preg_match('/name="_csrf_token" value="([^"]+)"/', $get('/classes/create'), $m);
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POSTFIELDS => http_build_query(['_csrf_token' => $m[1] ?? '']),
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en']);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};
$tag = 'ZZ' . substr((string) time(), -7);

try {
    $branch  = $add('institutes', "INSERT INTO institutes (name, status) VALUES ('{$tag} branch', 'inactive')");
    $teacher = $add('users', "INSERT INTO users (user_id_display, role, full_name, password_hash, status) VALUES ('{$tag}T', 'teacher', '{$tag} teacher', 'x', 'inactive')");
    $staff   = $add('users', "INSERT INTO users (user_id_display, role, full_name, password_hash, status) VALUES ('{$tag}S', 'staff', '{$tag} staff', 'x', 'inactive')");
    $class   = $add('classes', "INSERT INTO classes (class_name, subject, institute_id, teacher_id, staff_id, status) VALUES ('{$tag} class', 'Science', $branch, $teacher, $staff, 'inactive')");
    $album   = $add('event_albums', "INSERT INTO event_albums (title, institute_id, is_published) VALUES ('{$tag} album', $branch, 0)");
    $seminar = $add('seminars', "INSERT INTO seminars (title, event_date, target_scope, class_id, status, created_by) VALUES ('{$tag} seminar', '2031-01-01', 'class', $class, 'draft', " . (int) $u['id'] . ')');
    $db->exec("INSERT INTO user_institutes (user_id, institute_id) VALUES ($staff, $branch)");
    $db->exec("INSERT INTO user_classes (user_id, class_id) VALUES ($staff, $class)");

    $page = $get("/classes/$class/edit");
    $ok('a class keeps its closed branch', $chosen($page, 'institute_id', $branch));
    $ok('and its teacher who has left', $chosen($page, 'teacher_id', $teacher));
    $ok('and its staff member who has left', $chosen($page, 'staff_id', $staff));
    $ok('an album keeps its closed branch', $chosen($get("/event-albums/$album/edit"), 'institute_id', $branch));
    $ok('a draft seminar keeps its closed class', $chosen($get("/seminars/$seminar/edit"), 'class_id', $class));
    $page = $get("/users/$staff/edit");
    $ok('a person keeps a closed branch', preg_match('/name="branches\[\]" value="' . $branch . '"\s*checked/', $page) === 1);
    $ok('and a closed class', preg_match('/name="classes\[\]" value="' . $class . '"\s*checked/', $page) === 1);
    $ok('a new class is not offered any of them', !str_contains($get('/classes/create'), $tag));

    $child  = $add('students', "INSERT INTO students (student_id_display, full_name, password_hash, status) VALUES ('{$tag}C', '{$tag} child', 'x', 'active')");
    $enrol  = $add('enrollments', "INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status, enrolled_at, updated_at) VALUES ($child, $class, 'full_payment', 'inactive', NOW(), NOW())");
    $fee    = $add('payments', "INSERT INTO payments (enrollment_id, student_id, class_id, month_year, amount_due, amount_paid, scholarship_type, payment_status) VALUES ($enrol, $child, $class, '2031-01-01', 1000, 1000, 'full_payment', 'paid')");
    $page = $press("/classes/$class/delete");
    $there = static fn (string $t, int $id): bool => (int) $db->query("SELECT COUNT(*) FROM $t WHERE id = $id")->fetchColumn() === 1;
    $ok('a class with fees in it is not deleted, though everybody has left', $there('classes', $class) && $there('payments', $fee) && str_contains($page, 'cannot be deleted'));
    $empty = $add('classes', "INSERT INTO classes (class_name, subject, institute_id, status) VALUES ('{$tag} empty', 'Science', $branch, 'active')");
    $press("/classes/$empty/delete");
    $ok('one made by mistake still is', !$there('classes', $empty));
} finally {
    $db->exec("DELETE FROM audit_log WHERE action = 'delete_class' AND entity_id = " . (int) ($empty ?? 0));
    if (isset($staff)) {
        $db->exec("DELETE FROM user_institutes WHERE user_id = $staff");
        $db->exec("DELETE FROM user_classes WHERE user_id = $staff");
    }
    foreach ($made as [$table, $id]) { $db->exec("DELETE FROM $table WHERE id = $id"); }
    @unlink($sess);
}

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
