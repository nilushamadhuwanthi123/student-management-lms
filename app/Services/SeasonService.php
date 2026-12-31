<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Seasonal decoration for the public site.
 *
 * Tuition sites dress up for the time of year -- snow and a tree at
 * Christmas, lanterns at Vesak, flowers at Avurudu -- and the office
 * should be able to do that from the CMS instead of asking for a code
 * change in the middle of December.
 *
 * Everything here is drawn by the browser: a handful of CSS shapes
 * and one small script. No images are downloaded, nothing is fetched
 * from anywhere, and the whole thing switches itself off outside the
 * dates the office set.
 *
 * The suggestions are a calendar, not a language model. Each entry
 * knows when it falls and what suits it, and the CMS offers whichever
 * is near today with one button to apply it. Said plainly on the
 * page, so nobody thinks something is being asked of a server.
 */
final class SeasonService
{
    /** Falling things, drawn as plain shapes. */
    public const EFFECTS = [
        ''         => 'Nothing falling',
        'snow'     => 'Snow',
        'petals'   => 'Flower petals',
        'leaves'   => 'Leaves',
        'sparkle'  => 'Sparkles',
        'confetti' => 'Confetti',
        'rain'     => 'Rain',
    ];

    /** A single ornament in the corner of the page. */
    public const ORNAMENTS = [
        ''         => 'None',
        'tree'     => 'Decorated tree',
        'lantern'  => 'Paper lantern',
        'oillamp'  => 'Oil lamp',
        'balloons' => 'Balloons',
        'star'     => 'Star',
    ];

    public const INTENSITIES = [
        'light'  => 'A few',
        'medium' => 'A fair number',
        'heavy'  => 'Plenty',
    ];

    public const PLACES = [
        'home' => 'The home page only',
        'all'  => 'Every public page',
    ];

    /**
     * When each occasion falls, and what suits it.
     *
     * Dates are month and day. An occasion that moves with the moon
     * (Vesak, Poson) is given the month it usually falls in and a
     * window wide enough to be useful; the office can always set its
     * own dates.
     *
     * @var array<string, array{name: string, from: string, to: string, effect: string, ornament: string, greeting: string, accent: string, note: string}>
     */
    public const OCCASIONS = [
        'christmas' => [
            'name' => 'Christmas',
            'from' => '12-01', 'to' => '12-26',
            'effect' => 'snow', 'ornament' => 'tree',
            'greeting' => 'Happy Christmas from all of us',
            'accent' => '#D62828',
            'note' => 'Snow falling, with a decorated tree in the corner.',
        ],
        'newyear' => [
            'name' => 'New Year',
            'from' => '12-27', 'to' => '01-05',
            'effect' => 'confetti', 'ornament' => 'star',
            'greeting' => 'Wishing you a happy new year',
            'accent' => '#FACC15',
            'note' => 'Confetti and a star, for the turn of the year.',
        ],
        'thaipongal' => [
            'name' => 'Thai Pongal',
            'from' => '01-12', 'to' => '01-17',
            'effect' => 'sparkle', 'ornament' => 'oillamp',
            'greeting' => 'Happy Thai Pongal',
            'accent' => '#F59E0B',
            'note' => 'Sparkles and an oil lamp.',
        ],
        'avurudu' => [
            'name' => 'Sinhala and Tamil New Year',
            'from' => '04-05', 'to' => '04-18',
            'effect' => 'petals', 'ornament' => 'oillamp',
            'greeting' => 'Wishing you a prosperous New Year',
            'accent' => '#EA580C',
            'note' => 'Petals falling, with an oil lamp. Erabadu season.',
        ],
        'vesak' => [
            'name' => 'Vesak',
            'from' => '05-05', 'to' => '05-26',
            'effect' => 'sparkle', 'ornament' => 'lantern',
            'greeting' => 'A peaceful Vesak to you',
            'accent' => '#2563EB',
            'note' => 'A paper lantern and a quiet shimmer. Vesak moves with the moon, so check the date.',
        ],
        'poson' => [
            'name' => 'Poson',
            'from' => '06-05', 'to' => '06-24',
            'effect' => 'sparkle', 'ornament' => 'lantern',
            'greeting' => 'A peaceful Poson',
            'accent' => '#7C3AED',
            'note' => 'As Vesak, in June. Moves with the moon.',
        ],
        'exams' => [
            'name' => 'Exam season',
            'from' => '11-20', 'to' => '12-20',
            'effect' => '', 'ornament' => 'star',
            'greeting' => 'All the best to everyone sitting papers',
            'accent' => '#0EA5E9',
            'note' => 'Nothing falling -- a plain good-luck line, so the page stays calm while students are revising.',
        ],
        'birthday' => [
            'name' => 'An anniversary or celebration',
            'from' => '', 'to' => '',
            'effect' => 'balloons_confetti', 'ornament' => 'balloons',
            'greeting' => 'Celebrating with you',
            'accent' => '#DB2777',
            'note' => 'For a day of your own: set the dates yourself.',
        ],
    ];

