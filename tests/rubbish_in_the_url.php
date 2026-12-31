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
 * Usage:  php tests/rubbish_in_the_url.php [--verbose] [--max=N]
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$root = dirname(__DIR__);

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$max = 400;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--max=(\d+)$/', $a, $m)) { $max = (int) $m[1]; }
}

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

$sid = 'rb' . bin2hex(random_bytes(9));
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

function hit(string $url, string $sid): int
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $code;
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

$tried = 0;
$broke = [];

foreach ($routes as $path) {
    // One rubbish value per parameter, cycling, so the whole matrix is
    // covered across the pages without trying every pair.
    foreach (PARAMS as $i => $param) {
        if ($tried >= $max) { break 2; }
        $value = RUBBISH[($i + strlen($path)) % count(RUBBISH)];
        $url = $BASE . $path . '?' . $param . '=' . rawurlencode($value);
        $code = hit($url, $sid);
        $tried++;

        if ($code >= 500 || $code === 0) {
            $broke[] = ['url' => $path . '?' . $param . '=' . $value, 'code' => $code];
            if ($verbose) { printf("  HTTP %d  %s\n", $code, $url); }
        }
    }
}

printf("  %d requests sent\n\n", $tried);

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
};

$ok('no page answered with a server error', $broke === [], count($broke) . ' did');
foreach (array_slice($broke, 0, 12) as $b) {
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

@unlink($sessFile);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
