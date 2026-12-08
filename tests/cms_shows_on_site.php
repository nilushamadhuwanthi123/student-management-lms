<?php

declare(strict_types=1);

/**
 * You change it in the CMS. Does the site change?
 *
 * tests/cms_saves.php answers a narrower question -- the CMS keeps
 * what you type -- and a field can pass that and still never reach
 * anyone: the value is in the database, the settings page shows it
 * back, and the page goes on showing the old words because the view
 * reads a different key, or was never wired to that field. From the
 * office's side it looks like the website is ignoring them, which is
 * exactly what the client reported.
 *
 * So this works one field at a time. For every free-text field on the
 * settings pages that control what people see: type a marker into
 * that one field, save, then open the pages it is supposed to appear
 * on and look for it. Then put the field back, and check it went
 * back.
 *
 * One field at a time is the point. Marking a whole form at once and
 * finding the marker somewhere proves only that one of its fields
 * works.
 *
 * Two kinds of page are watched, because the CMS has two audiences:
 * the public website (read with no session at all, and in the field's
 * own language -- a Sinhala field is checked on the Sinhala site), and
 * the portal the staff see once signed in, which is where the general
 * settings like the school's name belong.
 *
 * Development databases only -- between saving and restoring, the real
 * site really does say ZZSITE for a moment.
 *
 * Usage:  php tests/cms_shows_on_site.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base    = 'http://127.0.0.1/student-management-lms';
$ua      = 'LMS-cms-site/1.0';
$verbose = in_array('--verbose', array_slice($argv, 1), true);
$marker  = 'ZZSITE' . date('His');

$db = Database::connect();
[$sid, $who] = cmsSignIn($db, 'cst');

// Every page a visitor can reach without signing in.
$publicPages = ['/', '/about', '/features', '/contact', '/our-classes', '/timetable', '/events', '/downloads', '/enroll'];

$firstBranch = $db->query(
    "SELECT id FROM institutes WHERE status = 'active' ORDER BY id LIMIT 1"
)->fetchColumn();
if ($firstBranch !== false) {
    $publicPages[] = '/branches/' . (int) $firstBranch;
}

// Where staff see the school's own name and details.
$portalPages = ['/dashboard', '/students'];

/**
 * The settings pages this test walks, and who is supposed to see what
 * they hold. Everything else under /settings runs the school rather
 * than the site, and cms_saves.php covers those.
 */
$cmsPages = [
    '/settings'                    => 'portal',
    '/settings/site-content'       => 'public',
    '/settings/hero-media'         => 'public',
    '/settings/feature-visibility' => 'public',
    '/site-builder'                => 'public',
];

/**
 * Fields that correctly show nothing in the state this database is
 * in. Each is a conditional section, not a dead field, and the reason
 * is the condition. Kept here so a genuinely dead field cannot hide
 * among them.
 */
const CONDITIONAL = [
    'home_posters_'        => 'the posters band only appears once an ad has a poster image',
    '_empty_text'          => 'only shown when that list is empty, and it is not',
    'home_feature_online_' => 'only shown when a class is actually marked as online',
    'contact_whatsapp'     => 'becomes a wa.me link, so only the digits survive',
];

function conditionalReason(string $field): ?string
{
    foreach (CONDITIONAL as $fragment => $reason) {
        if (str_contains($field, $fragment)) {
            return $reason;
        }
    }

    return null;
}

/** The language a field is for: fields[si][...] is the Sinhala site. */
function languageOf(string $field): string
{
    return str_contains($field, '[si]') ? 'si' : 'en';
}

/**
 * Which of these pages show the text right now.
 *
 * Stops at the first one unless $all: a pass only needs to know that
 * it arrived somewhere, and asking every page every time turns this
 * into a quarter-hour run. The final sweep, which has to be sure
 * nothing of the test is left anywhere, asks for all of them.
 */
function showsOn(array $pages, string $base, string $ua, string $needle, string $lang, ?string $sid = null, bool $all = false): array
{
    $seen = [];
    foreach ($pages as $path) {
        $r = $sid === null ? cmsVisit($base . $path, $ua, $lang) : cmsReq($base . $path, $sid, $ua);
        if ($r['status'] === 200 && str_contains($r['body'], $needle)) {
            $seen[] = $path;
            if (!$all) {
                return $seen;
            }
        }
    }

    return $seen;
}

printf("Change it in the CMS -- does the site show it?\n%s\n\n", str_repeat('=', 68));
printf(
    "Signed in as %s.\n  %d public pages watched, in English and Sinhala.\n  %d portal pages watched.\n\n",
    $who,
    count($publicPages),
    count($portalPages)
);

$reaches = [];
$nowhere = [];
$notSaved = [];
$conditional = [];
$restoreFailed = [];
$fieldsSeen = 0;

