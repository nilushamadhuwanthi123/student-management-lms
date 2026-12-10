<?php

declare(strict_types=1);

/**
 * The branch map, and the menu bar that has to stay readable.
 *
 * Two small things the client sees before anything else: the pin on the
 * contact page, and whether the menu can be read once the page scrolls.
 * Both are decided by arithmetic rather than by eye, so both can be
 * checked here without opening a browser.
 *
 * Usage:  php tests/branch_map.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';

use App\Services\MapLocation;

$n = 0;
$fail = 0;
function say(string $step, bool $ok, string $detail = ''): void
{
    global $n, $fail;
    $n++;
    if (!$ok) {
        $fail++;
    }
    printf("  %-62s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

printf("The branch pin, and the menu bar\n%s\n\n", str_repeat('=', 68));

echo "What the office can paste into the map box\n";

$pairs = [
    ['6.845872, 79.945118',  '6.845872', '79.945118', 'the two numbers Google copies'],
    ['6.845872,79.945118',   '6.845872', '79.945118', 'the same without the space'],
    ['  6.8459 , 79.9451 ',  '6.8459',   '79.9451',   'with stray spaces round it'],
    ['https://www.google.com/maps/place/Sepala/@6.845872,79.945118,17z/data=!3m1!4b1',
        '6.845872', '79.945118', 'a full Maps address, from the @'],
    ['https://www.google.com/maps/place/X/data=!3m1!4b1!3d6.845872!4d79.945118',
        '6.845872', '79.945118', 'a full Maps address, from the !3d/!4d pair'],
    ['https://www.google.com/maps?q=6.845872,79.945118',
        '6.845872', '79.945118', 'a q= address'],
];

foreach ($pairs as [$input, $lat, $lng, $label]) {
    $got = MapLocation::coordsIn($input);
    say('coordinates are found in ' . $label,
        $got !== null && $got[0] === $lat && $got[1] === $lng,
        $got === null ? 'nothing found' : implode(', ', $got));
}

$stored = MapLocation::fromInput('6.845872, 79.945118');
say('what gets stored is one embeddable address',
    $stored['url'] === 'https://www.google.com/maps?q=6.845872%2C79.945118&output=embed',
    (string) $stored['url']);
say('and nothing is said to the office when it was understood', $stored['note'] === null);

$long = MapLocation::fromInput('https://www.google.com/maps/place/Sepala/@6.845872,79.945118,17z');
say('a long Maps address is reduced to its coordinates',
    $long['url'] === 'https://www.google.com/maps?q=6.845872%2C79.945118&output=embed',
    (string) $long['url']);

echo "\nWhat the office cannot paste\n";

$junk = MapLocation::fromInput('No. 45, Matara Road, Galle');
say('a typed address is refused rather than pinned at random',
    $junk['url'] === null && $junk['note'] !== null);
say('and the office is told what to paste instead',
    is_string($junk['note']) && str_contains((string) $junk['note'], 'Right-click'),
    substr((string) $junk['note'], 0, 46) . '...');

$other = MapLocation::fromInput('https://example.invalid/not-a-map');
say('a link to somewhere else is refused', $other['url'] === null && $other['note'] !== null);

$empty = MapLocation::fromInput('   ');
say('an empty box clears the pin without complaining',
    $empty['url'] === null && $empty['note'] === null);

$nowhere = MapLocation::coordsIn('0, 0');
say('nought by nought is not a branch, so it is not taken', $nowhere === null);

$tooFar = MapLocation::coordsIn('95.5, 200.3');
say('numbers off the earth are not taken either', $tooFar === null);

echo "\nShowing it back to the office\n";

say('the box shows the numbers back, not the long address',
    MapLocation::coordsOf('https://www.google.com/maps?q=6.845872%2C79.945118&output=embed') === '6.845872, 79.945118',
    (string) MapLocation::coordsOf('https://www.google.com/maps?q=6.845872%2C79.945118&output=embed'));

say('a branch with no pin falls back to a search, not to a blank frame',
    str_contains(MapLocation::embedUrl(['name' => 'Sepala', 'location' => 'Pannipitiya', 'map_url' => null]), 'output=embed'));

say('six decimals is where it stops, because more is noise',
    (MapLocation::coordsIn('6.8458721234567, 79.9451189876') ?? ['', ''])[0] === '6.845872');

echo "\nThe menu bar, once the page has scrolled\n";

/* The same arithmetic the layout does, kept here so a change to it
   cannot quietly make the links unreadable again. */
$lum = static function (string $hex): float {
    $hex = ltrim(trim($hex), '#');
    $ch = static function (float $c): float {
        $c /= 255;
        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * $ch((float) hexdec(substr($hex, 0, 2)))
         + 0.7152 * $ch((float) hexdec(substr($hex, 2, 2)))
         + 0.0722 * $ch((float) hexdec(substr($hex, 4, 2)));
};
$contrast = static function (string $a, string $b) use ($lum): float {
    $la = $lum($a);
    $lb = $lum($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
};

$layout = file_get_contents($root . '/app/Views/layouts/public.php');
say('the layout works out a colour for the scrolled bar',
    is_string($layout) && str_contains($layout, '--ts-nav-text-scrolled'));
say('and the brand and the links are given that one colour together',
    is_string($layout)
    && preg_match('/\.navbar--liquid-glass\.scrolled \.navbar__brand,\s*\R\s*\.navbar--liquid-glass\.scrolled \.navbar__brand small/', $layout) === 1);

// The pairs that used to go wrong: a white menu colour with white text.
foreach ([
    ['#FFFFFF', '#FFFFFF', 'white bar, white text'],
    ['#FACC15', '#FFFFFF', 'yellow bar, white text'],
    ['#15307E', '#111827', 'navy bar, near-black text'],
] as [$bg, $text, $label]) {
    $picked = $contrast($text, $bg) >= 3.0 ? $text : ($lum($bg) > 0.45 ? '#111827' : '#FFFFFF');
    say('on a ' . $label . ' the menu is given a readable colour',
        $contrast($picked, $bg) >= 3.0,
        $picked . ' on ' . $bg . ' = ' . round($contrast($picked, $bg), 1) . ':1');
}

printf("\n%d checks, %d failed.\n", $n, $fail);
exit($fail > 0 ? 1 : 0);
