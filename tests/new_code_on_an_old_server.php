<?php

declare(strict_types=1);

/**
 * New code arrives on a server whose database and uploads are not ready.
 *
 * Both happened on the live site on 1 January 2027: the database had not
 * been updated, so Events, ads and downloads failed; and the folder with
 * the client's photos had been replaced. Every earlier test ran on a
 * database that was already up to date, in a folder that was never moved.
 *
 *  1. In a database of its own, an old one, a half-updated one, one with
 *     no record of what was applied and an empty one all end up the same.
 *  2. In a folder of its own, files come back after the site's folder is
 *     replaced or emptied, and a deleted file stays deleted.
 *
 * Makes and removes the database `<your database>_updtest` and a folder in
 * the system's temp directory. The real ones are not touched. Development
 * only: it needs the right to create a database.
 *
 * Run:  php tests/new_code_on_an_old_server.php
 */

require __DIR__ . '/_crawl_boot.php';

$root = dirname(__DIR__);
defined('BASE_PATH') || define('BASE_PATH', $root);
if (!function_exists('env')) { require_once $root . '/config/app.php'; }
require_once $root . '/app/Services/DatabaseUpdate.php';
require_once $root . '/app/Services/UploadKeeper.php';

use App\Services\DatabaseUpdate;
use App\Services\UploadKeeper;

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $detail === '' ? '' : '   -- ' . $detail);
};

$db = crawl_db();
$own = (string) $db->query('SELECT DATABASE()')->fetchColumn();
$tmp = $own . '_updtest';

