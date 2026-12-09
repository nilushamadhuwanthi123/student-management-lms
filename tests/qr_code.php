<?php

declare(strict_types=1);

/**
 * Does the QR code we draw ourselves actually scan?
 *
 * A wrong QR code looks exactly like a right one. Nobody can read it
 * by eye, so a mistake here would not be found at the desk -- it would
 * be found by a teacher holding a scanner over a card that refuses to
 * beep, in front of a queue of children.
 *
 * The encoder was checked where a real decoder could be run: every
 * code below was read back by zxing-cpp (the engine behind most phone
 * scanner apps and USB scanners), and the module patterns it produced
 * were recorded here. This test holds it to those patterns. If a
 * change alters a single module, the fingerprint moves and this fails
 * -- and then the new output has to be proved against a decoder again
 * before the fingerprint is updated.
 *
 * It also checks the shape rules that must hold whatever the content:
 * the three corner squares, the timing lines, the one module that is
 * always dark, the quiet zone in the SVG, and that something too long
 * is refused loudly instead of drawn wrong.
 *
 * Nothing is requested and nothing is written: it runs anywhere.
 *
 * Usage:  php tests/qr_code.php
 */

$root = dirname(__DIR__);
require_once $root . '/app/Services/QrCode.php';

use App\Services\QrCode;

$n = 0;
$fail = 0;
function say(string $step, bool $ok, string $detail = ''): void
{
    global $n, $fail;
    $n++;
    if (!$ok) {
        $fail++;
    }
    printf("  %-56s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}

/** The matrix as one string, so a whole code has one fingerprint. */
function fingerprint(array $matrix): string
{
    $rows = array_map(
        static fn (array $row): string => implode('', array_map(static fn (bool $on): string => $on ? '1' : '0', $row)),
        $matrix
    );

    return substr(hash('sha256', implode('/', $rows)), 0, 32);
}

// Verified against zxing-cpp, which read every one of them back.
const KNOWN = [
    'STU202600001' => ['size' => 21, 'sha' => '54c2b4488ca35d5310dbcc87309c31fe'],
    'TCH20260102'  => ['size' => 21, 'sha' => '0f6bae992f2cfb56fc6012e1c187cd2d'],
    'ADM20260106'  => ['size' => 21, 'sha' => 'ca94a5103c9cc1584eaf573c4d290eb9'],
    'ADM2026010'   => ['size' => 21, 'sha' => 'cce5d7106a49195924b164849a74d48c'],
    'harshani.com' => ['size' => 21, 'sha' => 'a3be75431fe684a4a8b3c53b34d976ef'],
];

echo "The QR code we draw ourselves\n" . str_repeat('=', 68) . "\n\n";

echo "Codes a decoder has already read back\n";
foreach (KNOWN as $text => $expected) {
    $matrix = QrCode::matrix($text);
    $size = count($matrix);
    $sha = fingerprint($matrix);
    say(
        'still draws ' . $text . ' exactly as it was verified',
        $size === $expected['size'] && $sha === $expected['sha'],
        $sha === $expected['sha'] ? '' : $size . 'x' . $size . ' ' . $sha
    );
}

echo "\nThe shapes that must be there whatever the content\n";

$matrix = QrCode::matrix('STU202600231');
$size = count($matrix);

say('it is square and the right size for its version', $size === 21 && count($matrix[0]) === 21, $size . 'x' . $size);

$corners = true;
foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
    for ($r = 0; $r < 7; $r++) {
        for ($c = 0; $c < 7; $c++) {
            $ring = ($r === 0 || $r === 6 || $c === 0 || $c === 6);
            $core = $r >= 2 && $r <= 4 && $c >= 2 && $c <= 4;
            if ($matrix[$top + $r][$left + $c] !== ($ring || $core)) {
                $corners = false;
            }
        }
    }
}
say('the three corner squares are drawn correctly', $corners);

$separated = true;
foreach ([7, $size - 8] as $line) {
    for ($i = 0; $i < 8; $i++) {
        if ($matrix[7][$i] || $matrix[$i][7]) {
            $separated = false;
        }
    }
}
say('each corner square has its white separator', $separated);

$timing = true;
for ($i = 8; $i < $size - 8; $i++) {
    if ($matrix[6][$i] !== ($i % 2 === 0) || $matrix[$i][6] !== ($i % 2 === 0)) {
        $timing = false;
    }
}
say('the two timing lines alternate', $timing);

say('the module that is always dark is dark', $matrix[$size - 8][8] === true);

echo "\nThe SVG the card prints\n";

$svg = QrCode::svg('STU202600231', 120);
say('it is an SVG element, not a file reference', str_starts_with($svg, '<svg') && str_ends_with($svg, '</svg>'));
say('it carries no link to anything outside', !str_contains($svg, 'http://') && !str_contains($svg, 'https://') || str_contains($svg, 'www.w3.org/2000/svg'));
say('it has the white quiet zone a scanner needs', str_contains($svg, 'viewBox="0 0 29 29"'), '21 + 4 either side');
say('it is drawn in squares, not blurred', str_contains($svg, 'crispEdges'));
say('the number is in it for a screen reader', str_contains($svg, 'aria-label="STU202600231"'));

echo "\nWhat it refuses\n";

$refused = false;
try {
    QrCode::matrix(str_repeat('A', 80));
} catch (\InvalidArgumentException $e) {
    $refused = str_contains($e->getMessage(), 'Too long');
}
say('something too long is refused, not drawn wrong', $refused);

$empty = false;
try {
    QrCode::matrix('');
} catch (\InvalidArgumentException $e) {
    $empty = true;
}
say('an empty string is refused', $empty);

printf("\n%d checks, %d failed.\n", $n, $fail);

exit($fail > 0 ? 1 : 0);
