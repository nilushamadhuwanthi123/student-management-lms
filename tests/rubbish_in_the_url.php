<?php
/**
 * What the pages do when the address bar has rubbish in it.
 *
 * Every page here is reached with sensible values by the rest of the
 * suite. Nobody has tried the other half: page=-1, id=abc, a date of
 * 9999-99-99, a sort column that is really a fragment of SQL, an id
 * of 0, a 400-character search. A tester types those in the first
 * five minutes; the office types them by accident when a link is
 * half-copied or a back button replays an old URL.
 *
 * What counts as passing: the page answers (a 200, or an honest 404
 * or redirect) and the server log stays quiet. A 500, a PHP warning
 * or a database error in the log is a fault -- it means a value from
 * the address went somewhere that assumed it was clean.
 *
 * Each parameter is also sent as a list (page[]=x). PHP hands that
 * over as an array, and trim() or strtotime() on an array is a 500.
 *
 * EVERY page gets EVERY parameter. An earlier version stopped after a
 * fixed number of requests and so only ever reached the first few
 * pages of the alphabet while reporting on all of them.
 *
 * Usage:  php tests/rubbish_in_the_url.php [--verbose] [--quick]
 *         --quick sends each page four parameters instead of all.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$root = dirname(__DIR__);

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$quick = in_array('--quick', array_slice($argv, 1), true);

/** The values a tester reaches for. */
const RUBBISH = [
    '-1',
    '0',
    'abc',
    '99999999',
    '1 OR 1=1',
    "'; SELECT 1 --",
    '9999-99-99',
    '<script>x</script>',
    '../../etc/passwd',
    '%00',
    'NaN',
    '1.5e300',
];

/** Query parameters the pages actually read. */
const PARAMS = [
    'page', 'id', 'class_id', 'student_id', 'institute_id', 'branch',
    'date', 'from', 'to', 'month', 'year', 'grade', 'status', 'role',
    'search', 'q', 'sort', 'order', 'type', 'limit', 'offset',
];

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$dir = session_save_path() ?: sys_get_temp_dir();
$sids = [];
for ($i = 0; $i < 6; $i++) {
    $one = 'rb' . bin2hex(random_bytes(9));
    $data = [
        'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'user', 'credential_version' => (int) $u['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $enc = '';
    foreach ($data as $k => $v) { $enc .= $k . '|' . serialize($v); }
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $one, $enc);
    $sids[] = $one;
}

/** Every GET route the router knows, with its placeholders filled in. */
function getRoutes(string $root, PDO $db): array
{
    $src = (string) file_get_contents($root . '/routes/web.php');
    if (!preg_match_all('/\$router->get\(\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) { return []; }

    // A real id for each kind of thing, so the page has something to
    // show before the rubbish is added to the query string.
    $one = static function (string $sql) use ($db): string {
        try { $v = $db->query($sql)->fetchColumn(); } catch (Throwable $e) { return '1'; }
        return $v === false ? '1' : (string) $v;
    };
    $ids = [
        'students'    => $one("SELECT id FROM students ORDER BY id LIMIT 1"),
        'classes'     => $one("SELECT id FROM classes ORDER BY id LIMIT 1"),
        'users'       => $one("SELECT id FROM users ORDER BY id LIMIT 1"),
        'institutes'  => $one("SELECT id FROM institutes ORDER BY id LIMIT 1"),
        'branches'    => $one("SELECT id FROM institutes ORDER BY id LIMIT 1"),
        'seminars'    => $one("SELECT id FROM seminars ORDER BY id LIMIT 1"),
        'seminar'     => $one("SELECT id FROM seminars ORDER BY id LIMIT 1"),
        'payments'    => $one("SELECT id FROM payments ORDER BY id LIMIT 1"),
        'parents'     => $one("SELECT id FROM parents ORDER BY id LIMIT 1"),
    ];

    $out = [];
    foreach (array_unique($m[1]) as $path) {
        if (str_contains($path, 'logout') || str_contains($path, '/lang/')) { continue; }

        $filled = preg_replace_callback('#\{(\w+)\}#', static function (array $mm) use ($path, $ids): string {
            // The id belongs to whatever came just before it in the path.
            if (preg_match('#/(\w[\w-]*)/\{' . preg_quote($mm[1], '#') . '\}#', $path, $owner)) {
                return $ids[$owner[1]] ?? '1';
            }
            return '1';
        }, $path);

        $out[] = $filled;
    }
    sort($out);

    return $out;
}

/** Fetch a batch at once, one session each. @return list<int> */
function hitAll(array $urls, array $sids): array
{
    $mh = curl_multi_init();
    $chs = [];
    foreach ($urls as $i => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 40, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sids[$i] . '; lms_lang=en',
        ]);
        curl_multi_add_handle($mh, $ch);
        $chs[] = $ch;
    }
    do { curl_multi_exec($mh, $running); if ($running) { curl_multi_select($mh, 0.5); } } while ($running);
    $codes = [];
    foreach ($chs as $ch) {
        $codes[] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);

    return $codes;
}

