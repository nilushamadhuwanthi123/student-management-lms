<?php
/**
 * Does each of today's three changes actually show up on the public page?
 *
 * Not "does the code contain it" -- the setting is written to the
 * database, the real page is fetched over HTTP, and the markup is
 * searched for what should have changed. A test that only reads the
 * source would have passed on the banner-size bug too, which sat
 * unnoticed because the column was never selected.
 */
$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';

$BASE = 'http://localhost/student-management-lms';
$pdo  = Database::connect();
$pass = 0; $fail = 0;

function get(string $url): string {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25]);
    return (string) curl_exec($c);
}
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok      $what\n"; }
    else     { $fail++; echo "  FAILED  $what" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}

// Remember what was there, and put it all back at the end.
$before = $pdo->query("SELECT id, banner_ratio, banner_size FROM institutes ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$beforeContent = [];
foreach (['home_seminar_position', 'contact_instagram_url', 'contact_tiktok_url'] as $k) {
    $s = $pdo->prepare("SELECT content_value FROM site_content WHERE content_key = :k");
    $s->execute([':k' => $k]);
    $beforeContent[$k] = $s->fetchColumn();
}
function putContent(PDO $pdo, string $key, ?string $val): void {
    if ($val === null || $val === false) {
        $pdo->prepare("DELETE FROM site_content WHERE content_key = :k")->execute([':k' => $key]);
        return;
    }
    $pdo->prepare("INSERT INTO site_content (content_key, content_value) VALUES (:k, :v)
                   ON DUPLICATE KEY UPDATE content_value = VALUES(content_value)")
        ->execute([':k' => $key, ':v' => $val]);
}

echo "Issue 3 -- the branch frame shape\n";
echo str_repeat('=', 68) . "\n";
$id = (int) ($before[0]['id'] ?? 0);
check('a branch exists to test with', $id > 0);
if ($id > 0) {
    foreach (['9:16' => 'r-9-16', '3:4' => 'r-3-4', '16:9' => 'r-16-9'] as $ratio => $cls) {
        $pdo->prepare("UPDATE institutes SET banner_ratio = :r WHERE id = :i")
            ->execute([':r' => $ratio, ':i' => $id]);
        $html = get("$BASE/our-classes");
        check("set to $ratio -> the page draws $cls", str_contains($html, $cls),
              'the class never reached the markup');
    }
    // The bug found along the way: the size was never read from the database.
    $pdo->prepare("UPDATE institutes SET banner_size = 'small' WHERE id = :i")->execute([':i' => $id]);
    $html = get("$BASE/our-classes");
    check('banner size "small" now reaches the page as well',
          str_contains($html, 'ts-branch-media--small'));
}

echo "\nIssue 7 -- the social accounts\n";
echo str_repeat('=', 68) . "\n";
putContent($pdo, 'contact_instagram_url', 'https://instagram.com/example');
putContent($pdo, 'contact_tiktok_url', 'https://tiktok.com/@example');
$home = get("$BASE/");
check('Instagram link appears in the menu', str_contains($home, 'instagram.com/example'));
check('TikTok link appears in the menu', str_contains($home, 'tiktok.com/@example'));
check('they are drawn as the compact mark row', str_contains($home, 'nav-social__dot'));
$contact = get("$BASE/contact");
check('both also appear on the contact page', str_contains($contact, 'instagram.com/example')
      && str_contains($contact, 'tiktok.com/@example'));
putContent($pdo, 'contact_instagram_url', '');
$home = get("$BASE/");
check('clearing the address removes the button', !str_contains($home, 'instagram.com/example'));

echo "\nEnhancement 2 -- moving the seminar section\n";
echo str_repeat('=', 68) . "\n";
$positions = ['after_hero', 'after_classes', 'before_faq'];
$offsets = [];
foreach ($positions as $p) {
    putContent($pdo, 'home_seminar_position', $p);
    $html = get("$BASE/");
    $at = strpos($html, 'id="seminars"');
    $offsets[$p] = $at === false ? -1 : $at;
    check("position '$p' renders the page", $html !== '');
}
$present = array_filter($offsets, static fn ($o) => $o >= 0);
if (count($present) >= 2) {
    check('the section really moves (its place in the page changes)',
          count(array_unique($present)) > 1,
          'it landed in the same spot every time');
    check('"after_hero" puts it above "after_classes"',
          ($offsets['after_hero'] ?? PHP_INT_MAX) < ($offsets['after_classes'] ?? -1));
} else {
    echo "  note    no published seminar on the home page, so the strip is empty;\n";
    echo "          position could not be compared. Publish one and re-run.\n";
}

// Put everything back exactly as it was.
foreach ($before as $row) {
    $pdo->prepare("UPDATE institutes SET banner_ratio = :r, banner_size = :s WHERE id = :i")
        ->execute([':r' => $row['banner_ratio'], ':s' => $row['banner_size'], ':i' => $row['id']]);
}
foreach ($beforeContent as $k => $v) { putContent($pdo, $k, $v === false ? null : $v); }
echo "\n  restored every setting this test changed\n";

echo "\n" . str_repeat('=', 68) . "\n";
echo ($fail === 0 ? "$pass passed, 0 failed\n" : "$pass passed, $fail FAILED\n");
exit($fail === 0 ? 0 : 1);
