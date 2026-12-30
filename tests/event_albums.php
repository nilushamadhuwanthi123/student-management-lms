<?php
/**
 * Event photo albums, end to end.
 *
 * Signs in as a super admin, creates an album through the real form,
 * uploads real image files, checks each one appears where it should --
 * in the admin list, on the public Events page, on the album page --
 * then removes everything it made and checks the files are gone too.
 *
 * It uploads actual images rather than stubbing the upload, because
 * every interesting failure in this feature is in that path: the MIME
 * sniff, the move, the stored path, the public URL.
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

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin to sign in as.\n"); exit(2); }

$sid = 'alb' . bin2hex(random_bytes(9));
$data = [
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
    'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
    'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
];
$encoded = '';
foreach ($data as $k => $v) { $encoded .= $k . '|' . serialize($v); }
$sessionDir = session_save_path() ?: sys_get_temp_dir();
$sessFile = rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
file_put_contents($sessFile, $encoded);

function req(string $url, string $sid, ?array $post = null, array $files = []): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid,
        CURLOPT_HEADER         => true,
    ];
    if ($post !== null) {
        $body = $post;
        foreach ($files as $field => $paths) {
            foreach ($paths as $i => $p) {
                $body[$field . '[' . $i . ']'] = new CURLFile($p, mime_content_type($p), basename($p));
            }
        }
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['code' => $code, 'headers' => substr($raw, 0, $hlen), 'body' => substr($raw, $hlen)];
}

function csrf(string $html): string
{
    return preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

/**
 * A real PNG written byte for byte.
 *
 * GD is not loaded in every PHP build, and this test must not be
 * skipped on the machine where it matters. These are the actual bytes
 * of a valid PNG, so finfo sniffs image/png exactly as it would for a
 * photo off a phone.
 */
function makeImage(string $name): string
{
    static $png = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAYAAADED76LAAAAHElEQVQoz2P8//8/Aymx'
                . 'kYGBgYGJgUwwasCoAaMGjBowagAAzjgDAZ8zkRkAAAAASUVORK5CYII=';
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
    file_put_contents($path, base64_decode($png, true));

    return $path;
}

echo "Event photo albums, end to end\n";
echo str_repeat('=', 68) . "\n";

$r = req("$BASE/event-albums", $sid);
ok('the album list opens', $r['code'] === 200, 'HTTP ' . $r['code']);

$r = req("$BASE/event-albums/create", $sid);
ok('the new-album form opens', $r['code'] === 200, 'HTTP ' . $r['code']);
$token = csrf($r['body']);
ok('the form carries a CSRF token', $token !== '');

$title = 'ZZ test album ' . bin2hex(random_bytes(3));
$imgs = [makeImage('zz_alb_a.png'), makeImage('zz_alb_b.png')];

$r = req("$BASE/event-albums/create", $sid, [
    '_csrf_token'  => $token,
    'title'        => $title,
    'description'  => 'Created by a test. Removed again at the end.',
    'event_type'   => 'workshop',
    'event_date'   => date('Y-m-d', strtotime('-3 days')),
    'institute_id' => '0',
    'sort_order'   => '0',
    'is_published' => '1',
], ['photos' => $imgs]);
ok('creating the album redirects, it does not error', in_array($r['code'], [301, 302], true),
   'HTTP ' . $r['code']);

$row = $db->prepare("SELECT id, is_published FROM event_albums WHERE title = :t");
$row->execute([':t' => $title]);
$album = $row->fetch(PDO::FETCH_ASSOC);
ok('the album is in the database', $album !== false);
$albumId = (int) ($album['id'] ?? 0);

