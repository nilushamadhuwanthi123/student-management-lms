<?php
/**
 * Does every upload decide what a file is by reading it?
 *
 * There are a dozen places a file can come into this system:
 * downloads, album photos, materials, past papers, payment slips,
 * profile photos, seminar covers, ad artwork, hero media, help-desk
 * attachments. Each one writes into a folder the web server can
 * read.
 *
 * A name proves nothing. paper.pdf can be a PHP script, and an
 * extension check alone lets it through. The only honest test is to
 * read the first bytes -- finfo, getimagesize or the like -- and
 * decide from those, then choose the stored extension from what was
 * found rather than from what was sent.
 *
 * This insists every upload path does that. The .htaccess in
 * public/uploads is the backstop and is checked too, but a backstop
 * is not a reason to skip the check: one mistake should not be
 * enough.
 *
 * Usage:  php tests/uploads_check_the_bytes.php [--verbose]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$verbose = in_array('--verbose', array_slice($argv, 1), true);

$pass = 0;
$fail = 0;
function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s\n", $what); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

echo "Every upload decides what a file is by reading it\n";
echo str_repeat('=', 72) . "\n";

/**
 * Reading the bytes, by any of the ways this code does it.
 *
 * Two different techniques are in use and both are sound: finfo and
 * friends ask the system what the file is, and the older services
 * read the first bytes themselves and match them against a table of
 * signatures (%PDF, \x89PNG, \xFF\xD8\xFF). An earlier version of
 * this check only knew the first kind and reported the second as
 * unsafe -- a false alarm that would have sent someone rewriting
 * code that was already right.
 */
const SNIFFS = [
    'finfo',               // new finfo(FILEINFO_MIME_TYPE)
    'mime_content_type',
    'getimagesize',        // only true for an image, but it does read the file
    'exif_imagetype',
    'str_starts_with($head',   // reads the head and matches a signature
    'ALLOWED_UPLOADS',         // the signature table that goes with it
    'self::TYPES',
];

/** Deciding where to put it from what was found, not what was sent. */
const MAPS_EXTENSION = [
    'ALLOWED[',            // a map of mime => extension
    'self::ALLOWED',
    'EXT_BY_MIME',
    'MIME_EXT',
    'self::TYPES',
    'ALLOWED_UPLOADS',
];

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root . '/app', FilesystemIterator::SKIP_DOTS
));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    if (!str_contains($src, 'move_uploaded_file')) { continue; }
    $files[ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                 str_replace('\\', '/', $f->getPathname())), '/')] = $src;
}
ksort($files);

printf("  %d places accept a file\n\n", count($files));

foreach ($files as $short => $src) {
    $sniffs = false;
    foreach (SNIFFS as $needle) {
        if (str_contains($src, $needle)) { $sniffs = true; break; }
    }

    // Does it build the stored name from a type it worked out, or
    // from the name the browser sent? Reading the uploaded name for
    // other reasons (to show it back, to keep the original) is fine;
    // what matters is the extension the file is saved under.
    $fromSentName = (bool) preg_match(
        '/\$stored\s*=[^;]*pathinfo[^;]*PATHINFO_EXTENSION/',
        $src
    );
    $maps = false;
    foreach (MAPS_EXTENSION as $needle) {
        if (str_contains($src, $needle)) { $maps = true; break; }
    }

    ok($short . ' reads the bytes', $sniffs, 'no finfo / getimagesize / exif_imagetype');

    if ($fromSentName && !$maps) {
        ok($short . ' names it from what it found, not what was sent', false,
           'the stored extension comes from the uploaded file name');
    } elseif ($verbose) {
        printf("  --      %s names the stored file from the type it found\n", $short);
    }
}

// ---- the backstop ------------------------------------------------------
echo "\nThe folder itself\n";
$ht = $root . '/public/uploads/.htaccess';
$rules = is_file($ht) ? (string) file_get_contents($ht) : '';
ok('public/uploads refuses to execute code', $rules !== '' && str_contains($rules, 'php'));
ok('and does not list its contents', str_contains($rules, '-Indexes'));

// Nothing executable should already be sitting in there.
$bad = [];
if (is_dir($root . '/public/uploads')) {
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $root . '/public/uploads', FilesystemIterator::SKIP_DOTS
    ));
    foreach ($walk as $f) {
        if (preg_match('/\.(php\d?|phtml|phar|pl|py|cgi|sh|asp|aspx|jsp|htaccess)$/i', $f->getFilename())
            && $f->getFilename() !== '.htaccess') {
            $bad[] = $f->getFilename();
        }
    }
}
ok('and holds nothing that could run', $bad === [], implode(', ', array_slice($bad, 0, 5)));

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
