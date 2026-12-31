<?php
/**
 * A search box must take the person literally.
 *
 * Every list in the office searches with LIKE, and the term is
 * wrapped in % to mean "contains". If the person's own text is not
 * escaped first, the two characters LIKE treats as wildcards -- %
 * and _ -- stop being letters: typing a single % lists the whole
 * table, and a phone number written 077_123 quietly matches numbers
 * it should not. Nothing errors, so it reads as "the search is a bit
 * odd" rather than as a fault.
 *
 * There are two halves to this. The static half reads every LIKE
 * pattern the models build and insists it was escaped. The live half
 * types % into the real search boxes and checks it comes back with
 * nothing rather than with everything.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

echo "Search boxes take the person literally\n";
echo str_repeat('=', 72) . "\n";

// ---- every LIKE pattern the code builds --------------------------------
echo "\nEvery search pattern in the code\n";
$unescaped = [];
$escaped = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root . '/app', FilesystemIterator::SKIP_DOTS
));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    $short = ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                   str_replace('\\', '/', $f->getPathname())), '/');

    // A pattern built around a variable: '%' . $x . '%' or "%{$x}%"
    $patterns = [
        '/[\'"]%[\'"]\s*\.\s*(.+?)\s*\.\s*[\'"]%[\'"]/',
        '/"%\{\$(\w+)\}%"/',
    ];
    foreach ($patterns as $re) {
        if (!preg_match_all($re, $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) { continue; }
        foreach ($m as $hit) {
            $inner = $hit[1][0];
            // A pattern built from something the app chose itself (a
            // month, a day name, a prefix) cannot carry a wildcard a
            // person typed, so only the ones fed by input matter.
            if (!preg_match('/\$(search|term|needle|q|query|filters|keyword|_GET|_POST)/i', $inner)
                && !preg_match('/^\$?\w+$/', $inner)) {
                continue;
            }
            if (str_contains($inner, 'addcslashes')) { $escaped++; continue; }

            // Was it escaped a line or two above, into the variable?
            $var = preg_match('/^\$(\w+)$/', trim($inner), $vm) ? $vm[1] : null;
            if ($var !== null && preg_match('/\$' . preg_quote($var, '/') . '\s*=\s*[^;]*addcslashes/', $src)) {
                $escaped++;
                continue;
            }

            $line = substr_count(substr($src, 0, (int) $hit[0][1]), "\n") + 1;
            $unescaped[] = $short . ':' . $line . '  ' . trim($hit[0][0]);
        }
    }
}

printf("  %d patterns escape what the person typed\n", $escaped);
if ($unescaped !== []) {
    foreach ($unescaped as $u) { printf("    %s\n", $u); }
}
ok('every search pattern escapes % and _', $unescaped === [], count($unescaped) . ' do not');

// ---- and the real boxes -------------------------------------------------
echo "\nTyping % into the real search boxes\n";

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'sr' . bin2hex(random_bytes(9));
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
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
}

/**
 * How many records a list page is showing.
 *
 * Not every list is a table -- some are cards -- so rows are counted
 * by the links each record carries to its own page, which every list
 * has whatever it looks like.
 */
function rowCount(string $html, string $path): int
{
    $base = trim($path, '/');
    if (preg_match_all('#href="[^"]*/' . preg_quote($base, '#') . '/(\d+)#i', $html, $m)) {
        return count(array_unique($m[1]));
    }
    if (preg_match('#<tbody[^>]*>(.*?)</tbody>#is', $html, $t)) {
        return substr_count($t[1], '<tr');
    }

    return 0;
}

$pages = [
    'students'      => '/students',
    'users'         => '/users',
    'attendance'    => '/attendance',
    'classes'       => '/classes',
];

foreach ($pages as $name => $path) {
    $all = rowCount(fetchPage($BASE . $path, $sid), $path);
    $wild = rowCount(fetchPage($BASE . $path . '?search=' . rawurlencode('%'), $sid), $path);
    $under = rowCount(fetchPage($BASE . $path . '?search=' . rawurlencode('___'), $sid), $path);

    // With one record or none there is nothing to tell apart: a
    // wildcard and a literal would both show it. Say so rather than
    // claim a pass or a failure the page cannot support.
    if ($all < 2) {
        printf("  --      the %s list has %d record(s) today, too few to tell a wildcard from a letter\n",
               $name, $all);
        continue;
    }
    ok("a % in the $name search is a character, not everything",
       $wild < $all, "all $all, searching % gave $wild");
    ok("and so are underscores", $under < $all, "all $all, searching ___ gave $under");
}

@unlink($sessFile);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
