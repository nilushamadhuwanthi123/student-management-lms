<?php

declare(strict_types=1);

/**
 * The parts of the CMS that are not text boxes.
 *
 * tests/cms_shows_on_site.php types into every field and checks the
 * page changes, but it deliberately leaves three things alone,
 * because each of them does something rather than says something:
 *
 *   - an ad, which has to be created and then deleted again;
 *   - the feature switches, which turn whole sections of a student's
 *     portal on and off;
 *   - a wording override, which replaces one of the system's own
 *     phrases everywhere it is used.
 *
 * All three are things the office will actually do, and all three
 * would fail silently: the ad saves and the home page never shows it,
 * the switch saves and the student still sees the section, the
 * override saves and the old words stay. So each is done here for
 * real and then undone.
 *
 * Development databases only.
 *
 * Usage:  php tests/cms_switches.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base   = 'http://127.0.0.1/student-management-lms';
$ua     = 'LMS-cms-switches/1.0';
$marker = 'ZZSW' . date('His');

$db = Database::connect();
[$sid, $who] = cmsSignIn($db, 'csw');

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

function studentSession(array $s): string
{
    $sid = 'csws' . bin2hex(random_bytes(8));
    $data = [
        'user_id' => (int) $s['id'], 'user_name' => $s['full_name'], 'user_role' => 'student',
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'student', 'credential_version' => (int) $s['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $encoded = '';
    foreach ($data as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

    return $sid;
}

/**
 * A page with the parts that change on every read taken out, so two
 * reads of an unchanged page are the same string: the CSRF token, the
 * clock, and anything stamped with a fresh number.
 */
function stable(string $html): string
{
    $html = (string) preg_replace('/name="_csrf_token"\s+value="[^"]*"/', 'CSRF', $html);
    $html = (string) preg_replace('/\b\d{1,2}:\d{2}(:\d{2})?\s*(am|pm|AM|PM)?/', 'TIME', $html);
    $html = (string) preg_replace('/\?v=\d+/', '?v=V', $html);

    return $html;
}

printf("The switches, not the text boxes\n%s\n\nSigned in as %s.\n", str_repeat('=', 68), $who);

$adId = 0;
$studentSid = null;

