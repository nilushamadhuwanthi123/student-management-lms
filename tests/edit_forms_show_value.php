<?php
/**
 * Does every Edit form show back the value that is already saved?
 *
 * A field that saves perfectly but comes back blank the next time the
 * form is opened looks, to the person using it, exactly like a value
 * that refused to update. They type it again, save again, and see it
 * empty again. Nothing errors.
 *
 * The check is on the markup: a field on an Edit page must print the
 * record's value -- a value attribute for a text box, a selected
 * option for a dropdown, a checked attribute for a tick box. A field
 * whose value is a constant, or has no value at all, is reported.
 */
declare(strict_types=1);

$root = dirname(__DIR__);

/** Fields that are blank on purpose every time the form is opened. */
const BLANK_ON_PURPOSE = [
    '_csrf_token',        // a fresh one each time, by design
    '_method',
    'password', 'password_confirm', 'new_password', 'current_password',
    'confirm_password',
    'photo', 'profile_photo', 'media', 'file', 'files', 'files[]',
    'cover', 'cover_image', 'attachment', 'slip', 'image', 'photos',
    'photos[]', 'banner', 'video', 'document',
    'q', 'search', 'reason', 'note', 'message', 'comment', 'remark',
    // Ticked to take the branch photo or video off: something to do, not
    // something saved.
    'remove_photo', 'remove_video',
];

$pass = 0;
$fail = 0;
$skipped = 0;
$reports = [];

/**
 * Replace every PHP block with a marker that holds no angle brackets.
 *
 * A tag like <input value="<?= $x ?>"> contains a ">" inside it, so
 * reading the tag up to the first ">" cuts it in half and hides the
 * value. With the PHP blocks reduced to markers, each tag can be read
 * whole, and the marker still says what the block was doing.
 */
function mark_php_blocks(string $src): string
{
    return (string) preg_replace_callback('/<\?.*?\?>/s', static function (array $m): string {
        $body = $m[0];
        $flags = 'E';                                       // echoes something
        if (stripos($body, 'checked') !== false)  { $flags .= 'C'; }
        if (stripos($body, 'selected') !== false) { $flags .= 'S'; }

        return '{{PHP' . $flags . '}}';
    }, $src);
}

/** Is this field's markup printing something from the record? */
function prints_a_value(string $tag, string $block): bool
{
    if (preg_match('/value\s*=\s*"[^"]*\{\{PHP/i', $tag)) { return true; }
    if (str_contains($tag, '{{PHPEC}}') || preg_match('/\{\{PHP\w*C\w*\}\}/', $tag)) { return true; }
    if (preg_match('/\{\{PHP\w*S\w*\}\}/', $block)) { return true; }
    if (preg_match('/<textarea[^>]*>\s*\{\{PHP/i', $block)) { return true; }

    return false;
}

$editViews = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/app/Views', FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    if (!preg_match('/edit\.php$/', $f->getFilename())) { continue; }
    $editViews[] = $f->getPathname();
}
sort($editViews);

echo "Does every Edit form show the value that is already saved?\n";
echo str_repeat('=', 72) . "\n";
printf("  %d Edit forms\n\n", count($editViews));

foreach ($editViews as $view) {
    $raw = (string) file_get_contents($view);
    $src = mark_php_blocks($raw);

    // Some rows are built in JavaScript as the person ticks classes.
    // Those carry their own "checked" and "selected" in JS, which this
    // check cannot read, so blank out the script blocks and count what
    // was set aside rather than reporting it as empty.
    $inScript = 0;
    $src = (string) preg_replace_callback(
        '/<script\b.*?<\/script>/is',
        static function (array $m) use (&$inScript): string {
            $inScript += preg_match_all('/\bname\s*=\s*[\'"][^\'"]+[\'"]/', $m[0]);

            return str_repeat("\n", substr_count($m[0], "\n"));
        },
        $src
    );
    $skipped += $inScript;
    $short = ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                   str_replace('\\', '/', $view)), '/');

    // Every field with a name, and the markup around it.
    if (!preg_match_all(
        '/<(input|select|textarea)\b[^>]*\bname\s*=\s*"([^"]+)"[^>]*>/is',
        $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE
    )) {
        continue;
    }

    $blank = [];
    foreach ($m as $hit) {
        $tag  = $hit[0][0];
        $kind = strtolower($hit[1][0]);
        $name = $hit[2][0];
        $at   = (int) $hit[0][1];

        $base = preg_replace('/\[.*$/', '', $name);
        if (in_array($base, BLANK_ON_PURPOSE, true)) { continue; }
        if (preg_match('/^(hidden)$/i', (string) (preg_match('/type\s*=\s*"(\w+)"/i', $tag, $tm) ? $tm[1] : ''))) {
            continue;   // a hidden field carries an id, not a value to read
        }
        if (preg_match('/type\s*=\s*"(submit|button|reset|file)"/i', $tag)) { continue; }

        // For a select or textarea, look at the whole element.
        $block = $tag;
        if ($kind === 'select' || $kind === 'textarea') {
            $close = stripos($src, '</' . $kind, $at);
            if ($close !== false) { $block = substr($src, $at, $close - $at + 12); }
        }

        if (!prints_a_value($tag, $block)) {
            $line = substr_count(substr($src, 0, $at), "\n") + 1;
            $blank[] = ['name' => $name, 'kind' => $kind, 'line' => $line];
        }
    }

    if ($blank === []) {
        $pass++;
        continue;
    }
    $fail++;
    $reports[] = ['view' => $short, 'fields' => $blank];
}

foreach ($reports as $r) {
    echo "  " . $r['view'] . "\n";
    foreach ($r['fields'] as $f) {
        printf("    line %-5d %-28s <%s> shows nothing from the record\n",
            $f['line'], $f['name'], $f['kind']);
    }
    echo "\n";
}

echo str_repeat('=', 72) . "\n";
printf("%d Edit forms fill every field, %d do not", $pass, $fail);
printf($skipped > 0 ? " (%d fields built in JavaScript not read here)\n" : "\n", $skipped);
exit($fail === 0 ? 0 : 1);
