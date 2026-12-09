<?php

declare(strict_types=1);

namespace App\Services;

/**
 * A QR code, drawn here rather than fetched from anywhere.
 *
 * The student cards have to print at the office, on a laptop with no
 * internet, years after anyone remembers how this was built. So there
 * is no image service, no CDN script and no composer package: this
 * writes the matrix itself and returns an SVG, which prints sharp at
 * any size and needs nothing installed.
 *
 * It covers what the cards need and refuses the rest honestly: byte
 * and alphanumeric modes, error correction level M, versions 1 to 3
 * (up to 61 alphanumeric or 42 byte characters -- a student number is
 * twelve). Anything longer throws rather than quietly producing a
 * code that will not scan.
 *
 * Checked against a real decoder, not against itself: see
 * tests/qr_code.php.
 */
final class QrCode
{
    /** Alphanumeric mode's own alphabet, in its own order. */
    private const ALNUM = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

    /** version => [data codewords, ecc codewords] at error correction level M. */
    private const CAPACITY = [
        1 => [16, 10],
        2 => [28, 16],
        3 => [44, 26],
    ];

    /** version => the centres of its alignment patterns. */
    private const ALIGNMENT = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
    ];

    /**
     * The code as an SVG element, ready to drop into a page or a print
     * sheet. No <?xml?> wrapper, so it can sit inline in HTML.
     *
     * @param int $size      the finished square's size in pixels (CSS can override it)
     * @param int $quietZone modules of white around the code; the standard asks for 4
     */
    public static function svg(string $text, int $size = 160, int $quietZone = 4, string $dark = '#000000'): string
    {
        $matrix = self::matrix($text);
        $modules = count($matrix);
        $span = $modules + 2 * $quietZone;

        $path = '';
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= 'M' . ($x + $quietZone) . ' ' . ($y + $quietZone) . 'h1v1h-1z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $span . ' ' . $span . '"'
            . ' width="' . $size . '" height="' . $size . '" shape-rendering="crispEdges"'
            . ' role="img" aria-label="' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '">'
            . '<rect width="' . $span . '" height="' . $span . '" fill="#ffffff"/>'
            . '<path d="' . $path . '" fill="' . htmlspecialchars($dark, ENT_QUOTES, 'UTF-8') . '"/>'
            . '</svg>';
    }

    /**
     * The code as rows of booleans, true where the module is dark.
     *
     * @return array<int, array<int, bool>>
     */
    public static function matrix(string $text): array
    {
        if ($text === '') {
            throw new \InvalidArgumentException('Nothing to encode.');
        }

        $alnum = self::isAlphanumeric($text);
        [$version, $bits] = self::encodeData($text, $alnum);
        [$dataWords, $eccWords] = self::CAPACITY[$version];

        $codewords = self::toCodewords($bits, $dataWords);
        $codewords = array_merge($codewords, self::reedSolomon($codewords, $eccWords));

        return self::draw($version, $codewords);
    }

    private static function isAlphanumeric(string $text): bool
    {
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            if (strpos(self::ALNUM, $text[$i]) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The bit stream, and the smallest version that holds it.
     *
     * @return array{0: int, 1: string}  version, bits as a string of 0/1
     */
    private static function encodeData(string $text, bool $alnum): array
    {
        $length = strlen($text);

        foreach (array_keys(self::CAPACITY) as $version) {
            $countBits = $alnum ? 9 : 8;
            $payload = $alnum ? (int) (ceil($length / 2) * 11) - (($length % 2) === 1 ? 5 : 0) : $length * 8;
            $needed = 4 + $countBits + $payload;
            $available = self::CAPACITY[$version][0] * 8;

            if ($needed > $available) {
                continue;
            }

            $bits = $alnum ? '0010' : '0100';
            $bits .= str_pad(decbin($length), $countBits, '0', STR_PAD_LEFT);

            if ($alnum) {
                for ($i = 0; $i < $length; $i += 2) {
                    $first = strpos(self::ALNUM, $text[$i]);
                    if ($i + 1 < $length) {
                        $second = strpos(self::ALNUM, $text[$i + 1]);
                        $bits .= str_pad(decbin($first * 45 + $second), 11, '0', STR_PAD_LEFT);
                    } else {
                        $bits .= str_pad(decbin($first), 6, '0', STR_PAD_LEFT);
                    }
                }
            } else {
                for ($i = 0; $i < $length; $i++) {
                    $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
                }
            }

            return [$version, $bits];
        }

        throw new \InvalidArgumentException(
            'Too long for this encoder: ' . $length . ' characters. It draws versions 1 to 3 only.'
        );
    }

    /**
     * Terminator, byte alignment and the standard padding, as codewords.
     *
     * @return array<int, int>
     */
    private static function toCodewords(string $bits, int $dataWords): array
    {
        $capacity = $dataWords * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        if (strlen($bits) % 8 !== 0) {
            $bits .= str_repeat('0', 8 - (strlen($bits) % 8));
        }

        $words = [];
        foreach (str_split($bits, 8) as $byte) {
            $words[] = bindec($byte);
        }

        // 11101100 00010001, over and over, is what the standard pads with.
        $pad = [0xEC, 0x11];
        $i = 0;
        while (count($words) < $dataWords) {
            $words[] = $pad[$i++ % 2];
        }

        return $words;
    }

    /**
     * Reed-Solomon error correction codewords, in GF(256).
     *
     * @param array<int, int> $data
     * @return array<int, int>
     */
    private static function reedSolomon(array $data, int $eccWords): array
    {
        [$exp, $log] = self::tables();

        // The generator polynomial: (x - a^0)(x - a^1)...(x - a^(n-1)).
        $generator = [1];
        for ($i = 0; $i < $eccWords; $i++) {
            $next = array_fill(0, count($generator) + 1, 0);
            foreach ($generator as $j => $coefficient) {
                $next[$j] ^= $coefficient;
                $next[$j + 1] ^= $coefficient === 0 ? 0 : $exp[($log[$coefficient] + $i) % 255];
            }
            $generator = $next;
        }

        $remainder = array_merge($data, array_fill(0, $eccWords, 0));
        for ($i = 0, $n = count($data); $i < $n; $i++) {
            $lead = $remainder[$i];
            if ($lead === 0) {
                continue;
            }
            foreach ($generator as $j => $coefficient) {
                if ($coefficient !== 0) {
                    $remainder[$i + $j] ^= $exp[($log[$coefficient] + $log[$lead]) % 255];
                }
            }
        }

        return array_slice($remainder, count($data));
    }

    /**
     * Exponent and logarithm tables for GF(256), primitive polynomial
     * 0x11D -- the one QR uses.
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private static function tables(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $exp = array_fill(0, 256, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        $exp[255] = $exp[0];

        return $cache = [$exp, $log];
    }

    /**
     * The finished matrix: function patterns, the data, and the mask
     * that scores best.
     *
     * @param array<int, int> $codewords
     * @return array<int, array<int, bool>>
     */
    private static function draw(int $version, array $codewords): array
    {
        $size = 17 + 4 * $version;
        $m = array_fill(0, $size, array_fill(0, $size, false));
        $fixed = array_fill(0, $size, array_fill(0, $size, false));

        $set = static function (int $r, int $c, bool $on) use (&$m, &$fixed, $size): void {
            if ($r < 0 || $c < 0 || $r >= $size || $c >= $size) {
                return;
            }
            $m[$r][$c] = $on;
            $fixed[$r][$c] = true;
        };

        // The three corner squares, and the white line that separates
        // each of them from the data.
        foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
            for ($r = -1; $r <= 7; $r++) {
                for ($c = -1; $c <= 7; $c++) {
                    $inRing = ($r >= 0 && $r <= 6 && ($c === 0 || $c === 6))
                        || ($c >= 0 && $c <= 6 && ($r === 0 || $r === 6));
                    $inCore = $r >= 2 && $r <= 4 && $c >= 2 && $c <= 4;
                    $set($top + $r, $left + $c, $inRing || $inCore);
                }
            }
        }

        // The dotted lines that tell a reader where the modules are.
        for ($i = 8; $i < $size - 8; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }

        // Alignment patterns, except where they would sit on a corner square.
        $centres = self::ALIGNMENT[$version];
        foreach ($centres as $r) {
            foreach ($centres as $c) {
                $onFinder = ($r === 6 && $c === 6)
                    || ($r === 6 && $c === $size - 7)
                    || ($r === $size - 7 && $c === 6);
                if ($onFinder) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $set($r + $dr, $c + $dc, max(abs($dr), abs($dc)) !== 1);
                    }
                }
            }
        }

        // The one module that is always dark.
        $set($size - 8, 8, true);

        // Format information is written last, but its places are not
        // for data: block them out now.
        for ($i = 0; $i <= 8; $i++) {
            if ($i === 6) {
                continue; // the timing line crosses here and keeps its own value
            }
            $set($i, 8, false);
            $set(8, $i, false);
        }
        for ($i = 0; $i < 8; $i++) {
            $set(8, $size - 1 - $i, false);
            $set($size - 1 - $i, 8, false);
        }
        $set($size - 8, 8, true);

        // The data, two columns at a time, up and down from the bottom
        // right, stepping over the vertical timing line.
        $bits = '';
        foreach ($codewords as $word) {
            $bits .= str_pad(decbin($word), 8, '0', STR_PAD_LEFT);
        }
        $at = 0;
        $length = strlen($bits);
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($step = 0; $step < $size; $step++) {
                $upward = ((($size - 1 - $right) >> 1) & 1) === 0;
                $r = $upward ? $size - 1 - $step : $step;
                foreach ([$right, $right - 1] as $c) {
                    if ($fixed[$r][$c]) {
                        continue;
                    }
                    $m[$r][$c] = $at < $length && $bits[$at] === '1';
                    $at++;
                }
            }
        }

        // Try every mask and keep the one the standard likes best.
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $m;
            for ($r = 0; $r < $size; $r++) {
                for ($c = 0; $c < $size; $c++) {
                    if (!$fixed[$r][$c] && self::maskAt($mask, $r, $c)) {
                        $candidate[$r][$c] = !$candidate[$r][$c];
                    }
                }
            }
            self::writeFormat($candidate, $mask, $size);
            $score = self::penalty($candidate, $size);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    private static function maskAt(int $mask, int $r, int $c): bool
    {
        switch ($mask) {
            case 0: return ($r + $c) % 2 === 0;
            case 1: return $r % 2 === 0;
            case 2: return $c % 3 === 0;
            case 3: return ($r + $c) % 3 === 0;
            case 4: return (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0;
            case 5: return (($r * $c) % 2) + (($r * $c) % 3) === 0;
            case 6: return (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0;
            default: return (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0;
        }
    }

    /**
     * The fifteen format bits -- error correction level and mask --
     * written twice, as the standard places them.
     *
     * @param array<int, array<int, bool>> $m
     */
    private static function writeFormat(array &$m, int $mask, int $size): void
    {
        // Level M is 0b00; then a BCH(15,5) check, then the fixed XOR.
        $data = (0b00 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $m[$i][8] = $bit($i);
        }
        $m[7][8] = $bit(6);
        $m[8][8] = $bit(7);
        $m[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $m[8][14 - $i] = $bit($i);
        }

        for ($i = 0; $i < 8; $i++) {
            $m[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $m[$size - 15 + $i][8] = $bit($i);
        }

        $m[$size - 8][8] = true;
    }

    /**
     * How ugly -- and so how hard to read -- a masked matrix is, by the
     * standard's four rules.
     *
     * @param array<int, array<int, bool>> $m
     */
    private static function penalty(array $m, int $size): int
    {
        $score = 0;

        // Rule 1: long runs of one colour, in rows and in columns.
        for ($i = 0; $i < $size; $i++) {
            for ($dir = 0; $dir < 2; $dir++) {
                $run = 1;
                for ($j = 1; $j < $size; $j++) {
                    $a = $dir === 0 ? $m[$i][$j] : $m[$j][$i];
                    $b = $dir === 0 ? $m[$i][$j - 1] : $m[$j - 1][$i];
                    if ($a === $b) {
                        $run++;
                        continue;
                    }
                    if ($run >= 5) {
                        $score += 3 + ($run - 5);
                    }
                    $run = 1;
                }
                if ($run >= 5) {
                    $score += 3 + ($run - 5);
                }
            }
        }

        // Rule 2: blocks of four the same.
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                if ($m[$r][$c] === $m[$r][$c + 1]
                    && $m[$r][$c] === $m[$r + 1][$c]
                    && $m[$r][$c] === $m[$r + 1][$c + 1]) {
                    $score += 3;
                }
            }
        }

        // Rule 3: anything that looks like a corner square.
        $needles = ['10111010000', '00001011101'];
        for ($i = 0; $i < $size; $i++) {
            $row = '';
            $col = '';
            for ($j = 0; $j < $size; $j++) {
                $row .= $m[$i][$j] ? '1' : '0';
                $col .= $m[$j][$i] ? '1' : '0';
            }
            foreach ($needles as $needle) {
                $score += 40 * (substr_count($row, $needle) + substr_count($col, $needle));
            }
        }

        // Rule 4: too much, or too little, dark.
        $dark = 0;
        foreach ($m as $row) {
            foreach ($row as $on) {
                $dark += $on ? 1 : 0;
            }
        }
        $percent = (int) floor(abs($dark * 100 / ($size * $size) - 50) / 5);
        $score += $percent * 10;

        return $score;
    }
}
