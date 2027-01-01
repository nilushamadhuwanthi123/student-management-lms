<?php
/**
 * Downloads: many files at once, and folders inside folders.
 *
 * The client asked for both -- to put a lot of files up in one go
 * instead of sharing each from Drive, and for more structure than a
 * single flat folder. This walks the whole way through: upload
 * several files together into a nested folder, see them appear on the
 * public page under the right headings, download one and check the
 * bytes are the bytes that went up, check a deactivated file stops
 * being reachable, check a file of a kind that is not allowed is
 * refused, and check deleting an item takes its file off the disk.
 *
 * Everything it creates is removed at the end, files included.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$made = [];

function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version,1) cv
       FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($u === false) { fwrite(STDERR, "No active super admin.\n"); exit(2); }

$sid = 'dl' . bin2hex(random_bytes(9));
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

function req(string $url, string $sid, ?array $post = null, array $files = []): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 90, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ];
    if ($post !== null) {
        foreach ($files as $field => $path) { $post[$field] = new CURLFile($path); }
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $files === [] ? http_build_query($post) : $post;
    }
    curl_setopt_array($ch, $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body, 'type' => $type];
}

/** Just the headers, for checking how a file is handed over. */
function reqHead(string $url, string $sid): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false,
        CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid,
        CURLOPT_WRITEFUNCTION => static fn ($c, $d) => strlen($d),
        CURLOPT_HEADERFUNCTION => static function ($c, $h) use (&$head) { $head .= $h; return strlen($h); },
    ]);
    $head = '';
    curl_exec($ch);
    curl_close($ch);

    return $head;
}


/**
 * The names inside a stored zip, read from its local headers.
 *
 * @return list<string>
 */
function zipNames(string $zip): array
{
    $names = [];
    $at = 0;
    while (($at = strpos($zip, "PK\x03\x04", $at)) !== false) {
        $h = unpack('vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnamelen/vextralen',
                    substr($zip, $at + 4, 26));
        if ($h === false) { break; }
        $names[] = substr($zip, $at + 30, (int) $h['namelen']);
        $at += 30 + (int) $h['namelen'] + (int) $h['extralen'] + (int) $h['csize'];
    }

    return $names;
}

/** The contents of one entry, by the end of its name. */
function zipRead(string $zip, string $endsWith): ?string
{
    $at = 0;
    while (($at = strpos($zip, "PK\x03\x04", $at)) !== false) {
        $h = unpack('vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnamelen/vextralen',
                    substr($zip, $at + 4, 26));
        if ($h === false) { return null; }
        $name = substr($zip, $at + 30, (int) $h['namelen']);
        $start = $at + 30 + (int) $h['namelen'] + (int) $h['extralen'];
        if (str_ends_with($name, $endsWith)) {
            return substr($zip, $start, (int) $h['csize']);
        }
        $at = $start + (int) $h['csize'];
    }

    return null;
}

function tokenOf(string $html): string
{
    return preg_match('/name="_csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

echo "Downloads: many files at once, and folders inside folders\n";
echo str_repeat('=', 72) . "\n";

$before = (int) $db->query("SELECT COUNT(*) FROM site_downloads")->fetchColumn();
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzdl' . bin2hex(random_bytes(4));
@mkdir($tmp);

// Three real files of three kinds, with contents we can recognise.
$pdfBytes = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$pngBytes = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
);
$txtBytes = "Grade 11 revision notes, term one.\nThis line proves the bytes came back.\n";

file_put_contents("$tmp/Paper 2024 - Term 1.pdf", $pdfBytes);
file_put_contents("$tmp/diagram.png", $pngBytes);
file_put_contents("$tmp/notes.txt", $txtBytes);

$manage = req("$BASE/downloads/manage", $sid);
ok('the manage page opens', $manage['code'] === 200, 'HTTP ' . $manage['code']);
ok('it offers more than one file at a time', str_contains($manage['body'], 'name="files[]"')
   && str_contains($manage['body'], 'multiple'));
ok('and still offers a link for a whole Drive folder', str_contains($manage['body'], 'name="drive_url"'));

$tok = tokenOf($manage['body']);
ok('it carries a CSRF token', $tok !== '');

// ---- three files at once, into a folder three deep -------------------
echo "\nThree files at once, into Grade 11 / Science / 1st Term\n";
$folder = 'ZZ Test Grade 11/Science/1st Term';

$ch = curl_init("$BASE/downloads/manage");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 90,
    CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        '_csrf_token' => $tok,
        'category'    => $folder,
        'title'       => '',
        'sort_order'  => '0',
        'is_active'   => '1',
        'files[0]'    => new CURLFile("$tmp/Paper 2024 - Term 1.pdf"),
        'files[1]'    => new CURLFile("$tmp/diagram.png"),
        'files[2]'    => new CURLFile("$tmp/notes.txt"),
    ],
]);
$up = (string) curl_exec($ch);
curl_close($ch);