$photos = [];
if ($albumId > 0) {
    $photos = $db->query("SELECT id, image_path FROM event_album_photos WHERE album_id = $albumId
                          ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
}
ok('both photos were saved', count($photos) === 2, count($photos) . ' saved');

$onDisk = 0;
foreach ($photos as $p) {
    if (is_file(dirname(__DIR__) . '/public' . $p['image_path'])) { $onDisk++; }
}
ok('both files are really on disk', $onDisk === count($photos) && $onDisk > 0);

// The public side.
$r = req("$BASE/events", $sid);
ok('the public Events page shows the album', str_contains($r['body'], htmlspecialchars($title, ENT_QUOTES, 'UTF-8')),
   'the title was not on the page');

$r = req("$BASE/album/$albumId", $sid);
ok('the album page opens', $r['code'] === 200, 'HTTP ' . $r['code']);
$shown = 0;
foreach ($photos as $p) {
    if (str_contains($r['body'], $p['image_path'])) { $shown++; }
}
ok('every photo appears on the album page', $shown === count($photos), "$shown of " . count($photos));

// Each photo must actually load, not just be linked.
$loaded = 0;
foreach ($photos as $p) {
    $img = req($BASE . $p['image_path'], $sid);
    if ($img['code'] === 200) { $loaded++; }
}
ok('every photo loads over HTTP', $loaded === count($photos), "$loaded of " . count($photos));

// An unpublished album must not be reachable.
if ($albumId > 0) {
    $db->prepare("UPDATE event_albums SET is_published = 0 WHERE id = :i")->execute([':i' => $albumId]);
    $r = req("$BASE/album/$albumId", $sid);
    ok('an unpublished album is not shown to the public', $r['code'] === 404, 'HTTP ' . $r['code']);
    $r = req("$BASE/events", $sid);
    ok('and it is gone from the Events page', !str_contains($r['body'], htmlspecialchars($title, ENT_QUOTES, 'UTF-8')));
    $db->prepare("UPDATE event_albums SET is_published = 1 WHERE id = :i")->execute([':i' => $albumId]);
}

// A file that is not an image must be refused.
$bad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_not_an_image.png';
file_put_contents($bad, "This is text pretending to be a PNG.\n");
$r = req("$BASE/event-albums/$albumId/edit", $sid);
$token = csrf($r['body']);
$before = (int) $db->query("SELECT COUNT(*) FROM event_album_photos WHERE album_id = $albumId")->fetchColumn();
req("$BASE/event-albums/$albumId/edit", $sid, [
    '_csrf_token' => $token, 'title' => $title, 'event_type' => 'workshop',
    'institute_id' => '0', 'sort_order' => '0', 'is_published' => '1',
], ['photos' => [$bad]]);
$after = (int) $db->query("SELECT COUNT(*) FROM event_album_photos WHERE album_id = $albumId")->fetchColumn();
ok('a text file renamed .png is refused', $after === $before, "$before -> $after");

// Removing a photo takes its file with it.
if ($photos !== []) {
    $victim = $photos[0];
    $path = dirname(__DIR__) . '/public' . $victim['image_path'];
    $r = req("$BASE/event-albums/$albumId/edit", $sid);
    $token = csrf($r['body']);
    req("$BASE/event-albums/$albumId/photos/{$victim['id']}/delete", $sid, ['_csrf_token' => $token]);
    clearstatcache();
    ok('removing a photo deletes its row', (int) $db->query(
        "SELECT COUNT(*) FROM event_album_photos WHERE id = {$victim['id']}")->fetchColumn() === 0);
    ok('and deletes the file behind it', !is_file($path));
}

// Deleting the album takes the rest with it.
$rest = $db->query("SELECT image_path FROM event_album_photos WHERE album_id = $albumId")
           ->fetchAll(PDO::FETCH_COLUMN);
$r = req("$BASE/event-albums/$albumId/edit", $sid);
$token = csrf($r['body']);
req("$BASE/event-albums/$albumId/delete", $sid, ['_csrf_token' => $token]);
ok('the album is gone', (int) $db->query(
    "SELECT COUNT(*) FROM event_albums WHERE id = $albumId")->fetchColumn() === 0);
ok('its photo rows are gone', (int) $db->query(
    "SELECT COUNT(*) FROM event_album_photos WHERE album_id = $albumId")->fetchColumn() === 0);
clearstatcache();
$left = 0;
foreach ($rest as $p) { if (is_file(dirname(__DIR__) . '/public' . $p)) { $left++; } }
ok('no photo files were left behind', $left === 0, "$left still on disk");

foreach ($imgs as $p) { @unlink($p); }
@unlink($bad);
@unlink($sessFile);

echo "\n" . str_repeat('=', 68) . "\n";
echo ($fail === 0 ? "$pass passed, 0 failed\n" : "$pass passed, $fail FAILED\n");
exit($fail === 0 ? 0 : 1);
