<?php

declare(strict_types=1);

/**
 * Walk the whole site in both languages and read what the server
 * wrote down while we did.
 *
 * Every other test here asks the page a question: did it load, did it
 * save, did the value come back. None of them sees a page that works
 * and complains at the same time. APP_DEBUG is off -- rightly, it is
 * how it will run on the server -- so an undefined index, a bad
 * strtotime, a division by zero all go to the error log while the page
 * still returns 200 and looks perfect. Those are the faults that
 * surface later as a blank table or a wrong total, and nothing was
 * watching for them.
 *
 * So this notes where the log ends, crawls, and reads what was added.
 *
 * It crawls in Sinhala as well as English. Half this site's readers
 * use it in Sinhala, every page runs through the translator and the
 * date formatter in that mode, and no test had ever opened a page in
 * it.
 *
 * Read-only: it follows links and submits nothing.
 *
 * Usage:  php tests/error_log_sweep.php [--max=150] [--log=PATH]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-log-sweep/1.0';

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}
$max = (int) ($opts['max'] ?? 150);

/** Where this machine's web server writes its errors. */
function findLog(array $opts): ?string
{
    if (isset($opts['log']) && is_string($opts['log'])) {
        return is_file($opts['log']) ? $opts['log'] : null;
    }

    $candidates = [
        ini_get('error_log') ?: '',
        'C:/xampp/apache/logs/error.log',
        '/var/log/apache2/error.log',
        '/var/log/httpd/error_log',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && is_file($path)) {
            return $path;
        }
    }

    return null;
}

$log = findLog($opts);
if ($log === null) {
    fwrite(STDERR, "Could not find the web server's error log. Pass --log=PATH.\n");
    exit(2);
}

$startedAt = filesize($log) ?: 0;

$db = Database::connect();