$rows = $db->prepare("SELECT * FROM site_downloads WHERE category = :c ORDER BY sort_order, id");
$rows->execute([':c' => $folder]);
$rows = $rows->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) { $made[] = (int) $r['id']; }

ok('all three went up in one go', count($rows) === 3, count($rows) . ' added');

$titles = array_column($rows, 'title');
ok('each is named after its own file, not all the same',
   count(array_unique($titles)) === count($titles), implode(' | ', $titles));
ok('the name is tidied, without the extension',
   in_array('Paper 2024   Term 1', $titles, true) || in_array('Paper 2024 - Term 1', $titles, true)
   || in_array('Paper 2024   Term 1', array_map('trim', $titles), true),
   implode(' | ', $titles));

$kinds = array_column($rows, 'mime');
sort($kinds);
ok('each is stored with what it really is',
   $kinds === ['application/pdf', 'image/png', 'text/plain'], implode(', ', $kinds));

$onDisk = 0;
foreach ($rows as $r) {
    if (is_file($root . '/public' . $r['file_path'])) { $onDisk++; }
}
ok('all three files are on the disk', $onDisk === 3, "$onDisk of 3");

ok('none of them is holding a link as well',
   count(array_filter($rows, static fn ($r) => $r['drive_url'] !== null)) === 0);

// ---- the public page --------------------------------------------------
echo "\nWhat a visitor sees\n";
$pub = req("$BASE/downloads", $sid);
ok('the Downloads page opens', $pub['code'] === 200, 'HTTP ' . $pub['code']);
ok('the top folder is there', str_contains($pub['body'], 'ZZ Test Grade 11'));
ok('the folder inside it is there', str_contains($pub['body'], 'Science'));
ok('and the one inside that', str_contains($pub['body'], '1st Term'));

$txtRow = null;
foreach ($rows as $r) { if ($r['mime'] === 'text/plain') { $txtRow = $r; } }
ok('an uploaded file is offered by this site, not by a link elsewhere',
   $txtRow !== null && str_contains($pub['body'], '/downloads/' . (int) $txtRow['id'] . '/file'));
ok('and says how big it is before anyone taps it',
   (bool) preg_match('/ts-dl-item__meta/', $pub['body']));

// ---- downloading one --------------------------------------------------
echo "\nDownloading one\n";
$got = req($BASE . '/downloads/' . (int) $txtRow['id'] . '/file', $sid);
ok('the file comes down', $got['code'] === 200, 'HTTP ' . $got['code']);
ok('and the bytes are the bytes that went up', $got['body'] === $txtBytes);

// ---- opening versus saving --------------------------------------------
echo "\nOpening a paper, and saving one\n";
$pdfRow = null;
foreach ($rows as $r) { if ($r['mime'] === 'application/pdf') { $pdfRow = $r; } }

$opened = reqHead($BASE . '/downloads/' . (int) $pdfRow['id'] . '/file', $sid);
ok('tapping a paper opens it to read',
   str_contains(strtolower($opened), 'content-disposition: inline'),
   trim(strstr($opened, 'Content-Disposition') ?: 'no disposition'));

$saved = reqHead($BASE . '/downloads/' . (int) $pdfRow['id'] . '/file?download=1', $sid);
ok('and the save button sends it as a file to keep',
   str_contains(strtolower($saved), 'content-disposition: attachment'),
   trim(strstr($saved, 'Content-Disposition') ?: 'no disposition'));

$docLike = reqHead($BASE . '/downloads/' . (int) $txtRow['id'] . '/file', $sid);
ok('a kind the browser can show is still shown',
   str_contains(strtolower($docLike), 'inline'));

ok('the page offers a way to save without opening',
   str_contains($pub['body'], 'data-save='));

// ---- the whole folder in one go ---------------------------------------
echo "\nThe whole folder in one zip\n";
ok('the page offers it', str_contains($pub['body'], 'folder.zip?path='));

$zip = req($BASE . '/downloads/folder.zip?path=' . rawurlencode($folder), $sid);
ok('the zip comes down', $zip['code'] === 200, 'HTTP ' . $zip['code']);
ok('and is really a zip', str_starts_with($zip['body'], "PK"), bin2hex(substr($zip['body'], 0, 2)));

