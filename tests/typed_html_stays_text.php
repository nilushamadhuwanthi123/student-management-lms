<?php
/**
 * If someone types HTML into a box, does it stay text?
 *
 * A child's name, a class name, a note from a parent -- all of it is
 * typed by people and printed back on pages other people read. A
 * name of <script>...</script> that reaches a page as markup runs in
 * the browser of whoever opens it. It is not a theoretical worry
 * here: the office types what parents write down, and parents write
 * anything.
 *
 * The static half reads the views and reports anything echoed
 * straight out of a variable without being escaped first. The live
 * half is the proof: it puts a tag into a real record, opens every
 * page that shows it, and checks the tag comes back as letters.
 *
 * The record it borrows is put back exactly as it was.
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
    if ($good) { $pass++; printf("  ok      %s\n", $what); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

echo "Typed HTML stays text\n";
echo str_repeat('=', 72) . "\n";

// ---- the views -----------------------------------------------------
echo "\nEvery place a view prints a value\n";

/**
 * What counts as a risk, and what does not.
 *
 * A first version of this flagged 832 places and almost all of them
 * were a view printing something it had just worked out itself --
 * a CSS class, the word "disabled", a number through a formatter.
 * Reporting those would have buried the real thing.
 *
 * So the check is narrow and precise: a value read out of a record
 * and printed without being escaped. $row['name'], $student['note'],
 * $a['title'] -- array access is how this code reads a database row,
 * and a database row is where a person's typing ends up.
 */
const SAFE_CALLS = [
    'te(', 'htmlspecialchars(', 'htmlentities(', '$e(', '$h(', '$hh(',
    'json_encode(', 'number_format(', 'lang_date(', 'rawurlencode(',
    'urlencode(', '(int)', '(float)', 'intval(', 'floatval(',
    'date(', 'round(', 'count(', 'sprintf(',
];

/**
 * Two places that read as free text but are not, each with the
 * reason. Anything reported that is not here has been looked at by
 * nobody yet.
 */
const READ_AND_FOUND_SAFE = [
    'app/Views/portal/class-detail.php:172' =>
        'the record only chooses between two attribute strings written in the view',
    'app/Views/users/id-card.php:172' =>
        '$cfg comes from $roleColors in the view itself, not from the database',
];

$raw = [];
$printed = 0;
$prose = 0;
$known = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root . '/app/Views', FilesystemIterator::SKIP_DOTS
));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    $short = ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                   str_replace('\\', '/', $f->getPathname())), '/');

    if (!preg_match_all('/<\?=\s*(.+?)\s*\?>/s', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        continue;
    }

    foreach ($m as $hit) {
        $expr = trim($hit[1][0]);

        // Only a value read out of a record: $thing['field'].
        if (!preg_match('/\$\w+\s*\[\s*[\'"]\w+[\'"]\s*\]/', $expr)) { continue; }
        $printed++;

        $safe = false;
        foreach (SAFE_CALLS as $call) {
            if (str_contains($expr, $call)) { $safe = true; break; }
        }
        if ($safe) { continue; }

        // A test whose answer is a quoted word: the record decides
        // which word, but the words themselves are in the view.
        //   $a['status'] === 'published' ? 'var(--success)' : '...'
        //   !empty($m['external_url']) ? 'target="_blank" ...' : ''
        if (preg_match('/\?\s*(?:[\'"][^\'"]*[\'"]|\'\')\s*:\s*(?:[\'"][^\'"]*[\'"]|\'\')\s*$/s', $expr)) {
            continue;
        }

        // A number put through one of the view's own formatters.
        if (preg_match('/^\$(num|money|fmt|amount|pct|qty)\s*\(/', $expr)) { continue; }

        // What is actually at risk is free text -- something a person
        // typed. A count, an id, a date, a time, a status out of an
        // enum and a money amount are all constrained by the schema,
        // and the schema check keeps them that way; printing one
        // unescaped cannot produce a tag. So the report is narrowed
        // to the columns people write prose into, which is where a
        // < would ever come from.
        if (!preg_match(
            '/\[\s*[\'"](?:\w*(?:name|title|note|description|address|message|subject|remark|reason|comment|body|text|label|answer|question|venue|room|location|url|link|email)\w*)[\'"]\s*\]/i',
            $expr
        )) {
            continue;
        }

        $prose++;
        $line = substr_count(substr($src, 0, (int) $hit[0][1]), "\n") + 1;
        $where = $short . ':' . $line;
        if (isset(READ_AND_FOUND_SAFE[$where])) { $known++; continue; }
        $raw[] = $where . '  <?= ' . mb_substr($expr, 0, 70) . ' ?>';
    }
}

printf("  %d values printed from a record; %d of them are free text\n", $printed, $prose);
printf("  %d read and found safe:\n", $known);
foreach (READ_AND_FOUND_SAFE as $where => $why) { printf("    %-42s %s\n", $where, $why); }
echo "\n";
ok('every one of them is escaped on the way out', $raw === [], count($raw) . ' are not');
foreach (array_slice($raw, 0, 15) as $r) { printf("            %s\n", $r); }
if (count($raw) > 15) { printf("            ... and %d more\n", count($raw) - 15); }

// ---- and the real thing ------------------------------------------------
echo "\nA tag typed into a real record\n";

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'xs' . bin2hex(random_bytes(9));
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

$kid = $db->query(
    "SELECT s.id, s.full_name FROM students s
      JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
     WHERE s.status = 'active' ORDER BY s.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($kid === false) {
    ok('there is a child to borrow for the test', false, 'none found');
} else {
    $was = (string) $kid['full_name'];
    $tag = 'ZZ<script>window.zzXss=1</script>ZZ';

    $db->prepare("UPDATE students SET full_name = :n WHERE id = :i")
       ->execute([':n' => $tag, ':i' => (int) $kid['id']]);

    $pages = [
        'the students list'   => '/students?search=ZZ',
        "the child's page"    => '/students/' . (int) $kid['id'],
        'the Edit form'       => '/students/' . (int) $kid['id'] . '/edit',
        "the day's register"  => '/attendance?search=ZZ',
    ];

    foreach ($pages as $name => $path) {
        $html = fetchPage($BASE . $path, $sid);
        if (!str_contains($html, 'ZZ')) {
            printf("  --      %s does not show this child today\n", $name);
            continue;
        }
        ok($name . ' shows it as letters, not as a tag',
           !str_contains($html, '<script>window.zzXss'));
    }

    $db->prepare("UPDATE students SET full_name = :n WHERE id = :i")
       ->execute([':n' => $was, ':i' => (int) $kid['id']]);

    $back = $db->prepare("SELECT full_name FROM students WHERE id = :i");
    $back->execute([':i' => (int) $kid['id']]);
    ok('the name is put back exactly as it was', (string) $back->fetchColumn() === $was);
}

@unlink($sessFile);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