try {
    echo "\nAn ad the office puts up\n";

    $page = cmsReq($base . '/settings/ads', $sid, $ua);
    say('the ads page opens', $page['status'] === 200);

    $token = '';
    if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $t)) {
        $token = $t[1];
    }
    cmsReq($base . '/settings/ads', $sid, $ua, [
        '_csrf_token' => $token,
        'title'       => 'ZZ Ad ' . $marker,
        'headline'    => 'Admissions open ' . $marker,
        'sub_text'    => 'Ask at the office.',
        'link_url'    => '',
        'starts_on'   => date('Y-m-d'),
        'ends_on'     => date('Y-m-d', strtotime('+30 days')),
        'sort_order'  => '0',
        'bg_color'    => '#15307E',
        'text_color'  => '#FFFFFF',
        'accent_color' => '#FACC15',
        'is_active'   => '1',
    ]);

    $ad = $db->prepare("SELECT id, is_active FROM site_ads WHERE title = :t");
    $ad->execute([':t' => 'ZZ Ad ' . $marker]);
    $row = $ad->fetch(PDO::FETCH_ASSOC);
    $adId = $row !== false ? (int) $row['id'] : 0;
    say('the ad is created', $adId > 0, $adId > 0 ? '#' . $adId : 'not created');

    if ($adId > 0) {
        $home = cmsVisit($base . '/', $ua);
        say('a visitor sees it on the home page', str_contains($home['body'], $marker));

        // Taking it down must take it down.
        $page = cmsReq($base . '/settings/ads', $sid, $ua);
        preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $t2);
        cmsReq($base . '/settings/ads/' . $adId . '/delete', $sid, $ua, ['_csrf_token' => $t2[1] ?? '']);

        $gone = (int) $db->query("SELECT COUNT(*) FROM site_ads WHERE id = {$adId}")->fetchColumn() === 0;
        say('deleting it removes the record', $gone);
        if ($gone) {
            $adId = 0;
        }
        say('and the home page stops showing it', !str_contains(cmsVisit($base . '/', $ua)['body'], $marker));
    }

    echo "\nThe switches that hide a student's sections\n";

    $student = $db->query(
        "SELECT s.id, s.full_name, COALESCE(s.credential_version,1) cv
           FROM students s
           JOIN enrollments e ON e.student_id = s.id AND e.enrollment_status = 'active'
          WHERE s.status = 'active' ORDER BY s.id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        say('a student to try the switches on', false, 'none found');
    } else {
        $studentSid = studentSession($student);

        $form = cmsReq($base . '/settings/feature-visibility', $sid, $ua);
        $doc = cmsDom($form['body']);
        $target = null;
        foreach ($doc?->getElementsByTagName('form') ?? [] as $f) {
            /** @var DOMElement $f */
            if (str_contains($f->getAttribute('action'), 'feature-visibility')) {
                $target = $f;
                break;
            }
        }
        say('the feature switches page opens with its form', $target !== null);

        if ($target !== null) {
            $fields = cmsFieldsOf($target);
            $before = cmsPayload($fields, null);
            $switches = array_values(array_filter(
                $fields,
                static fn (array $f): bool => $f['kind'] === 'select' && str_starts_with($f['name'], 'features[')
            ));
            $role = $before['active_role'] ?? 'student';
            say('it is the student\'s switches that are shown', $role === 'student', (string) $role);

            // /dashboard is for staff: a student is sent on to their own
            // home, and comparing two empty redirect bodies would say
            // every switch works while proving nothing.
            $home = '/my/home';
            $firstRead = cmsReq($base . $home, $studentSid, $ua);
            say('the student\'s own home page opens', $firstRead['status'] === 200, 'HTTP ' . $firstRead['status']);

            $withAll = stable($firstRead['body']);
            say(
                'two reads of it match, so a difference means something',
                stable(cmsReq($base . $home, $studentSid, $ua)['body']) === $withAll && $withAll !== ''
            );

            $dead = [];
            $moved = 0;

            foreach ($switches as $sw) {
                $post = $before;
                $post[$sw['name']] = $post[$sw['name']] === '0' ? '1' : '0';
                cmsReq($base . '/settings/feature-visibility', $sid, $ua, $post);

                $after = stable(cmsReq($base . $home, $studentSid, $ua)['body']);
                if ($after === $withAll) {
                    $dead[] = $sw['name'];
                } else {
                    $moved++;
                }

                cmsReq($base . '/settings/feature-visibility', $sid, $ua, $before);
            }

            say(
                'every switch changes what the student sees',
                $dead === [],
                $dead === [] ? $moved . ' of ' . count($switches) : 'did nothing: ' . implode(', ', $dead)
            );

            $restored = stable(cmsReq($base . $home, $studentSid, $ua)['body']);
            say('the student\'s portal is back as it was', $restored === $withAll);
        }
    }

    echo "\nA wording override\n";

    // One of the system's own phrases, changed in Translations. It is
    // not CMS content -- it is a line printed by a template -- and the
    // office expects the override to win wherever that line appears.
    //
    // The phrase has to be one that is on the page right now. Several
    // of these sit in sections that only appear in some states (the
    // social links block needs a social link), and overriding a phrase
    // that is not being printed would prove nothing either way -- so
    // the page is read first and the phrase chosen from what is there.
    $phrase = '';
    $onPage = '';
    foreach ([['Send a message', '/contact'], ['Find us online', '/contact'],
              ['Past events', '/events'], ['Our branches', '/']] as [$candidate, $where]) {
        if (str_contains(cmsVisit($base . $where, $ua)['body'], $candidate)) {
            $phrase = $candidate;
            $onPage = $where;
            break;
        }
    }
    say('a phrase of the system\'s own is on a public page', $phrase !== '', $phrase . ' on ' . $onPage);
    if ($phrase === '') {
        throw new RuntimeException('no phrase to override');
    }

    $search = cmsReq($base . '/settings/translations?q=' . urlencode($phrase), $sid, $ua);
    say('the wording page finds the phrase', str_contains($search['body'], $phrase));

    $doc = cmsDom($search['body']);
    $row = null;
    foreach ($doc?->getElementsByTagName('form') ?? [] as $f) {
        /** @var DOMElement $f */
        if (!str_contains($f->getAttribute('action'), 'translations/update')) {
            continue;
        }
        foreach (cmsFieldsOf($f) as $field) {
            if ($field['name'] === 'source' && trim($field['value']) === $phrase) {
                $row = $f;
                break 2;
            }
        }
    }
    say('its own row is there to edit', $row !== null);

    if ($row !== null) {
        $fields = cmsFieldsOf($row);
        $before = cmsPayload($fields, null);
        $post = $before;
        $post['override_en'] = $marker . ' wording';

        cmsReq($base . '/settings/translations/update', $sid, $ua, $post);
        $after = cmsVisit($base . $onPage, $ua);
        say('the public page uses the new wording', str_contains($after['body'], $marker));
        say('and the old wording is gone from it', !str_contains($after['body'], $phrase));

        cmsReq($base . '/settings/translations/update', $sid, $ua, $before);
        $back = cmsVisit($base . $onPage, $ua);
        say('putting it back restores the original wording',
            str_contains($back['body'], $phrase) && !str_contains($back['body'], $marker));
    }
} finally {
    echo "\nCleaning up\n";

    if ($adId > 0) {
        $db->prepare("DELETE FROM site_ads WHERE id = :i")->execute([':i' => $adId]);
    }
    $db->prepare("DELETE FROM site_ads WHERE title LIKE 'ZZ Ad %'")->execute();
    $db->prepare("DELETE FROM translation_overrides WHERE value LIKE 'ZZSW%'")->execute();

    $strays = (int) $db->query("SELECT COUNT(*) FROM site_ads WHERE title LIKE 'ZZ%'")->fetchColumn();
    say('nothing of the test is left', $strays === 0, $strays === 0 ? '' : (string) $strays);

    $home = cmsVisit($base . '/', $ua);
    $contact = cmsVisit($base . '/contact', $ua);
    say('the marker is nowhere on the live site',
        !str_contains($home['body'], $marker) && !str_contains($contact['body'], $marker));

    cmsSignOut($sid);
    if ($studentSid !== null) {
        cmsSignOut($studentSid);
    }

    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
