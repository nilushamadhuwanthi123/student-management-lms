<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Where a branch actually is, from whatever the office pastes in.
 *
 * The branch map used to be a search: the branch name and town handed to
 * Google, which then dropped its pin on whatever it thought that meant.
 * For "Manawila, Galle" that is a bookshop in Galle town, a few streets
 * from the class. Nobody in the office can fix that by typing the address
 * more carefully, because the search is the problem, not the words.
 *
 * Coordinates are the fix. Two numbers point at one spot on the earth and
 * nothing interprets them. So this accepts them directly --
 *
 *     6.845872, 79.945118
 *
 * -- and also digs them out of the long Google Maps address, which
 * carries them after the @, or in the !3d / !4d pair at the end. A short
 * share link (maps.app.goo.gl/...) holds no coordinates at all, only a
 * redirect to the real address, so this follows it once to find them.
 *
 * Whatever comes in, what gets stored is one plain embeddable address:
 *
 *     https://www.google.com/maps?q=6.845872,79.945118&output=embed
 *
 * which Google will put in an iframe and pin exactly.
 */
final class MapLocation
{
    /** Sri Lanka is 5.9-9.9 N, 79.5-81.9 E; the world is the outer bound. */
    private const LAT_MIN = -90.0;
    private const LAT_MAX = 90.0;
    private const LNG_MIN = -180.0;
    private const LNG_MAX = 180.0;

    /** How long to wait for a short link to say where it points. */
    private const RESOLVE_TIMEOUT = 4;

    /**
     * The address to store for what the office typed, or null when there
     * is nothing usable in it.
     *
     * @return array{url: string|null, note: string|null}
     *         note is a sentence for the office when something was not
     *         usable, so a silently empty map never happens again.
     */
    public static function fromInput(string $input): array
    {
        $input = trim($input);
        if ($input === '') {
            return ['url' => null, 'note' => null];
        }

        // 1. Two numbers: the office copied them off Google Maps.
        $coords = self::coordsIn($input);
        if ($coords !== null) {
            return ['url' => self::embedFor($coords[0], $coords[1]), 'note' => null];
        }

        // 2. Something that is not a Google Maps address at all.
        if (!PublicSite::isGoogleMapsUrl($input)) {
            return [
                'url'  => null,
                'note' => 'That is not a Google Maps link or a pair of coordinates, so the map was left as it was. '
                    . 'Right-click the exact spot in Google Maps, click the numbers that appear, and paste them here.',
            ];
        }

        // 3. A short share link: it holds no coordinates, only a redirect.
        if (self::isShortLink($input)) {
            $full = self::follow($input);
            if ($full !== null) {
                $coords = self::coordsIn($full);
                if ($coords !== null) {
                    return ['url' => self::embedFor($coords[0], $coords[1]), 'note' => null];
                }
                return ['url' => self::embeddable($full), 'note' => null];
            }

            return [
                'url'  => null,
                'note' => 'That short link could not be opened from the server, and a short link cannot be put on a '
                    . 'page by itself. Open it in a browser and paste the long address from the address bar, or '
                    . 'right-click the spot in Google Maps and paste the coordinates.',
            ];
        }

        // 4. A long Google Maps address. Its coordinates pin better than
        //    its words do, so they win when they are in there.
        $coords = self::coordsIn($input);

        return [
            'url'  => $coords !== null ? self::embedFor($coords[0], $coords[1]) : self::embeddable($input),
            'note' => null,
        ];
    }

    /** The address an iframe can carry, for a branch row. */
    public static function embedUrl(array $branch): string
    {
        return PublicSite::mapEmbedUrl($branch);
    }

    /** "6.845872, 79.945118" for the form to show back to the office. */
    public static function coordsOf(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return null;
        }
        $coords = self::coordsIn($stored);

        return $coords === null ? null : $coords[0] . ', ' . $coords[1];
    }

    /**
     * The coordinates inside anything: the bare pair, the @lat,lng in a
     * Google Maps address, the !3d/!4d pair, or q=/ll=/center=.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function coordsIn(string $text): ?array
    {
        $text = trim($text);

        $patterns = [
            // 6.845872, 79.945118  (what Google copies to the clipboard)
            '/^(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)$/',
            // .../@6.845872,79.945118,17z/...
            '/@(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)/',
            // ...!3d6.845872!4d79.945118
            '/!3d(-?\d{1,2}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/',
            // ?q=6.845872,79.945118   &ll=...   &center=...
            '/[?&](?:q|ll|center|daddr)=(-?\d{1,2}(?:\.\d+)?)(?:,|%2C)(-?\d{1,3}(?:\.\d+)?)/i',
        ];

        foreach ($patterns as $re) {
            if (preg_match($re, $text, $m) === 1) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
                if ($lat >= self::LAT_MIN && $lat <= self::LAT_MAX && $lng >= self::LNG_MIN && $lng <= self::LNG_MAX
                    && !($lat === 0.0 && $lng === 0.0)) {
                    return [self::trim6($m[1]), self::trim6($m[2])];
                }
            }
        }

        return null;
    }

    public static function embedFor(string $lat, string $lng): string
    {
        return 'https://www.google.com/maps?q=' . rawurlencode($lat . ',' . $lng) . '&output=embed';
    }

    private static function embeddable(string $url): string
    {
        return str_contains($url, 'output=embed')
            ? $url
            : $url . (str_contains($url, '?') ? '&' : '?') . 'output=embed';
    }

    private static function isShortLink(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'maps.app.goo.gl' || $host === 'goo.gl';
    }

    /** Where a short link points, or null if the server cannot ask. */
    private static function follow(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_TIMEOUT        => self::RESOLVE_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::RESOLVE_TIMEOUT,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; LMS branch map)',
        ]);
        curl_exec($ch);
        $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code >= 400 || $final === '' || $final === $url || !PublicSite::isGoogleMapsUrl($final)) {
            return null;
        }

        return $final;
    }

    /** Six decimal places is about a tenth of a metre; more is noise. */
    private static function trim6(string $number): string
    {
        if (!str_contains($number, '.')) {
            return $number;
        }
        [$whole, $frac] = explode('.', $number, 2);

        return $whole . '.' . substr($frac, 0, 6);
    }
}
