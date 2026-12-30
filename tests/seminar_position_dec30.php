<?php
/**
 * The seminar strip only exists on the home page when a seminar is
 * published, so the position test had nothing to measure. This makes a
 * throwaway seminar, measures where the strip lands for each setting,
 * and deletes it again -- a position test that never sees the section
 * move is not a test.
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
function putContent(PDO $pdo, string $key, ?string $val): void {
    if ($val === null || $val === false) {
        $pdo->prepare("DELETE FROM site_content WHERE content_key = :k")->execute([':k' => $key]);
        return;
    }
    $pdo->prepare("INSERT INTO site_content (content_key, content_value) VALUES (:k, :v)
                   ON DUPLICATE KEY UPDATE content_value = VALUES(content_value)")
        ->execute([':k' => $key, ':v' => $val]);
}

$s = $pdo->prepare("SELECT content_value FROM site_content WHERE content_key = 'home_seminar_position'");
$s->execute();
$beforePos = $s->fetchColumn();

echo "Enhancement 2 -- does the seminar section actually move?\n";
echo str_repeat('=', 68) . "\n";

$title = 'ZZ position probe ' . bin2hex(random_bytes(3));
$pdo->prepare(
    "INSERT INTO seminars (title, description, event_date, venue, status, show_on_website,
                           target_scope, created_at, updated_at)
     VALUES (:t, 'temporary row created by a test', DATE_ADD(CURDATE(), INTERVAL 20 DAY),
             'Test Hall', 'published', 1, 'all', NOW(), NOW())"
)->execute([':t' => $title]);
$newId = (int) $pdo->lastInsertId();
check('a published seminar exists for the test', $newId > 0);

$offsets = [];
foreach (['after_hero', 'after_how', 'after_classes', 'before_faq'] as $p) {
    putContent($pdo, 'home_seminar_position', $p);
    $html = get("$BASE/");
    $at = strpos($html, 'id="seminars"');
    $offsets[$p] = $at === false ? -1 : $at;
    check("'$p' puts the section on the page", $at !== false,
          'the strip did not render at all');
}

$seen = array_filter($offsets, static fn ($o) => $o >= 0);
check('the section lands in a different place for each setting',
      count(array_unique($seen)) === count($seen),
      'two settings produced the same position: ' . json_encode($offsets));
check('the order is the order the settings promise',
      ($offsets['after_hero'] ?? PHP_INT_MAX) < ($offsets['after_how'] ?? -1)
      && ($offsets['after_how'] ?? PHP_INT_MAX) < ($offsets['after_classes'] ?? -1)
      && ($offsets['after_classes'] ?? PHP_INT_MAX) < ($offsets['before_faq'] ?? -1),
      json_encode($offsets));

// The heading the client asked to be renamed.
putContent($pdo, 'home_seminar_position', 'after_classes');
$html = get("$BASE/");
check('the home page heading no longer says "Upcoming Seminars"',
      !str_contains($html, 'Upcoming Seminars'));
check('the seminar itself is shown', str_contains($html, htmlspecialchars($title, ENT_QUOTES, 'UTF-8')));

$pdo->prepare("DELETE FROM seminars WHERE id = :i")->execute([':i' => $newId]);
putContent($pdo, 'home_seminar_position', $beforePos === false ? null : $beforePos);
$after = $pdo->prepare("SELECT COUNT(*) FROM seminars WHERE id = :i");
$after->execute([':i' => $newId]);
check('the test seminar was removed again', (int) $after->fetchColumn() === 0);

echo "\n" . str_repeat('=', 68) . "\n";
echo ($fail === 0 ? "$pass passed, 0 failed\n" : "$pass passed, $fail FAILED\n");
exit($fail === 0 ? 0 : 1);
