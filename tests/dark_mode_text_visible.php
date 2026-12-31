<?php
/**
 * Text that disappears when the site is switched to dark.
 *
 * The public site themes itself with CSS variables: --text, --surface
 * and the rest change together when someone taps the moon. A page
 * that writes a colour as a literal instead opts out of half of that
 * -- and when the card behind it is var(--surface), which does go
 * dark, the writing stays dark too and vanishes. That is exactly how
 * the Downloads folder names were lost, and the seminar page with
 * them.
 *
 * A literal dark colour is fine on a background that is also a
 * literal light colour: a white chip stays white in both themes. So
 * the check is for the mismatch -- dark literal text where the
 * component's own background follows the theme.
 *
 * Usage:  php tests/dark_mode_text_visible.php [--verbose]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$verbose = in_array('--verbose', array_slice($argv, 1), true);

/**
 * Components whose background is a literal light colour set in a
 * neighbouring rule, so their dark literal text is safe in both
 * themes. Each is here because it was read, not to quieten the check.
 */
const ON_A_LIGHT_CHIP = [
    '.ts-photo__tag span'  => 'the tag itself is background: #fff',
    '.ts-event__mon'       => '.ts-event__date behind it is background: #fff',
    '.ts-icon--c2'         => 'the icon tile is a light gradient in the same rule',
    '.ts-icon--c3'         => 'the icon tile is a light gradient in the same rule',
    '.ts-icon--c4'         => 'the icon tile is a light gradient in the same rule',
    '.ts-icon--c5'         => 'the icon tile is a light gradient in the same rule',
    '.ts-icon--c6'         => 'the icon tile is a light gradient in the same rule',
    '.ts-icon--c7'         => 'the icon tile is a light gradient in the same rule',
    '.ts-preview-bar a'    => 'the preview bar is background: #FACC15, yellow in both themes',
];

/** A hex colour dark enough that it needs a light background. */
function isDark(string $hex): bool
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (strlen($hex) < 6) { return false; }
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));

    // Rough perceived brightness; below half is "dark text".
    return (0.299 * $r + 0.587 * $g + 0.114 * $b) < 128;
}

$files = array_merge(
    glob($root . '/app/Views/public/*.php') ?: [],
    [$root . '/app/Views/layouts/public.php']
);
sort($files);

echo "Text that would disappear in dark mode\n";
echo str_repeat('=', 72) . "\n";

$rules = 0;
$safe = 0;
$known = 0;
$bad = [];

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $short = ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                   str_replace('\\', '/', $file)), '/');

    // Each CSS rule: everything up to a {, then its declarations.
    if (!preg_match_all('/([^{}\n]+)\{([^{}]*)\}/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        continue;
    }

    foreach ($m as $hit) {
        $selector = trim($hit[1][0]);
        $body = $hit[2][0];

        if (!preg_match('/(?<![-\w])color\s*:\s*(#[0-9A-Fa-f]{3,8})/', $body, $cm)) {
            continue;
        }
        if (!isDark($cm[1])) { continue; }
        $rules++;

        // A literal light background in the same rule makes the pair
        // self-consistent: it looks the same in both themes.
        if (preg_match('/background(?:-color|-image)?\s*:[^;]*(#[fFeEdD][0-9A-Fa-f]{5}|#[fF]{3}\b|white)/', $body)) {
            $safe++;
            continue;
        }

        if (isset(ON_A_LIGHT_CHIP[$selector])) {
            $known++;
            if ($verbose) {
                printf("  --      %-26s %s\n", $selector, ON_A_LIGHT_CHIP[$selector]);
            }
            continue;
        }

        $bad[] = [
            'file' => $short,
            'line' => substr_count(substr($src, 0, (int) $hit[0][1]), "\n") + 1,
            'selector' => $selector,
            'colour' => $cm[1],
        ];
    }
}

printf("  %d rules write a dark colour as a literal\n", $rules);
printf("  %d of them sit on a literal light background, %d are known chips\n\n", $safe, $known);

if ($bad === []) {
    echo "  Every other one takes its colour from the theme, so it turns\n";
    echo "  light when the site does.\n\n";
    echo str_repeat('=', 72) . "\n";
    echo "0 rules would vanish in dark mode\n";
    exit(0);
}

echo "  These write dark text but let the background follow the theme,\n";
echo "  so the words go dark-on-dark when someone taps the moon:\n\n";
foreach ($bad as $b) {
    printf("    %-26s %-9s %s:%d\n", $b['selector'], $b['colour'], $b['file'], $b['line']);
}
echo "\n  Use var(--text), var(--text-secondary) or var(--primary) with the\n";
echo "  literal as the fallback: color: var(--text, #1E293B).\n\n";
echo str_repeat('=', 72) . "\n";
echo count($bad) . " rules would vanish in dark mode\n";
exit(1);
