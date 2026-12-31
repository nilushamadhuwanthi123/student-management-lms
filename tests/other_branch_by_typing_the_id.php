<?php
/**
 * Can someone open another branch's records by typing the number?
 *
 * The menus are scoped -- a coordinator at Sepala never sees a link
 * to a Sarasavi student. But a menu is not a lock. The question a
 * tester asks is what happens when the link is not used at all and
 * the id is typed straight into the address bar, or kept from an
 * older page, or guessed by counting upwards.
 *
 * So for each role that is tied to a branch, this takes a record
 * that belongs to a different branch and asks for its page. A page
 * that opens and shows the record is a fault: branch scoping that
 * only hides links is not scoping.
 *
 * Nothing is written. It signs in by forging a session rather than
 * reading anyone's password. Development databases only.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$pass = 0;
$fail = 0;

function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

function sessionFor(PDO $db, int $userId): ?string
{
    $q = $db->prepare(
        "SELECT id, full_name, role, COALESCE(credential_version,1) cv
           FROM users WHERE id = :i AND status = 'active'"
    );
    $q->execute([':i' => $userId]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if ($u === false) { return null; }

    $sid = 'ob' . bin2hex(random_bytes(9));
    $data = [
        'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => $u['role'],
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'user', 'credential_version' => (int) $u['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $enc = '';
    foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $enc);

    return $sid;
}

function get(string $url, string $sid): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 40, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['code' => $code, 'body' => substr($raw, $hlen)];
}

/** Did the page actually hand the record over? */
function showed(array $res, string $needle): bool
{
    if ($res['code'] >= 300) { return false; }        // refused or sent away
    if ($needle === '') { return false; }

    return str_contains($res['body'], $needle);
}

echo "Another branch's records, asked for by number\n";
echo str_repeat('=', 72) . "\n";

// Two branches with their own people and records.
$branches = $db->query(
    "SELECT i.id, i.name FROM institutes i
      WHERE EXISTS (SELECT 1 FROM classes c WHERE c.institute_id = i.id)
      ORDER BY i.id"
)->fetchAll(PDO::FETCH_ASSOC);

if (count($branches) < 2) {
    fwrite(STDERR, "Need two branches with classes to compare.\n");
    exit(2);
}

// A member of staff tied to one branch, and a record from another.
$staff = $db->query(
    "SELECT ui.user_id, ui.institute_id, u.role, u.full_name
       FROM user_institutes ui
       JOIN users u ON u.id = ui.user_id
      WHERE u.status = 'active' AND u.role IN ('coordinator','staff','admin')
      GROUP BY ui.user_id, ui.institute_id, u.role, u.full_name
      ORDER BY ui.institute_id, ui.user_id"
)->fetchAll(PDO::FETCH_ASSOC);

$tested = 0;

foreach ($staff as $person) {
    $mine = (int) $person['institute_id'];

    // Something that belongs to a branch this person is not in.
    $otherClass = $db->prepare(
        "SELECT c.id, c.class_name, c.institute_id
           FROM classes c
          WHERE c.institute_id <> :mine
            AND c.institute_id NOT IN (SELECT institute_id FROM user_institutes WHERE user_id = :u)
          ORDER BY c.id LIMIT 1"
    );
    $otherClass->execute([':mine' => $mine, ':u' => (int) $person['user_id']]);
    $otherClass = $otherClass->fetch(PDO::FETCH_ASSOC);
    if ($otherClass === false) { continue; }

    $otherStudent = $db->prepare(
        "SELECT s.id, s.full_name, s.student_id_display
           FROM students s
           JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
          WHERE e.class_id = :c
          ORDER BY s.id LIMIT 1"
    );
    $otherStudent->execute([':c' => (int) $otherClass['id']]);
    $otherStudent = $otherStudent->fetch(PDO::FETCH_ASSOC);

    $sid = sessionFor($db, (int) $person['user_id']);
    if ($sid === null) { continue; }
    $tested++;

    printf("\n%s (%s) at branch %d, reaching into branch %d\n",
        $person['full_name'], $person['role'], $mine, (int) $otherClass['institute_id']);

    // The class page.
    $r = get($BASE . '/classes/' . (int) $otherClass['id'] . '/edit', $sid);
    ok('a class from the other branch is refused',
       !showed($r, (string) $otherClass['class_name']),
       'HTTP ' . $r['code']);

    // The child's page, and the child's name on it.
    if ($otherStudent !== false) {
        $r = get($BASE . '/students/' . (int) $otherStudent['id'], $sid);
        ok("a child from the other branch is refused",
           !showed($r, (string) $otherStudent['full_name']),
           'HTTP ' . $r['code']);

        $r = get($BASE . '/students/' . (int) $otherStudent['id'] . '/edit', $sid);
        ok('and cannot be opened for editing',
           !showed($r, (string) $otherStudent['full_name']),
           'HTTP ' . $r['code']);

        // The register for that class, on a date.
        $r = get($BASE . '/attendance/register?class_id=' . (int) $otherClass['id'] . '&date=' . date('Y-m-d'), $sid);
        ok('their register cannot be opened',
           !showed($r, (string) $otherStudent['full_name']),
           'HTTP ' . $r['code']);
    }

    // The branch itself.
    $r = get($BASE . '/institutes/' . (int) $otherClass['institute_id'] . '/edit', $sid);
    $otherName = '';
    foreach ($branches as $b) {
        if ((int) $b['id'] === (int) $otherClass['institute_id']) { $otherName = (string) $b['name']; }
    }
    ok('the other branch itself cannot be edited',
       !showed($r, $otherName) || in_array($person['role'], ['admin'], true),
       'HTTP ' . $r['code'] . ($person['role'] === 'admin' ? ' (admin, allowed by design)' : ''));

    $dir = session_save_path() ?: sys_get_temp_dir();
    @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);

    if ($tested >= 4) { break; }   // four people is enough to show the pattern
}

if ($tested === 0) {
    fwrite(STDERR, "No branch-tied staff to test with.\n");
    exit(2);
}

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d people checked, %d checks, %d failed.\n", $tested, $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
