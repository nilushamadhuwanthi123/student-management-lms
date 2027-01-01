<?php
/**
 * An upload bigger than the server accepts.
 *
 * PHP throws away the whole request body when it is over post_max_size
 * -- the file, every field, and the CSRF token with them. The token
 * check then failed and told the person their page was stale, so they
 * tried the same file again and got the same message. That is what the
 * client's Issue #9 video shows.
 *
 * This proves the page now names the real reason, and that the form
 * promises only what this server will take.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$pass = 0; $fail = 0;

function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s\n", $what); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? " -- $detail" : ''); }
}

$u = $db->query("SELECT id, full_name, COALESCE(credential_version,1) cv FROM users
                 WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'big' . bin2hex(random_bytes(9));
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

function req(string $url, string $sid, ?array $post = null, ?string $filePath = null): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 120, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid,
    ];
    if ($post !== null) {
        if ($filePath !== null) {
            $post['media'] = new CURLFile($filePath, 'video/mp4', basename($filePath));
        }
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $post;
    }
    curl_setopt_array($ch, $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

echo "An upload bigger than the server accepts\n";
echo str_repeat('=', 68) . "\n";

$limitBytes = (int) (new class {
    public function v(): int {
        $f = static function (string $s): int {
            $u = strtolower(substr(trim($s), -1));
            $n = (int) $s;
            return match ($u) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
        };
        return min($f((string) ini_get('upload_max_filesize')), $f((string) ini_get('post_max_size')));
    }
})->v();
printf("  this PHP accepts %d MB per upload\n\n", (int) round($limitBytes / 1048576));

$page = req("$BASE/settings/hero-media", $sid);
ok('the Homepage Background page opens', $page['code'] === 200, 'HTTP ' . $page['code']);

// The hint must not promise more than the server will take.
if (preg_match('/MP4\/WEBM\/MOV\/OGG up to (\d+)MB/', $page['body'], $m)) {
    $promised = (int) $m[1] * 1048576;
    ok('the form promises no more than the server accepts',
       $promised <= $limitBytes,
       'promises ' . (int) ($promised / 1048576) . 'MB, server takes ' . (int) ($limitBytes / 1048576) . 'MB');
} else {
    ok('the form states a video size limit', false, 'no limit found in the page');
    if (preg_match('/form-hint[^>]*>\s*([^<]{0,160})/', $page['body'], $d)) {
        echo "          page says: " . trim($d[1]) . "\n";
    } else {
        echo "          page length " . strlen($page['body']) . ", title: "
             . (preg_match('/<title>(.*?)<\/title>/', $page['body'], $t) ? $t[1] : '?') . "\n";
    }
}

ok('the browser is told to refuse an oversized file first',
   str_contains($page['body'], 'input[type="file"][name="media"]'));

// Now the real thing: send more than the server will take. Eight MB over,
// because public/.htaccess lets a whole form be 5MB bigger than one file.
$tooBig = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_toobig.mp4';
$fh = fopen($tooBig, 'wb');
$chunk = str_repeat("\0", 1048576);
for ($i = 0, $n = (int) ceil($limitBytes / 1048576) + 8; $i < $n; $i++) { fwrite($fh, $chunk); }
fclose($fh);
printf("  sending a %d MB file...\n", (int) round(filesize($tooBig) / 1048576));

$before = (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();
$r = req("$BASE/settings/hero-media", $sid, [
    '_csrf_token' => '', 'focus_x' => '50', 'focus_y' => '50',
    'sort_order' => '0', 'is_active' => '1',
], $tooBig);
$after = (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();

ok('nothing was added', $after === $before, "$before -> $after");
ok('the page says the file was too large, not that the page was stale',
   str_contains($r['body'], 'too large to upload')
   || str_contains($r['body'], 'ලොකු වැඩියි'),
   'the message shown was something else');
ok('it no longer blames a stale page',
   !str_contains($r['body'], 'had been open for a while')
   && !str_contains($r['body'], 'බොහෝ වේලාවක් විවෘතව'));


// Over the limit for one file but not for the form: PHP drops the file and
// lets the rest through. The ad used to be saved without its picture, with
// "Ad created". The live server had this gap between 2MB and 8MB.
$between = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_between.jpg';
$fh = fopen($between, 'wb');
for ($i = 0, $n = (int) ceil($limitBytes / 1048576) + 2; $i < $n; $i++) { fwrite($fh, $chunk); }
fclose($fh);
$adPage = req("$BASE/settings/ads", $sid);
preg_match('/name="_csrf_token" value="([^"]+)"/', $adPage['body'], $mt);
$ch = curl_init("$BASE/settings/ads");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120,
    CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid, CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['_csrf_token' => $mt[1] ?? '', 'title' => 'ZZ between', 'image' => new CURLFile($between, 'image/jpeg', 'between.jpg')],
]);
$said = (string) curl_exec($ch);
curl_close($ch);
@unlink($between);
$kept = (int) $db->query("SELECT COUNT(*) FROM site_ads WHERE title = 'ZZ between'")->fetchColumn();
$db->exec("DELETE FROM site_ads WHERE title = 'ZZ between'");
ok('a picture the server dropped is not reported as saved', $kept === 0);
ok('and the person is told which file and why',
   str_contains($said, 'larger than this server accepts') || str_contains($said, 'too large to upload'));

// --- the ordinary path must still work -------------------------------
// A fix that stops the failure but also stops the success is no fix.
$tiny = __DIR__ . '/fixtures/tiny.mp4';
if (is_file($tiny)) {
    $tok = null;
    if (preg_match('/name="_csrf_token" value="([^"]+)"/', $page['body'], $m)) { $tok = $m[1]; }
    ok('the page carries a CSRF token', $tok !== null);

    $before2 = (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();
    $r2 = req("$BASE/settings/hero-media", $sid, [
        '_csrf_token' => (string) $tok, 'focus_x' => '50', 'focus_y' => '50',
        'sort_order' => '0', 'is_active' => '1',
    ], $tiny);
    $row = $db->query("SELECT id, media_type, file_path FROM hero_media ORDER BY id DESC LIMIT 1")
              ->fetch(PDO::FETCH_ASSOC);
    $after2 = (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();

    ok('a video within the limit is still accepted', $after2 === $before2 + 1, "$before2 -> $after2");
    ok('it is recorded as a video', ($row['media_type'] ?? '') === 'video', 'kind = ' . ($row['media_type'] ?? 'none'));

    // Put the page back exactly as it was.
    if ($after2 === $before2 + 1 && $row !== false) {
        $f = dirname(__DIR__) . '/public' . ($row['file_path'] ?? '');
        $db->prepare("DELETE FROM hero_media WHERE id = ?")->execute([$row['id']]);
        if (is_file($f) && str_contains(str_replace('\\', '/', $f), '/uploads/')) { @unlink($f); }
        $left = (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();
        ok('the test slide was cleaned up', $left === $before2, "$left rows left, expected $before2");
    }
} else {
    ok('the small-video fixture exists', false, $tiny);
}

@unlink($tooBig);
@unlink($sessFile);

echo "\n" . str_repeat('=', 68) . "\n";
echo ($fail === 0 ? "$pass passed, 0 failed\n" : "$pass passed, $fail FAILED\n");
exit($fail === 0 ? 0 : 1);