foreach ($cmsPages as $path => $audience) {
    $page = cmsReq($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        printf("  %-34s could not be opened (HTTP %d)\n", $path, $page['status']);
        continue;
    }
    $doc = cmsDom($page['body']);
    if ($doc === null) {
        continue;
    }

    foreach ($doc->getElementsByTagName('form') as $form) {
        /** @var DOMElement $form */
        $action = $form->getAttribute('action');
        $actionPath = (string) parse_url($action !== '' ? $action : $path, PHP_URL_PATH);
        $actionPath = preg_replace('#^/student-management-lms#', '', $actionPath) ?: $path;

        if (cmsSkipReason($form, $actionPath) !== null) {
            continue;
        }

        $fields = cmsFieldsOf($form);
        $editable = array_values(array_filter($fields, 'cmsEditable'));
        if ($editable === []) {
            continue;
        }

        $before = cmsPayload($fields, null);

        foreach ($editable as $f) {
            $name = $f['name'];
            $fieldsSeen++;
            $label = sprintf('%-28s %s', $path, $name);

            $post = cmsPayload(
                $fields,
                static fn (string $v): string => trim($v) === '' ? $marker : $v . ' ' . $marker,
                $name
            );
            cmsReq($base . $actionPath, $sid, $ua, $post);

            $kept = str_contains(cmsReq($base . $path, $sid, $ua)['body'], $marker);
            $seen = [];
            if ($kept) {
                $seen = $audience === 'portal'
                    ? showsOn($portalPages, $base, $ua, $marker, 'en', $sid)
                    : showsOn($publicPages, $base, $ua, $marker, languageOf($name));
            }

            // Back it goes, every time, before anything else is touched.
            cmsReq($base . $actionPath, $sid, $ua, $before);
            if (str_contains(cmsReq($base . $path, $sid, $ua)['body'], $marker)) {
                $restoreFailed[] = $label;
            }

            if (!$kept) {
                $notSaved[] = $label;
                printf("  not saved    %s\n", $label);
                continue;
            }
            if ($seen !== []) {
                $reaches[$label] = $seen;
                if ($verbose) {
                    printf("  shows on     %s   ->  %s\n", $label, implode(' ', $seen));
                }
                continue;
            }

            $why = conditionalReason($name);
            if ($why !== null) {
                $conditional[] = $label . '   (' . $why . ')';
                continue;
            }
            $nowhere[] = $label;
            printf("  NOT SHOWN    %s\n", $label);
        }
    }
}

// ------------------------------------------------------------- report

printf(
    "\n%d field%s typed into, one at a time.\n  %d reach the page they belong on.\n  %d correctly wait for a condition.\n",
    $fieldsSeen,
    $fieldsSeen === 1 ? '' : 's',
    count($reaches),
    count($conditional)
);

if ($verbose && $conditional !== []) {
    echo "\nWaiting for a condition:\n";
    foreach ($conditional as $line) {
        echo '  ' . $line . "\n";
    }
}

if ($notSaved !== []) {
    printf("\n%d FIELD%s DID NOT SAVE AT ALL\n", count($notSaved), count($notSaved) === 1 ? '' : 'S');
    foreach ($notSaved as $line) {
        echo '  ' . $line . "\n";
    }
}

if ($nowhere !== []) {
    printf("\n%d FIELD%s SAVED BUT CHANGED NOTHING ANYONE CAN SEE\n", count($nowhere), count($nowhere) === 1 ? '' : 'S');
    echo "  The office can type these and nobody will ever see the change.\n";
    foreach ($nowhere as $line) {
        echo '  ' . $line . "\n";
    }
}

if ($restoreFailed !== []) {
    echo "\nCOULD NOT PUT THESE BACK -- CHECK BY HAND:\n";
    foreach ($restoreFailed as $line) {
        echo '  ' . $line . "\n";
    }
}

// Nothing of this test may be left where anyone could read it.
$stillThere = array_merge(
    showsOn($publicPages, $base, $ua, $marker, 'en', null, true),
    showsOn($publicPages, $base, $ua, $marker, 'si', null, true),
    showsOn($portalPages, $base, $ua, $marker, 'en', $sid, true)
);
if ($stillThere !== []) {
    printf("\nTHE MARKER IS STILL ON THE LIVE SITE: %s\n", implode(' ', array_unique($stillThere)));
}

$left = (int) $db->query("SELECT COUNT(*) FROM site_content WHERE content_value LIKE '%ZZSITE%'")->fetchColumn()
      + (int) $db->query("SELECT COUNT(*) FROM system_settings WHERE setting_value LIKE '%ZZSITE%'")->fetchColumn();
if ($left > 0) {
    printf("\n%d stored value%s still carry the marker.\n", $left, $left === 1 ? '' : 's');
}

cmsSignOut($sid);

$bad = count($notSaved) + count($nowhere) + count($restoreFailed) + count($stillThere) + $left;
if ($bad === 0) {
    echo "\nEvery field the office can type into reaches the page it belongs on. OK\n";
}

exit($bad === 0 ? 0 : 1);
