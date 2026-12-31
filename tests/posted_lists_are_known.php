<?php

declare(strict_types=1);

/**
 * public/index.php throws away any posted list it does not know about,
 * because title[]=x used to answer 500 on seventeen forms.
 *
 * The danger of a list of known names is forgetting to add to it: a new
 * form with tags[] would save nothing and say nothing. So this reads
 * every form in the views and every script that builds one, and fails if
 * a field name ending in [ ] is not on the list.
 *
 * Reads files only. Run:  php tests/posted_lists_are_known.php
 */

$root = dirname(__DIR__);
$index = (string) file_get_contents($root . '/public/index.php');
preg_match('/\$_postLists = \[(.*?)\];/s', $index, $m);
preg_match_all("/'([a-z_]+)'/", $m[1] ?? '', $k);
$known = array_merge($k[1], ['status', 'scholarship_type']);   // allowed on their own screens

$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$fail): void {
    echo ($good ? '  ok    ' : '  FAIL  ') . $what . ($good ? '' : '   <- ' . $detail) . "\n";
    $fail += $good ? 0 : 1;
};

$used = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    // A file field lives in $_FILES, which is not touched.
    $src = (string) preg_replace('/<input[^>]*type="file"[^>]*>/s', '', $src);
    preg_match_all('/name=\\\\?["\']([a-z_]+)\[/', $src, $n);
    foreach ($n[1] as $name) { $used[$name][] = basename($f->getPathname()); }
}
unset($used['sections']);   // in the address bar, not posted
unset($used['images']);     // the CMS photo boxes: a file field as well

$ok('the list was found in public/index.php', count($k[1]) > 5);
$ok('the forms were found', count($used) > 8, (string) count($used));
foreach ($used as $name => $where) {
    $ok($name . '[]', in_array($name, $known, true), 'add it to $_postLists: ' . implode(', ', array_unique($where)));
}

echo $fail === 0 ? "\n  all good\n" : "\n  {$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
