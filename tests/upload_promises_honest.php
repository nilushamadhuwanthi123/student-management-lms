<?php
/**
 * Does every upload form promise only what the server can take?
 *
 * Eighteen forms in this app name a size: "up to 35MB", "up to 20 MB".
 * A number larger than the server's own upload_max_filesize or
 * post_max_size is a trap -- PHP discards the request, the person is
 * told something unrelated, and they try the same file again. That is
 * what reached the client as Issue #9.
 *
 * Run this on the server after deploying. Here on a development
 * machine it confirms the promises are consistent; there it says
 * whether the server can keep them.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/config/app.php';
require $root . '/config/csrf.php';

$limit = upload_size_limit();
printf("Upload promises against what this PHP accepts\n");
echo str_repeat('=', 68) . "\n";
printf("  upload_max_filesize = %s\n", ini_get('upload_max_filesize'));
printf("  post_max_size       = %s\n", ini_get('post_max_size'));
printf("  effective limit     = %s\n\n", format_bytes($limit));

$views = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/app/Views', FilesystemIterator::SKIP_DOTS)
);

$promises = [];   // file:line => bytes
foreach ($views as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $lines = file($f->getPathname());
    foreach ($lines as $i => $line) {
        // "up to 35MB", "up to 20 MB", "Max 2MB" -- the sizes a person reads.
        if (preg_match_all('/\b(?:up to|Max|max)\s+(\d+)\s*MB\b/', $line, $m)) {
            foreach ($m[1] as $mb) {
                $promises[] = [
                    'where' => ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                                      str_replace('\\', '/', $f->getPathname())), '/') . ':' . ($i + 1),
                    'mb'    => (int) $mb,
                ];
            }
        }
    }
}

usort($promises, static fn ($a, $b) => $b['mb'] <=> $a['mb']);

$tooBig = array_values(array_filter(
    $promises,
    static fn (array $p): bool => $p['mb'] * 1048576 > $limit
));

printf("  %d size promises found across the forms\n", count($promises));
if ($promises !== []) {
    printf("  the largest is %d MB (%s)\n\n", $promises[0]['mb'], $promises[0]['where']);
}

if ($tooBig === []) {
    echo "  Every promise is within what this server accepts.\n\n";
    echo str_repeat('=', 68) . "\n";
    echo count($promises) . " promises checked, 0 the server cannot keep\n";
    exit(0);
}

echo "  These promise more than this server will accept. A file that size\n";
echo "  is discarded by PHP before any code runs:\n\n";
foreach ($tooBig as $p) {
    printf("    %-56s promises %d MB\n", $p['where'], $p['mb']);
}
printf("\n  Raise upload_max_filesize and post_max_size to at least %dM\n", $promises[0]['mb'] + 5);
echo "  in php.ini (or .user.ini / cPanel's PHP settings), or lower the\n";
echo "  numbers in these forms.\n\n";
echo str_repeat('=', 68) . "\n";
echo count($promises) . " promises checked, " . count($tooBig) . " the server CANNOT keep\n";
exit(1);