/** The Apache error log, and how long it is now. */
function logPath(): ?string
{
    foreach (['C:/xampp/apache/logs/error.log', '/var/log/apache2/error.log'] as $p) {
        if (is_file($p)) { return $p; }
    }

    return null;
}

echo "Rubbish in the address bar\n";
echo str_repeat('=', 72) . "\n";

$routes = getRoutes($root, $db);
printf("  %d pages, %d rubbish values, %d parameters\n\n",
    count($routes), count(RUBBISH), count(PARAMS));

$log = logPath();
$logWas = $log !== null ? (int) filesize($log) : 0;
if ($log === null) {
    echo "  (no server log found, so only the status codes are checked)\n\n";
}

$jobs = [];
foreach ($routes as $r => $path) {
    foreach (PARAMS as $i => $param) {
        if ($quick && ($i + $r) % 5 !== 0) { continue; }
        $value = RUBBISH[($i + $r) % count(RUBBISH)];
        $jobs[] = [$path, $param . '=' . rawurlencode($value)];
        $jobs[] = [$path, $param . '[]=x'];
    }
}

$tried = 0;
$broke = [];
$opened = [];
foreach (array_chunk($jobs, count($sids)) as $batch) {
    $codes = hitAll(array_map(static fn ($j) => $BASE . $j[0] . '?' . $j[1], $batch), $sids);
    foreach ($batch as $k => [$path, $qs]) {
        $tried++;
        if ($codes[$k] === 200) { $opened[$path] = true; }
        if ($codes[$k] >= 500 || $codes[$k] === 0) {
            $broke[] = ['url' => $path . '?' . rawurldecode($qs), 'code' => $codes[$k]];
        }
    }
}

printf("  %d requests sent to all %d pages\n", $tried, count($routes));
printf("  %d pages opened; the other %d sent this account away (student and\n", count($opened), count($routes) - count($opened));
echo "  parent pages do), so their own code was not reached here\n\n";

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
};

$ok('no page answered with a server error', $broke === [], count($broke) . ' did');
foreach (array_slice($broke, 0, $verbose ? 500 : 25) as $b) {
    printf("            HTTP %d  %s\n", $b['code'], $b['url']);
}

if ($log !== null) {
    clearstatcache();
    $now = (int) filesize($log);
    $added = $now > $logWas ? (string) file_get_contents($log, false, null, $logWas) : '';
    $lines = array_values(array_filter(explode("\n", $added), static function (string $l): bool {
        $l = trim($l);
        if ($l === '') { return false; }
        // Favicon and other missing-file noise is not a fault in the app.
        return !str_contains($l, 'File does not exist')
            && !str_contains($l, 'favicon')
            && !str_contains($l, 'ssl:warn');
    }));

    $ok('and the server logged nothing while we tried', $lines === [], count($lines) . ' lines');
    foreach (array_slice($lines, 0, 8) as $l) {
        printf("            %s\n", mb_substr(trim($l), 0, 150));
    }
}

foreach ($sids as $one) { @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $one); }

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
