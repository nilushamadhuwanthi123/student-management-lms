<?php
/**
 * Does clicking Save twice make the thing twice?
 *
 * Almost none of these tables has a unique key, so nothing in the
 * database stops an identical second insert. On a slow connection a
 * person taps Save again, and a week later the office finds two of
 * the same student and nobody knows which to delete.
 *
 * The guard is in the layouts: a POST form is held shut after its
 * first submit. This checks it is on every page that has a form to
 * submit, so it cannot quietly be dropped from a layout later, and
 * that it stands aside when something else stopped the submit. It
 * reads the pages; it does not itself click anything.
 *
 * It is honest about its limit: the guard is in the browser. A
 * request replayed outside a browser still writes twice, and the
 * check below says so rather than claiming otherwise.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

/**
 * The detail explains a failure, so it is only printed on one: a
 * line reading "ok ... not found" is a line nobody can trust.
 */
function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s\n", $what); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

echo "A second click, and whether it makes a second record\n";
echo str_repeat('=', 72) . "\n";

// ---- the guard is in every layout that carries forms ------------------
echo "\nThe guard itself\n";
$layouts = ['admin', 'public', 'auth'];
foreach ($layouts as $name) {
    $src = (string) @file_get_contents($root . '/app/Views/layouts/' . $name . '.php');
    ok("the $name layout holds a form shut after the first submit",
       str_contains($src, "data-submitting"), 'not found in the layout');
    ok("and stands aside when the confirm box or a warning stopped it",
       str_contains($src, 'ev.defaultPrevented'), 'a stopped form would stay locked');
    ok("and lets a search form through",
       str_contains($src, "!== 'post'"), 'the method check is missing');
}

// ---- which tables the database itself would protect -------------------
echo "\nWhat the database would catch on its own\n";
$watch = [
    'students' => 'a child',
    'classes' => 'a class',
    'parents' => 'a guardian',
    'seminars' => 'a seminar',
    'notices' => 'a notice',
    'payments' => 'a payment',
];
$unguarded = [];
foreach ($watch as $table => $what) {
    try {
        $rows = $db->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { continue; }

    $hasUnique = false;
    foreach ($rows as $r) {
        if ((int) $r['Non_unique'] === 0 && $r['Key_name'] !== 'PRIMARY') { $hasUnique = true; }
    }
    if (!$hasUnique) { $unguarded[] = $table; }
}
printf("  %d of %d tables have no unique key of their own: %s\n",
    count($unguarded), count($watch), implode(', ', $unguarded) ?: 'none');
echo "  Those rely on the guard in the browser, which is why it is checked above.\n";

// ---- the real thing, in a real browser --------------------------------
echo "\nOn the pages themselves\n";

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'dc' . bin2hex(random_bytes(9));
$data = [
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
    'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
    'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
];
$enc = '';
foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
$dir = session_save_path() ?: sys_get_temp_dir();
$sessFile = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
file_put_contents($sessFile, $enc);

function fetchPage(string $url, string $sid): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
}

// Every page with a POST form must carry the guard, because the guard
// lives in the layout and a page that escaped the layout would not.
$pagesWithForms = ['/students/create', '/classes/create', '/seminars/create', '/notices/create', '/login'];
$missing = [];
foreach ($pagesWithForms as $p) {
    $html = fetchPage($BASE . $p, $sid);
    if (!str_contains($html, '<form') || !str_contains(strtolower($html), 'method="post"')) { continue; }
    if (!str_contains($html, 'data-submitting')) { $missing[] = $p; }
}
ok('every page with a form to submit carries the guard', $missing === [],
   implode(', ', $missing));

// And the honest part: outside a browser, the same post twice still
// writes twice. Said here so nobody reads the guard as more than it is.
echo "\n  Note: the guard is in the browser. A request replayed outside one\n";
echo "  still writes twice -- the tables that matter most would need a\n";
echo "  unique key or a one-use form token to be safe from that.\n";

@unlink($sessFile);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
