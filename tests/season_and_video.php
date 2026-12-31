<?php
/**
 * Seasonal decoration and the video strip, from the CMS to the page.
 *
 * Both are things the office switches on and off themselves, so both
 * have the same failure to guard against: the switch says on, the
 * public page shows nothing, and nobody can tell why. So every check
 * here goes the whole way -- save it in the CMS, fetch the public
 * page, and look for the thing itself.
 *
 * The dates matter most. The office puts the tree up in November and
 * forgets about it; if the "take it down after" date does not work,
 * the site is still snowing in March.
 *
 * Everything it changes is put back at the end.
 */
declare(strict_types=1);

require __DIR__ . '/_crawl_boot.php';
require_once dirname(__DIR__) . '/app/Services/SeasonService.php';

$db   = crawl_db();
$BASE = crawl_base_url();
$pass = 0;
$fail = 0;

function ok(string $what, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    if ($good) { $pass++; printf("  ok      %s%s\n", $what, $detail !== '' ? "   $detail" : ''); }
    else       { $fail++; printf("  FAILED  %s%s\n", $what, $detail !== '' ? "   -- $detail" : ''); }
}

/** Write a CMS value straight in, the way the settings page would. */
function put(PDO $db, string $key, string $value): void
{
    $db->prepare(
        "INSERT INTO site_content (content_key, content_value, updated_at)
         VALUES (:k, :v, NOW())
         ON DUPLICATE KEY UPDATE content_value = :v2, updated_at = NOW()"
    )->execute([':k' => $key, ':v' => $value, ':v2' => $value]);
}

function get(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => 'lms_lang=en',
    ]);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

echo "Seasonal decoration, and the video about the classes\n";
echo str_repeat('=', 72) . "\n";

// What is saved now, so it can all go back.
$keys = [
    'season_on', 'season_effect', 'season_ornament', 'season_intensity',
    'season_greeting', 'season_accent', 'season_place', 'season_from', 'season_to',
    'home_video_on', 'home_video_title', 'home_video_subtitle',
    'home_video_url', 'home_video_poster', 'home_video_position',
];
$before = [];
$q = $db->prepare("SELECT content_value FROM site_content WHERE content_key = :k");
foreach ($keys as $k) {
    $q->execute([':k' => $k]);
    $v = $q->fetchColumn();
    $before[$k] = $v === false ? null : (string) $v;
}

// ---- nothing shows while the switch is off ---------------------------
echo "\nWith the switch off\n";
put($db, 'season_on', '0');
put($db, 'home_video_on', '0');
$home = get("$BASE/");
ok('the home page opens', $home['code'] === 200, 'HTTP ' . $home['code']);
ok('no decoration is drawn', !str_contains($home['body'], 'ts-season'));
ok('no video strip is drawn', !str_contains($home['body'], 'ts-video__frame'));

// ---- snow and a tree --------------------------------------------------
echo "\nSnow and a tree, with a greeting\n";
put($db, 'season_on', '1');
put($db, 'season_effect', 'snow');
put($db, 'season_ornament', 'tree');
put($db, 'season_intensity', 'heavy');
put($db, 'season_greeting', 'ZZ Happy Christmas');
put($db, 'season_accent', '#D62828');
put($db, 'season_place', 'home');
put($db, 'season_from', '');
put($db, 'season_to', '');

$home = get("$BASE/");
ok('the snow is there', str_contains($home['body'], 'ts-season--snow'));
ok('and plenty of it', str_contains($home['body'], 'data-season-count="70"'),
   (bool) preg_match('/data-season-count="(\d+)"/', $home['body'], $m) ? $m[1] . ' pieces' : 'no count');
ok('the tree is drawn, not downloaded',
   str_contains($home['body'], 'ts-ornament') && str_contains($home['body'], '<svg')
   && !preg_match('/ts-ornament[^>]*>\s*<img/', $home['body']));
ok('the greeting shows', str_contains($home['body'], 'ZZ Happy Christmas'));
ok('the chosen colour is used', str_contains($home['body'], '#D62828'));
ok('it is drawn behind the page and ignores the mouse',
   str_contains($home['body'], 'pointer-events: none'));
ok('it switches itself off for anyone who asked for less motion',
   str_contains($home['body'], 'prefers-reduced-motion'));

// ---- the home page only, or every page -------------------------------
echo "\nWhere it shows\n";
$about = get("$BASE/about");
ok('the home page only means the home page only',
   !str_contains($about['body'], 'ts-season--snow'));

put($db, 'season_place', 'all');
$about = get("$BASE/about");
ok('and every page means every page', str_contains($about['body'], 'ts-season--snow'));
put($db, 'season_place', 'home');

// ---- the dates do the remembering ------------------------------------
echo "\nThe dates\n";
put($db, 'season_from', date('Y-m-d', strtotime('+10 days')));
put($db, 'season_to', '');
$home = get("$BASE/");
ok('nothing shows before the day it goes up', !str_contains($home['body'], 'ts-season--snow'));

put($db, 'season_from', date('Y-m-d', strtotime('-10 days')));
put($db, 'season_to', date('Y-m-d', strtotime('-1 day')));
$home = get("$BASE/");
ok('and nothing shows after the day it comes down', !str_contains($home['body'], 'ts-season--snow'));