// Read the zip without the zip extension, which this XAMPP does not
// load -- the same reason the application writes one by hand.
$inside = zipNames($zip['body']);
$readBack = zipRead($zip['body'], 'notes.txt');

ok('it holds every file in the folder', count($inside) >= 3, implode(', ', $inside));
ok('and the bytes inside are the bytes that went up', $readBack === $txtBytes);

// A parent folder must bring the folders under it too.
$parentZip = req($BASE . '/downloads/folder.zip?path=' . rawurlencode('ZZ Test Grade 11'), $sid);
ok('asking for the top folder brings everything below it',
   $parentZip['code'] === 200 && str_starts_with($parentZip['body'], 'PK'),
   'HTTP ' . $parentZip['code']);

$nested = zipNames($parentZip['body']);
ok('and keeps the folder names inside the zip',
   count(array_filter($nested, static fn ($n) => str_contains($n, '/'))) > 0,
   implode(', ', array_slice($nested, 0, 4)));

$nowhere = req($BASE . '/downloads/folder.zip?path=' . rawurlencode('ZZ No Such Folder'), $sid);
ok('a folder that does not exist is a plain 404', $nowhere['code'] === 404, 'HTTP ' . $nowhere['code']);

// ---- switched off means gone -----------------------------------------
echo "\nA file that is switched off\n";
$page = req("$BASE/downloads/manage", $sid);
req($BASE . '/downloads/' . (int) $txtRow['id'] . '/toggle', $sid, ['_csrf_token' => tokenOf($page['body'])]);
$hidden = req($BASE . '/downloads/' . (int) $txtRow['id'] . '/file', '');
ok('stops being reachable at once', $hidden['code'] === 404, 'HTTP ' . $hidden['code']);
$mine = req($BASE . '/downloads/' . (int) $txtRow['id'] . '/file', $sid);
ok('but the office can still open it to check it', $mine['code'] === 200, 'HTTP ' . $mine['code']);

$page = req("$BASE/downloads/manage", $sid);
req($BASE . '/downloads/' . (int) $txtRow['id'] . '/toggle', $sid, ['_csrf_token' => tokenOf($page['body'])]);
$backOn = req($BASE . '/downloads/' . (int) $txtRow['id'] . '/file', $sid);
ok('and comes back when switched on again', $backOn['code'] === 200, 'HTTP ' . $backOn['code']);

// ---- a kind of file that must not go up ------------------------------
echo "\nA file that must not go up\n";
file_put_contents("$tmp/sneaky.pdf", "<?php echo 'hello'; ?>\n");
$countBefore = (int) $db->query("SELECT COUNT(*) FROM site_downloads")->fetchColumn();
$page = req("$BASE/downloads/manage", $sid);
$ch = curl_init("$BASE/downloads/manage");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
    CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        '_csrf_token' => tokenOf($page['body']),
        'category' => $folder, 'title' => '', 'sort_order' => '0', 'is_active' => '1',
        'files[0]' => new CURLFile("$tmp/sneaky.pdf"),
    ],
]);
$refusedBody = (string) curl_exec($ch);
curl_close($ch);
$countAfter = (int) $db->query("SELECT COUNT(*) FROM site_downloads")->fetchColumn();

ok('a PHP file named .pdf is refused on its contents, not its name',
   $countAfter === $countBefore, "$countBefore -> $countAfter");
ok('and the office is told why',
   str_contains($refusedBody, 'cannot go up here') || str_contains($refusedBody, 'text/x-php')
   || str_contains($refusedBody, 'text/plain'));

// ---- one at a time still works, with a typed title --------------------
echo "\nOne file, with a title typed by the office\n";
$page = req("$BASE/downloads/manage", $sid);
$ch = curl_init("$BASE/downloads/manage");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
    CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        '_csrf_token' => tokenOf($page['body']),
        'category' => $folder, 'title' => 'ZZ Model Paper', 'sort_order' => '9', 'is_active' => '1',
        'files[0]' => new CURLFile("$tmp/diagram.png"),
    ],
]);
curl_exec($ch);
curl_close($ch);

$one = $db->prepare("SELECT * FROM site_downloads WHERE title = 'ZZ Model Paper' LIMIT 1");
$one->execute();
$one = $one->fetch(PDO::FETCH_ASSOC);
ok('the typed title is kept', $one !== false);
if ($one !== false) { $made[] = (int) $one['id']; }