function sessionFor(array $who, string $lang): string
{
    $sid = 'swp' . bin2hex(random_bytes(8));
    $data = [
        'user_id' => $who['id'], 'user_name' => $who['name'], 'user_role' => $who['role'],
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => $who['type'], 'credential_version' => $who['cv'],
        'last_activity' => time(), 'lang' => $lang,
    ];
    $encoded = '';
    foreach ($data as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

    return $sid;
}

function get(string $url, ?string $sid, string $ua, string $lang): array
{
    $ch = curl_init($url);
    $cookie = 'lms_lang=' . $lang;
    if ($sid !== null) {
        $cookie = 'STUDENT_MGMT_SESSID=' . $sid . '; ' . $cookie;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => $cookie,
    ]);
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

/** Follow links from a starting page, staying on this site. */
function crawl(string $base, ?string $sid, string $ua, string $lang, string $start, int $max): array
{
    $basePath = (string) parse_url($base, PHP_URL_PATH);
    $seen = [];
    $queue = [$start => true];
    $pages = 0;
    $serverErrors = [];

    $skip = '#/(logout|lang/|download|file|export|print|\.pdf|\.csv|\.xlsx)#i';

    while ($queue !== [] && $pages < $max) {
        $path = array_key_first($queue);
        unset($queue[$path]);
        if (isset($seen[$path]) || preg_match($skip, $path)) {
            continue;
        }
        $seen[$path] = true;

        $r = get($base . $path, $sid, $ua, $lang);
        $pages++;

        if ($r['status'] >= 500) {
            $serverErrors[] = [$path, $r['status']];
            continue;
        }
        if ($r['status'] !== 200) {
            continue;
        }

        if (preg_match_all('#href="([^"]+)"#i', $r['body'], $m)) {
            foreach ($m[1] as $href) {
                $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
                if (preg_match('#^(https?:)?//#i', $href) || preg_match('/^(mailto|tel|javascript|#)/i', $href)) {
                    continue;
                }
                $p = (string) parse_url($href, PHP_URL_PATH);
                $q = (string) (parse_url($href, PHP_URL_QUERY) ?? '');
                if ($basePath !== '' && str_starts_with($p, $basePath)) {
                    $p = substr($p, strlen($basePath));
                }
                $p = ($p === '' ? '/' : $p) . ($q !== '' ? '?' . $q : '');
                if (!isset($seen[$p]) && !isset($queue[$p])) {
                    $queue[$p] = true;
                }
            }
        }
    }

    return ['pages' => $pages, 'serverErrors' => $serverErrors];
}

// --------------------------------------------------------------- who

$people = [];

$roles = [
    'super_admin' => ['table' => 'users', 'role' => 'super_admin', 'type' => 'user', 'start' => '/dashboard'],
    'teacher'     => ['table' => 'users', 'role' => 'teacher',     'type' => 'user', 'start' => '/teaching'],
];
foreach ($roles as $label => $spec) {
    $row = $db->query(
        "SELECT id, full_name AS nm, COALESCE(credential_version, 1) cv
           FROM users WHERE role = '{$spec['role']}' AND status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        $people[$label] = ['id' => (int) $row['id'], 'name' => $row['nm'], 'role' => $spec['role'],
                           'type' => 'user', 'cv' => (int) $row['cv'], 'start' => $spec['start']];
    }
}

$row = $db->query(
    "SELECT id, full_name AS nm, COALESCE(credential_version, 1) cv
       FROM students WHERE status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($row !== false) {
    $people['student'] = ['id' => (int) $row['id'], 'name' => $row['nm'], 'role' => 'student',
                          'type' => 'student', 'cv' => (int) $row['cv'], 'start' => '/my/home'];
}

try {
    $row = $db->query(
        "SELECT id, parent_name AS nm, COALESCE(credential_version, 1) cv
           FROM parents WHERE status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        $people['parent'] = ['id' => (int) $row['id'], 'name' => $row['nm'], 'role' => 'parent',
                             'type' => 'parent', 'cv' => (int) $row['cv'], 'start' => '/family'];
    }
} catch (Throwable) {
    // no parent logins on this install
}

// ------------------------------------------------------------- crawl

printf("Walking the site in both languages, watching the error log\n%s\n\n", str_repeat('=', 68));
printf("log: %s\n\n", $log);

$totalPages = 0;
$serverErrors = [];

foreach (['en', 'si'] as $lang) {
    $r = crawl($base, null, $ua, $lang, '/', $max);
    $totalPages += $r['pages'];
    foreach ($r['serverErrors'] as $e) {
        $serverErrors[] = ['visitor', $lang, $e[0], $e[1]];
    }
    printf("  %-28s %s   %3d pages\n", 'a visitor', $lang, $r['pages']);

    foreach ($people as $label => $who) {
        $sid = sessionFor($who, $lang);
        $r = crawl($base, $sid, $ua, $lang, $who['start'], $max);
        $totalPages += $r['pages'];
        foreach ($r['serverErrors'] as $e) {
            $serverErrors[] = [$label, $lang, $e[0], $e[1]];
        }
        printf("  %-28s %s   %3d pages\n", $label, $lang, $r['pages']);
        $dir = session_save_path() ?: sys_get_temp_dir();
        @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
    }
}

// --------------------------------------------- what the server wrote

clearstatcache();
$endedAt = filesize($log) ?: 0;
$added = '';
if ($endedAt > $startedAt) {
    $fh = fopen($log, 'rb');
    if ($fh !== false) {
        fseek($fh, $startedAt);
        $added = (string) fread($fh, $endedAt - $startedAt);
        fclose($fh);
    }
}

$lines = preg_split('/\r?\n/', $added) ?: [];
$problems = [];
foreach ($lines as $line) {
    if (trim($line) === '') {
        continue;
    }
    // Only PHP's own complaints; Apache's startup chatter is not ours.
    if (!preg_match('/\b(PHP )?(Fatal error|Parse error|Warning|Notice|Deprecated|Uncaught)\b/i', $line)) {
        continue;
    }
    if (preg_match('/mpm_winnt|ssl:warn|AH00|resuming normal operations|Command line/i', $line)) {
        continue;
    }

    // Strip the timestamp and client, so the same fault from twenty
    // pages collapses into one line with a count.
    $key = preg_replace('/^\[[^\]]*\]\s*/', '', $line) ?? $line;
    $key = preg_replace('/\[client [^\]]*\]\s*/', '', $key) ?? $key;
    $key = trim($key);
    $problems[$key] = ($problems[$key] ?? 0) + 1;
}

printf("\n%d pages walked.\n", $totalPages);

if ($serverErrors !== []) {
    printf("\n%d PAGE%s RETURNED A SERVER ERROR\n", count($serverErrors), count($serverErrors) === 1 ? '' : 'S');
    foreach ($serverErrors as [$who, $lang, $path, $status]) {
        printf("  %-14s %s  %-44s HTTP %d\n", $who, $lang, $path, $status);
    }
}

if ($problems === []) {
    printf("\nThe server logged nothing while we walked. Nothing is complaining quietly.\n");
} else {
    arsort($problems);
    printf("\n%d DISTINCT COMPLAINT%s IN THE LOG\n", count($problems), count($problems) === 1 ? '' : 'S');
    foreach ($problems as $message => $count) {
        printf("  x%-4d %s\n", $count, mb_strimwidth($message, 0, 200, '...'));
    }
}

exit($problems === [] && $serverErrors === [] ? 0 : 1);
