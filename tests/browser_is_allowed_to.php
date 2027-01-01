<?php

declare(strict_types=1);

/**
 * The headers the site sends tell the browser what to refuse. They refused
 * three things the site itself offers: the camera at the attendance desk,
 * the YouTube video on the home page, and a poster or video given as a link.
 * Nothing in the page's own code was wrong, so nothing showed it.
 *
 * Reads only. Run:  php tests/browser_is_allowed_to.php
 */

$root = dirname(__DIR__);
$h = (string) file_get_contents($root . '/app/Middleware/SecurityHeaders.php');
$read = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};
$rule = static fn (string $name): string => preg_match('/"' . $name . ' ([^;]*);/', $h, $m) === 1 ? $m[1] : '';

$ok('the attendance desk may use the camera', !str_contains($read('app/Views/attendance/terminal.php'), 'getUserMedia') || str_contains($h, 'camera=(self)'));
$ok('nobody may use the microphone or the location', str_contains($h, 'microphone=(), geolocation=()'));
preg_match_all("#frame\\.src = '(https://[^/']+)#", $read('app/Views/public/_video-strip.php'), $frames);
foreach (array_unique($frames[1]) as $host) { $ok("the home page may show {$host}", str_contains($rule('frame-src'), $host)); }
$ok('a branch map may be shown', str_contains($rule('frame-src'), 'https://www.google.com'));
$ok('a poster given as a link may be shown', str_contains($rule('img-src'), 'https:'));
$ok('a video given as a link may play', str_contains($rule('media-src'), 'https:'));
$ok('scripts from other sites are still refused', !preg_match('/ https:(\s|;|$)/', $rule('script-src')) && !str_contains($rule('script-src'), '*'));
$ok('the site cannot be put inside another one', str_contains($h, "frame-ancestors 'self'"));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