    /**
     * Occasions worth offering today, nearest first.
     *
     * An occasion is offered when today is inside it, or within three
     * weeks of its start -- long enough to put the decoration up
     * before the day, not so long that the whole year is suggested at
     * once. The one with no dates of its own is always last.
     *
     * @return array<int, array{key: string, name: string, when: string, days: int, now: bool, effect: string, ornament: string, greeting: string, accent: string, note: string}>
     */
    public static function suggestions(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $year = (int) $today->format('Y');
        $out = [];

        foreach (self::OCCASIONS as $key => $o) {
            if ($o['from'] === '') {
                $out[] = [
                    'key' => $key, 'name' => $o['name'], 'when' => 'Any time',
                    'days' => 9999, 'now' => false,
                ] + $o;
                continue;
            }

            // An occasion that crosses the turn of the year is tried
            // for this year and the next, and the nearer one wins.
            foreach ([$year - 1, $year, $year + 1] as $y) {
                $from = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $y . '-' . $o['from'] . ' 00:00:00');
                if ($from === false) { continue; }
                $to = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $y . '-' . $o['to'] . ' 23:59:59');
                if ($to === false) { continue; }
                if ($to < $from) { $to = $to->modify('+1 year'); }   // December into January

                $inIt = $today >= $from && $today <= $to;
                $days = (int) $today->diff($from)->format('%r%a');

                if (!$inIt && ($days < 0 || $days > 21)) { continue; }

                $out[] = [
                    'key' => $key,
                    'name' => $o['name'],
                    'when' => $from->format('j M') . ' – ' . $to->format('j M'),
                    'from' => $from->format('Y-m-d'),
                    'to' => $to->format('Y-m-d'),
                    'days' => $inIt ? 0 : $days,
                    'now' => $inIt,
                    'effect' => $o['effect'],
                    'ornament' => $o['ornament'],
                    'greeting' => $o['greeting'],
                    'accent' => $o['accent'],
                    'note' => $o['note'],
                ];
                break;
            }
        }

        usort($out, static fn (array $a, array $b): int => $a['days'] <=> $b['days']);

        return $out;
    }

    /**
     * What the public page should show right now, or null for nothing.
     *
     * @return array{effect: string, ornament: string, intensity: string, greeting: string, accent: string, place: string}|null
     */
    public static function current(bool $isHome = true): ?array
    {
        if (!PublicSite::isOn('season_on')) {
            return null;
        }

        $from = trim((string) PublicSite::content('season_from'));
        $to   = trim((string) PublicSite::content('season_to'));
        $today = date('Y-m-d');

        // Dates are optional. Given, they are the point: the office
        // sets it up in November and forgets about it, and the site
        // puts the decoration away by itself on Boxing Day.
        if ($from !== '' && $today < $from) { return null; }
        if ($to !== '' && $today > $to) { return null; }

        $place = (string) PublicSite::content('season_place');
        if ($place !== 'all' && !$isHome) { return null; }

        $effect = (string) PublicSite::content('season_effect');
        $ornament = (string) PublicSite::content('season_ornament');
        $greeting = trim((string) PublicSite::content('season_greeting'));

        if (!isset(self::EFFECTS[$effect])) { $effect = ''; }
        if (!isset(self::ORNAMENTS[$ornament])) { $ornament = ''; }

        if ($effect === '' && $ornament === '' && $greeting === '') {
            return null;
        }

        $intensity = (string) PublicSite::content('season_intensity');
        if (!isset(self::INTENSITIES[$intensity])) { $intensity = 'medium'; }

        $accent = trim((string) PublicSite::content('season_accent'));
        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $accent) !== 1) { $accent = '#D62828'; }

        return [
            'effect' => $effect,
            'ornament' => $ornament,
            'intensity' => $intensity,
            'greeting' => $greeting,
            'accent' => $accent,
            'place' => $place,
        ];
    }

    /** How many pieces fall, for each intensity. */
    public static function pieceCount(string $intensity): int
    {
        return match ($intensity) {
            'light' => 18,
            'heavy' => 70,
            default => 36,
        };
    }
}