// ---- a link still works -----------------------------------------------
echo "\nA link still works\n";
$page = req("$BASE/downloads/manage", $sid);
req("$BASE/downloads/manage", $sid, [
    '_csrf_token' => tokenOf($page['body']),
    'title' => 'ZZ Drive folder', 'category' => $folder,
    'drive_url' => 'https://drive.google.com/drive/folders/zztest',
    'sort_order' => '20', 'is_active' => '1',
]);
$link = $db->query("SELECT * FROM site_downloads WHERE title = 'ZZ Drive folder' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok('a link item is still added', $link !== false);
ok('and holds no file', $link !== false && $link['file_path'] === null);
if ($link !== false) { $made[] = (int) $link['id']; }

// ---- deleting takes the file with it ----------------------------------
echo "\nDeleting an item\n";
$doomed = $rows[0];
$doomedPath = $root . '/public' . $doomed['file_path'];
ok('its file is on the disk to begin with', is_file($doomedPath));
$page = req("$BASE/downloads/manage", $sid);
req($BASE . '/downloads/' . (int) $doomed['id'] . '/delete', $sid, ['_csrf_token' => tokenOf($page['body'])]);
clearstatcache();
ok('and is gone from the disk afterwards', !is_file($doomedPath));
$made = array_values(array_filter($made, static fn ($id) => $id !== (int) $doomed['id']));

// ---- a folder is renamed, moved and taken away ------------------------
echo "\nChanging the folders\n";
require_once $root . '/app/Services/DownloadService.php';
$folders = new \App\Services\DownloadService($db);
foreach (['ZZA', 'ZZA/One', 'ZZA/One/Two', 'ZZAB'] as $c) {
    $db->prepare("INSERT INTO site_downloads (title, category, drive_url, is_active, sort_order, created_at, updated_at) VALUES ('ZZ move', :c, 'https://example.invalid/', 0, 0, NOW(), NOW())")->execute([':c' => $c]);
}
$shape = static fn (): string => implode(' | ', $db->query("SELECT COALESCE(category, '-') FROM site_downloads WHERE title = 'ZZ move' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$folders->moveFolder('ZZA', 'ZZC');
ok('renamed with all that is in it, and not the one beside it', $shape() === 'ZZC | ZZC/One | ZZC/One/Two | ZZAB', $shape());
$folders->moveFolder('ZZC/One', 'ZZAB/One');
ok('moved into another folder', $shape() === 'ZZC | ZZAB/One | ZZAB/One/Two | ZZAB', $shape());
$folders->moveFolder('ZZAB/One', 'ZZAB');
ok('taken away, its files one level up', $shape() === 'ZZC | ZZAB | ZZAB/Two | ZZAB', $shape());
$refused = 0;
foreach ([['ZZAB', 'ZZAB/In'], ['', 'ZZX'], ['ZZNOT', 'ZZX'], ['ZZAB', str_repeat('x', 300)]] as [$from, $to]) {
    try { $folders->moveFolder($from, $to); } catch (\InvalidArgumentException) { $refused++; }
}
ok('inside itself, unnamed, unknown or too long is refused', $refused === 4 && $shape() === 'ZZC | ZZAB | ZZAB/Two | ZZAB', $shape());
$db->exec("DELETE FROM site_downloads WHERE title = 'ZZ move'");

// ---- put everything back ----------------------------------------------
echo "\nCleaning up\n";
foreach ($made as $id) {
    $r = $db->prepare("SELECT file_path FROM site_downloads WHERE id = :i");
    $r->execute([':i' => $id]);
    $fp = (string) ($r->fetchColumn() ?: '');
    $db->prepare("DELETE FROM site_downloads WHERE id = :i")->execute([':i' => $id]);
    if ($fp !== '' && str_starts_with($fp, '/uploads/downloads/') && is_file($root . '/public' . $fp)) {
        @unlink($root . '/public' . $fp);
    }
}
$db->prepare("DELETE FROM site_downloads WHERE category = :c")->execute([':c' => $folder]);

foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); }
@rmdir($tmp);
@unlink($sessFile);

$end = (int) $db->query("SELECT COUNT(*) FROM site_downloads")->fetchColumn();
ok('the downloads list is exactly as it was', $end === $before, "$before -> $end");

$leftOver = glob($root . '/public/uploads/downloads/dl_' . date('Ymd') . '_*') ?: [];
ok('no test file is left in the uploads folder', $leftOver === [],
   count($leftOver) . ' left');

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
