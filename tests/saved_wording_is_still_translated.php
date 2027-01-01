<?php

declare(strict_types=1);

/**
 * The home page's first paragraph was in English on the Sinhala site.
 *
 * Saving Website Content wrote the original wording back with differences
 * nobody had typed (a <p>, an encoded apostrophe), so it no longer matched
 * its translation. And the menu bar wrote the teacher's name in the page's
 * dark text colour on a dark bar, on every theme, once the page scrolled.
 *
 * Reads only. Run:  php tests/saved_wording_is_still_translated.php
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/app.php';
require_once $root . '/config/database.php';
require_once $root . '/app/Services/SiteContentService.php';

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};

$same = new ReflectionMethod(App\Services\SiteContentService::class, 'sameWords');
$same->setAccessible(true);
$d = "Classes for Grades {r}. Parents follow their child's progress.";
$p = ['r' => '6 - 11'];
$ask = static fn (string $v): bool => $same->invoke(null, $v, $d, $p);

$ok('a <p> round it', $ask('<p>' . $d . '</p>'));
$ok('an encoded apostrophe', $ask(str_replace("'", '&#039;', $d)));
$ok('a curly apostrophe and a hard space', $ask(str_replace(["'", 'Parents '], ["\u{2019}", 'Parents&nbsp;'], $d)));
$ok('the grades already filled in', $ask(str_replace('{r}', '6 - 11', $d)));
$ok('one word changed is the owner\'s own', !$ask(str_replace('Parents', 'Mothers', $d)));
$ok('bold put in by the owner is kept', !$ask(str_replace('Parents', '<b>Parents</b>', $d)));

$css = (string) file_get_contents($root . '/app/Views/layouts/public.php');
$ok('the scrolled bar never takes the page\'s text colour',
    !preg_match('/\.navbar--liquid-glass\.scrolled \.navbar__(?:brand|toggle)[^{}]*\{\s*color: var\(--text/', $css));
$ok('the yellow Login button keeps dark writing when scrolled',
    str_contains($css, '.navbar--liquid-glass.scrolled .navbar__links > li > a.nav-login { background: #FACC15 !important; color: #0B1B3F !important; }'));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