put($db, 'season_from', date('Y-m-d', strtotime('-2 days')));
put($db, 'season_to', date('Y-m-d', strtotime('+2 days')));
$home = get("$BASE/");
ok('it shows while today is between them', str_contains($home['body'], 'ts-season--snow'));

// ---- a lantern, with nothing falling ----------------------------------
echo "\nA lantern on its own\n";
put($db, 'season_effect', '');
put($db, 'season_ornament', 'lantern');
put($db, 'season_greeting', '');
$home = get("$BASE/");
ok('the lantern is drawn', str_contains($home['body'], 'ts-ornament'));
ok('with nothing falling', !str_contains($home['body'], 'class="ts-season '));
ok('and no empty greeting bar', !str_contains($home['body'], 'class="ts-greeting"'));

// ---- the suggestions are a calendar, and they are honest about it ----
echo "\nThe suggestions in the CMS\n";
$sugg = \App\Services\SeasonService::suggestions(new DateTimeImmutable('2026-12-15'));
ok('mid December suggests Christmas',
   ($sugg[0]['key'] ?? '') === 'christmas' || ($sugg[1]['key'] ?? '') === 'christmas',
   implode(', ', array_column($sugg, 'key')));
ok('and says it is on now', (bool) array_filter($sugg, static fn ($s) => $s['key'] === 'christmas' && $s['now']));

$april = \App\Services\SeasonService::suggestions(new DateTimeImmutable('2026-04-10'));
ok('April suggests the New Year',
   (bool) array_filter($april, static fn ($s) => $s['key'] === 'avurudu' && $s['now']),
   implode(', ', array_column($april, 'key')));

$sept = \App\Services\SeasonService::suggestions(new DateTimeImmutable('2026-09-10'));
ok('a quiet month suggests little or nothing', count($sept) <= 2,
   implode(', ', array_column($sept, 'key')));

// ---- the video strip ---------------------------------------------------
echo "\nThe video about the classes\n";
put($db, 'season_on', '0');
put($db, 'home_video_on', '1');
put($db, 'home_video_url', '');
$home = get("$BASE/");
ok('on with no link shows nothing', !str_contains($home['body'], 'ts-video__frame'));

put($db, 'home_video_url', 'https://www.youtube.com/watch?v=ZZtestVideo1');
put($db, 'home_video_title', 'ZZ More than a class');
put($db, 'home_video_subtitle', 'ZZ See how a lesson runs');
put($db, 'home_video_position', 'after_teacher');
$home = get("$BASE/");

ok('the strip is there', str_contains($home['body'], 'ts-video__frame'));
ok('with the heading the office typed', str_contains($home['body'], 'ZZ More than a class'));
ok('and the line under it', str_contains($home['body'], 'ZZ See how a lesson runs'));
ok('YouTube is not loaded until someone presses play',
   !str_contains($home['body'], '<iframe') && str_contains($home['body'], 'data-youtube="ZZtestVideo1"'));
ok('the thumbnail comes from the video itself',
   str_contains($home['body'], 'img.youtube.com/vi/ZZtestVideo1'));

// Moving it must actually move it.
$posOf = static function (string $html): array {
    $v = strpos($html, 'ts-video__frame');
    $teacher = strpos($html, 'ts-teacher');
    return [$v === false ? -1 : $v, $teacher === false ? -1 : $teacher];
};
[$vAfterTeacher, ] = $posOf($home['body']);
put($db, 'home_video_position', 'after_hero');
$home2 = get("$BASE/");
[$vAfterHero, ] = $posOf($home2['body']);
ok('moving it up the page moves it up the page',
   $vAfterHero > 0 && $vAfterTeacher > 0 && $vAfterHero < $vAfterTeacher,
   "after_hero at $vAfterHero, after_teacher at $vAfterTeacher");

// An MP4 goes to the browser's own player instead.
put($db, 'home_video_url', 'https://example.com/zz-class.mp4');
$home3 = get("$BASE/");
ok('an MP4 link gets a plain player',
   str_contains($home3['body'], '<video') && str_contains($home3['body'], 'zz-class.mp4'));
ok('and loads nothing until it is played',
   (bool) preg_match('/<video[^>]*preload="none"/', $home3['body']));

// ---- put it all back ---------------------------------------------------
echo "\nCleaning up\n";
foreach ($before as $k => $v) {
    if ($v === null) {
        $db->prepare("DELETE FROM site_content WHERE content_key = :k")->execute([':k' => $k]);
    } else {
        put($db, $k, $v);
    }
}
$left = 0;
foreach ($keys as $k) {
    $q->execute([':k' => $k]);
    $now = $q->fetchColumn();
    $now = $now === false ? null : (string) $now;
    if ($now !== $before[$k]) { $left++; }
}
ok('every setting is back as it was', $left === 0, "$left not restored");

$home = get("$BASE/");
ok('and the home page is back to normal', $home['code'] === 200, 'HTTP ' . $home['code']);

echo "\n" . str_repeat('=', 72) . "\n";
printf("%d checks, %d failed.\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
