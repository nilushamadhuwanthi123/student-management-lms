<?php

declare(strict_types=1);

/**
 * From the full audit: what broke on another kind of server, and what broke
 * when somebody typed something nobody expected.
 *
 * Changes nothing. Run:  php tests/typed_wrong_and_other_servers.php
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/app.php';
require_once $root . '/config/database.php';

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};
$read = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);

$db = Database::connect();
$mode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$ok('the site does not run in the mode that refuses its reports', !str_contains($mode, 'ONLY_FULL_GROUP_BY'));
$ok('and asks for that itself, whatever the server does', str_contains($read('config/database.php'), "REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', '')"));

require_once $root . '/app/Middleware/RateLimiter.php';
$limiter = new App\Middleware\RateLimiter();
try {
    $long = 'login_' . str_repeat('9', 5000);
    $limiter->incrementAttempts($long);
    $limiter->checkRateLimit($long, 5, 15);
    $limiter->clearAttempts($long);
    $ok('a login ID of 5000 letters does not break the login page', true);
} catch (Throwable $e) {
    $ok('a login ID of 5000 letters does not break the login page', false);
}
$front = $read('public/index.php');
$ok('what the database cannot hold sends the person back with a reason', str_contains($front, '1406') && str_contains($front, 'Something you typed is too long'));

// ---- a server that refuses a word its column does not know ------------
// Publishing a recording, or changing a class's hall, was saved and then
// reported as a failure there.
preg_match("/source_type\s+ENUM\(([^)]*)\)/", $read('database/migrations/006_calendar.sql'), $known);
preg_match_all("/notifyOnce\(\s*'([a-z_]+)'/", $read('app/Services/AnnouncementService.php'), $used);
$strange = array_filter($used[1], static fn (string $w): bool => !str_contains($known[1] ?? '', "'{$w}'"));
$ok('what is announced has a name the table knows', $used[1] !== [] && $strange === []);
$ok('a class that changed is announced as one too', !str_contains($read('app/Controllers/ClassController.php'), "'class_update'"));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