/** Every column and index of the database in use. */
$shape = static function () use ($db): array {
    $a = $db->query("SELECT CONCAT(table_name, '.', column_name, ' ', column_type, ' ', is_nullable) FROM information_schema.columns
                      WHERE table_schema = DATABASE() ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    $b = $db->query("SELECT DISTINCT CONCAT(table_name, ' index ', index_name) FROM information_schema.statistics
                      WHERE table_schema = DATABASE() ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);

    return array_merge($a, $b);
};
$fresh = static function () use ($db, $tmp): void {
    $db->exec("DROP DATABASE IF EXISTS `{$tmp}`");
    $db->exec("CREATE DATABASE `{$tmp}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->exec("USE `{$tmp}`");
};

$work = sys_get_temp_dir() . '/lms_keeper_' . bin2hex(random_bytes(4));
$wipe = static function (string $dir) use (&$wipe): void {
    foreach (is_dir($dir) ? array_diff(scandir($dir) ?: [], ['.', '..']) : [] as $x) {
        is_dir("$dir/$x") ? $wipe("$dir/$x") : @unlink("$dir/$x");
    }
    @rmdir($dir);
};

echo "New code on an old server\n" . str_repeat('=', 60) . "\n\nthe database\n";
try {
    $db->query('SELECT 1');
    $all = $root . '/database/migrations';

    $fresh();
    $r = (new DatabaseUpdate($db, $all))->apply();
    $ok('an empty database is built', $r['failed'] === null, (string) $r['error']);
    $want = $shape();

    // The migrations up to 035, which is where the live site was.
    $old = $work . '/old';
    mkdir($old, 0775, true);
    foreach (glob($all . '/*.sql') ?: [] as $f) {
        if (strcmp(substr(basename($f), 0, 3), '035') <= 0) { copy($f, $old . '/' . basename($f)); }
    }
    $cases = [
        'one that stopped at 035' => [],
        'one where somebody added a column by hand' => ["ALTER TABLE institutes ADD COLUMN banner_ratio ENUM('16:9', '4:3', '3:4', '9:16') NOT NULL DEFAULT '16:9' AFTER banner_size"],
        'one with no record of what was applied, and half a change' => ['DROP TABLE schema_migrations', 'ALTER TABLE site_ads ADD COLUMN design_template VARCHAR(32) NULL AFTER image_path'],
    ];
    foreach ($cases as $what => $by) {
        $fresh();
        (new DatabaseUpdate($db, $old))->apply();
        $db->exec("INSERT INTO students (student_id_display, full_name, password_hash, status) VALUES ('ZZ1', 'Kept', 'x', 'active')");
        foreach ($by as $sql) { $db->exec($sql); }
        $u = new DatabaseUpdate($db, $all);
        $needed = $u->needed();
        $r = $u->apply();
        $diff = array_merge(array_diff($want, $shape()), array_diff($shape(), $want));
        $ok($what . ' is noticed', $needed);
        $ok('  and ends up complete', $r['failed'] === null && $diff === [], $r['error'] ?? implode(', ', array_slice($diff, 0, 4)));
        $ok('  with its rows still there', (int) $db->query("SELECT COUNT(*) FROM students WHERE full_name = 'Kept'")->fetchColumn() === 1);
        $ok('  and nothing left to do', !$u->needed() && $u->unrecorded() === []);
    }
} catch (Throwable $e) {
    $ok('the database part ran', false, $e->getMessage());
} finally {
    $db->exec("DROP DATABASE IF EXISTS `{$tmp}`");
    $db->exec("USE `{$own}`");
}

echo "\nthe uploads\n";
try {
    $site = $work . '/site';
    $make = static function (string $rel, string $text) use ($site): void {
        @mkdir(dirname($site . $rel), 0775, true);
        file_put_contents($site . $rel, $text);
    };
    $has = static fn (string $rel): bool => is_file($site . $rel);
    $photos = [];
    foreach (range(1, 6) as $i) { $photos[] = "/public/uploads/hero-media/p{$i}.jpg"; }
    foreach ($photos as $p) { $make($p, "photo $p"); }
    $make('/storage/uploads/attachments/slip.pdf', 'slip');
    // Each request is its own object, and the last one has let go of its lock.
    $named = array_fill_keys(array_map('basename', $photos), true) + ['slip.pdf' => true];   // what the database would say
    $k = static function () use ($site, $work, &$named): UploadKeeper {
        return new UploadKeeper($site, $work . '/copy', static fn (): array => $named);
    };

    $k()->arrive();
    $ok('the first visit makes the second copy', is_file($work . '/copy/public/hero-media/p1.jpg') && is_file($work . '/copy/private/attachments/slip.pdf'));
    $ok('a web server is told not to show it', is_file($work . '/copy/.htaccess'));
    $ok('it is outside the folder a deployment replaces', !str_starts_with((string) (new UploadKeeper($root, ''))->folder(), $root . '/'));
} catch (Throwable $e) {
    $ok('the uploads part ran', false, $e->getMessage());
}

try {
    $wipe($site);
    mkdir($site, 0775, true);
    $k()->arrive();
    $ok('the folder is replaced: every photo is back', array_filter($photos, $has) === $photos);
    $ok('and the private files', $has('/storage/uploads/attachments/slip.pdf'));

    foreach ($photos as $p) { unlink($site . $p); }
    $k()->missed("/uploads/hero-media/p1.jpg");
    $ok('the folder is emptied: asking for one photo brings them all back', array_filter($photos, $has) === $photos);

    foreach ($photos as $p) { unlink($site . $p); }
    $k()->copyNew();
    $ok('emptied, and then somebody uploads: they still come back', array_filter($photos, $has) === $photos);

    // The office deletes an album: most of the photos, rows and files both.
    foreach (array_slice($photos, 0, 5) as $p) { unlink($site . $p); unset($named[basename($p)]); }
    $k()->copyNew();
    $k()->missed('/uploads/hero-media/p1.jpg');
    $ok('five photos deleted together by the office stay deleted', array_filter($photos, $has) === [5 => $photos[5]]);
    $ok('but are kept aside for thirty days', is_file($work . '/copy/deleted/public/hero-media/p1.jpg'));

    // Every column that names a file has to be on the keeper's list, or its
    // files would be taken for deleted ones.
    $list = (new ReflectionClass(UploadKeeper::class))->getConstant('NAMED_IN');
    $unlisted = [];
    foreach ($db->query("SELECT table_name t, column_name c FROM information_schema.columns WHERE table_schema = DATABASE()
                          AND (column_name LIKE '%\\_path' OR column_name LIKE '%photo' OR column_name = 'cover_image_url')") as $r) {
        if (!in_array($r['c'], $list[$r['t']] ?? [], true)) { $unlisted[] = $r['t'] . '.' . $r['c']; }
    }
    $ok('every column that names a file is known to the keeper', $unlisted === [], implode(', ', $unlisted));
} finally {
    $wipe($work);
}

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
