<?php

declare(strict_types=1);

/**
 * On a phone, tables squeezed names down to one letter a line, the add-a-
 * question form covered the questions, and an album said ":n photos".
 * In the last days of a month the month lists lost February.
 *
 * Reads only. Run:  php tests/words_stay_whole.php
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/lang.php';

$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $more = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $more === '' ? '' : '   -- ' . $more);
};
$read = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);

$css = $read('public/assets/css/style.css');
$ok('the page area does not cut words anywhere', !preg_match('/\.admin-main\s*\{[^}]*overflow-wrap:\s*anywhere/', $css));
$ok('a list and its form go one under the other on a phone', (bool) preg_match('/max-width:\s*900px\)\s*\{\s*\.two-col/', $css));
$ok('the question builder uses that', str_contains($read('app/Views/quizzes/show.php'), 'class="two-col"'));

// Every t()/te() call with values has to name them the way t() fills them.
$wrong = [];
$months = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') { continue; }
    $code = (string) file_get_contents($file->getPathname());
    if (preg_match_all("/\\bte?\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*\\[\\s*'(\\w+)'\\s*=>/", $code, $m, PREG_SET_ORDER)) {
        foreach ($m as $c) {
            if (!str_contains($c[1], '{' . $c[2] . '}')) { $wrong[] = basename($file->getPathname()) . ': ' . $c[1]; }
        }
    }
    if (preg_match('/strtotime\("-\{\$\w+\} months?"\)/', $code)) { $months[] = basename($file->getPathname()); }
}
$ok('every value in a sentence is filled in', $wrong === [], implode(' | ', array_slice($wrong, 0, 5)));
$ok('month lists count from the first of the month', $months === [], implode(', ', $months));

// 31 March: "-1 month" is 3 March.
$list = [];
for ($i = 0; $i < 3; $i++) { $list[] = date('Y-m', strtotime("first day of -{$i} month", strtotime('2027-03-31'))); }
$ok('on 31 March the list still has February', $list === ['2027-03', '2027-02', '2027-01'], implode(' ', $list));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
