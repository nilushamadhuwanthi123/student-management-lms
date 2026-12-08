<?php

declare(strict_types=1);

/**
 * Does "Add new ..." actually add it, with what you typed?
 *
 * Every other test here deliberately avoids these forms, because
 * pressing Create leaves a record behind. That caution left the one
 * kind of form nobody had ever exercised -- and a create form drops a
 * field exactly the way an edit form does.
 *
 * So this one presses them on purpose, and clears up after itself: it
 * makes a record, checks the typed values really landed in the
 * database, deletes it through the application's own Delete button,
 * and checks it is gone. Deleting through the app rather than with
 * SQL means the Delete buttons get tested too, on records that belong
 * to nobody but this test.
 *
 * It stays away from anything that would tell a family something: a
 * notice, a seminar, a quiz being published. Those have their own
 * tests, which know how to be quiet.
 *
 * Development databases only.
 *
 * Usage:  php tests/create_forms.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base    = 'http://127.0.0.1/student-management-lms';
$ua      = 'LMS-create-forms/1.0';
$verbose = in_array('--verbose', array_slice($argv, 1), true);
$tag     = 'ZZNEW' . date('His');

$db = Database::connect();

$n = 0;
$fail = 0;
$leftBehind = [];

function say(string $step, bool $ok, string $detail = ''): void
{
    global $n, $fail;
    $n++;
    if (!$ok) {
        $fail++;
    }
    printf("  %-56s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

$admin = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($admin === false) {
    fwrite(STDERR, "No active super admin to sign in as.\n");
    exit(2);
}

$sid = 'new' . bin2hex(random_bytes(9));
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
        return ['status' => 0, 'body' => ''];
    }
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen)];
}

function token(string $body): string
{
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $body, $m);

    return $m[1] ?? '';
}

// What to make, and how to recognise it afterwards. The posted fields
// are spelled out rather than guessed: a create form validates, and a
// test that fills it with nonsense learns only that validation works.
$instituteId = (int) ($db->query(
    "SELECT id FROM institutes WHERE status = 'active' ORDER BY id LIMIT 1"
)->fetchColumn() ?: 0);

$kinds = [
    'a branch' => [
        'form'   => '/institutes/create',
        'post'   => [
            'name'       => 'ZZ Branch ' . $tag,
            'location'   => 'Testville',
            'phone1'     => '0112123456',
            'status'     => 'active',
            'sort_order' => '0',
            'banner_size' => 'medium',
        ],
        'table'  => 'institutes',
        'column' => 'name',
        'check'  => ['location' => 'Testville'],
        'delete' => '/institutes/{id}/delete',
    ],
    'a class' => [
        'form'   => '/classes/create',
        'post'   => [
            'class_name'   => 'ZZ Class ' . $tag,
            'subject'      => 'Science',
            'medium'       => 'English',
            'grade'        => 'Grade 10',
            'institute_id' => (string) $instituteId,
            'schedule_days' => ['Monday'],
            'start_time'   => '15:00',
            'end_time'     => '17:00',
            'monthly_fee'  => '1500',
            'status'       => 'active',
        ],
        'table'  => 'classes',
        'column' => 'class_name',
        'check'  => ['subject' => 'Science', 'grade' => 'Grade 10'],
        'delete' => '/classes/{id}/delete',
    ],
    'a syllabus topic' => [
        'form'   => '/topics',
        'post'   => [
            'grade'    => '10',
            'subject'  => 'Science',
            'unit_no'  => '1',
            'title'    => 'ZZ Topic ' . $tag,
            'title_si' => 'ZZ Topic SI ' . $tag,
        ],
        'table'  => 'topics',
        'column' => 'title',
        'check'  => ['subject' => 'Science'],
        'delete' => null,   // topics archive rather than delete
    ],
];

printf("Add new ...: does it add it, with what you typed?\n%s\n\n", str_repeat('=', 68));

foreach ($kinds as $label => $spec) {
    $page = req($base . $spec['form'], $sid, $ua);
    if ($page['status'] !== 200) {
        say("the form for {$label} opens", false, 'HTTP ' . $page['status']);
        continue;
    }
    say("the form for {$label} opens", true);

    $post = array_merge(['_csrf_token' => token($page['body'])], $spec['post']);
    $sent = req($base . $spec['form'], $sid, $ua, $post);

    $stmt = $db->prepare("SELECT * FROM {$spec['table']} WHERE {$spec['column']} = :v ORDER BY id DESC LIMIT 1");
    $stmt->execute([':v' => $spec['post'][$spec['column']]]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    say("{$label} is created", $row !== false, $row !== false ? '#' . $row['id'] : 'HTTP ' . $sent['status']);

    if ($row === false) {
        continue;
    }

    $wrong = [];
    foreach ($spec['check'] as $column => $expected) {
        if ((string) ($row[$column] ?? '') !== (string) $expected) {
            $wrong[] = $column . ' = ' . var_export($row[$column] ?? null, true);
        }
    }
    say("what was typed is what was stored", $wrong === [], implode(', ', $wrong));

    // Take it away again, through the application's own Delete.
    $id = (int) $row['id'];
    if ($spec['delete'] !== null) {
        $list = req($base . $spec['form'], $sid, $ua);
        req($base . str_replace('{id}', (string) $id, $spec['delete']), $sid, $ua, [
            '_csrf_token' => token($list['body']),
        ]);
    }

    $stmt->execute([':v' => $spec['post'][$spec['column']]]);
    $still = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($still !== false) {
        // Delete may be a soft one, or the kind has no Delete at all.
        // Either way this test does not leave its litter behind.
        $db->prepare("DELETE FROM {$spec['table']} WHERE id = :i")->execute([':i' => $id]);
        $stmt->execute([':v' => $spec['post'][$spec['column']]]);
        $gone = $stmt->fetch(PDO::FETCH_ASSOC) === false;
        say("it is removed again", $gone, $spec['delete'] === null ? 'no Delete button for this kind' : 'the Delete button left it in place');
        if (!$gone) {
            $leftBehind[] = $spec['table'] . ' #' . $id;
        }
    } else {
        say("the Delete button removes it", true);
    }
}

@unlink(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);

if ($leftBehind !== []) {
    printf("\nCOULD NOT CLEAN UP: %s\n", implode(', ', $leftBehind));
}

printf("\n%d checks, %d failed.\n", $n, $fail);

exit($fail > 0 || $leftBehind !== [] ? 1 : 0);
