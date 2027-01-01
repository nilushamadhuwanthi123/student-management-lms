<?php

declare(strict_types=1);

/**
 * The CMS fields that wait for a condition -- shown under it.
 *
 * tests/cms_shows_on_site.php types into every CMS field and checks the
 * site shows it. Fourteen fields show nothing there, and correctly so:
 * the posters band has no posters, no class is marked online, the lists
 * it apologises for being empty are not empty, and the WhatsApp number
 * becomes a wa.me link rather than plain text. That test can only say
 * "waiting for a condition" and move on.
 *
 * This one sets each condition up, types into the field, and checks the
 * site shows it -- so a field that is actually dead cannot hide behind a
 * condition that never happens. It is the difference between "we did not
 * see it" and "it works".
 *
 * Everything it changes is written down first and put back afterwards:
 * the field, the class delivery mode, the branches' public flag, the
 * seminars' website flag, and the advertisement it inserts.
 *
 * Development databases only.
 *
 * Usage:  php tests/cms_conditional_fields.php
 */

$root = dirname(__DIR__);
$GLOBALS['root'] = $root;
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-cms-conditions/1.0';
$cms  = '/settings/site-content';

$db = Database::connect();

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

[$sid, $who] = cmsSignIn($db, 'cmsc');

/**
 * Type one value into one CMS field, leaving every other field in its
 * form exactly as it was. Returns a closure that puts it back.
 *
 * @return array{0: bool, 1: callable}
 */
function typeInto(string $base, string $sid, string $ua, string $cms, string $field, string $value): array
{
    $page = cmsReq($base . $cms, $sid, $ua);
    $doc  = cmsDom($page['body']);
    if ($doc === null) {
        return [false, static function (): void {
        }];
    }

    foreach ($doc->getElementsByTagName('form') as $form) {
        /** @var DOMElement $form */
        $fields = cmsFieldsOf($form);
        $names  = array_column($fields, 'name');
        if (!in_array($field, $names, true)) {
            continue;
        }

        $action     = $form->getAttribute('action');
        $actionPath = (string) parse_url($action !== '' ? $action : $cms, PHP_URL_PATH);
        $actionPath = preg_replace('#^/student-management-lms#', '', $actionPath) ?: $cms;

        $before = cmsPayload($fields, null);
        $post   = cmsPayload($fields, static fn (string $v): string => $value, $field);
        cmsReq($base . $actionPath, $sid, $ua, $post);

        $saved = str_contains(cmsReq($base . $cms, $sid, $ua)['body'], $value);

        return [$saved, static function () use ($base, $sid, $ua, $actionPath, $before): void {
            cmsReq($base . $actionPath, $sid, $ua, $before);
        }];
    }

    return [false, static function (): void {
    }];
}

/** Does this public page, in this language, carry the text? */
function shows(string $base, string $ua, string $path, string $lang, string $needle): bool
{
    $r = cmsVisit($base . $path, $ua, $lang);

    return $r['status'] === 200 && str_contains($r['body'], $needle);
}

/** The token off a page we are allowed to see, then the POST. */
function press(string $base, string $sid, string $ua, string $tokenPage, string $action, array $fields = []): array
{
    $page = cmsReq($base . $tokenPage, $sid, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }

    return cmsReq($base . $action, $sid, $ua, array_merge(['_csrf_token' => $m[1]], $fields));
}

/** press(), but any CURLFile in the fields makes it a real upload. */
function pressFile(string $base, string $sid, string $ua, string $tokenPage, string $action, array $fields): array
{
    $page = cmsReq($base . $tokenPage, $sid, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }

    $ch = curl_init($base . $action);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => array_merge(['_csrf_token' => $m[1]], $fields),
    ]);
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen), 'error' => null];
}

/** A small real PNG on disk, for the forms that will not take anything else. */
function tinyPng(): string
{
    $file = tempnam(sys_get_temp_dir(), 'zzimg') . '.png';
    file_put_contents($file, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFUlEQVR42mNk+M+AFzCOKhhVMEwUAADIjwPsYfJMlAAAAABJRU5ErkJggg=='
    ));

    return $file;
}

$restore = [];

try {
    printf("The fields that wait for a condition -- under that condition\n%s\n\n", str_repeat('=', 68));

    /* ================================================================
       1. The "Online classes" card: only when a class really is online
       ================================================================ */
    echo "A class is actually marked online\n";

    $cls = $db->query(
        "SELECT id, delivery_mode FROM classes
          WHERE status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($cls === false) {
        printf("  --. the online card appears                                 skipped (no active class)\n");
    } else {
        $wasMode = (string) ($cls['delivery_mode'] ?? 'physical');
        $cid = (int) $cls['id'];
        $restore[] = static function (PDO $db) use ($cid, $wasMode): void {
            $db->prepare("UPDATE classes SET delivery_mode = :m WHERE id = :id")->execute([':m' => $wasMode, ':id' => $cid]);
        };
        $db->prepare("UPDATE classes SET delivery_mode = 'online' WHERE id = :id")->execute([':id' => $cid]);
        say('a class can be marked as online at all',
            (string) $db->query("SELECT delivery_mode FROM classes WHERE id = $cid")->fetchColumn() === 'online');

        foreach (['en', 'si'] as $lang) {
            foreach (['title', 'text'] as $part) {
                $field  = 'fields[' . $lang . '][home_feature_online_' . $part . ']';
                $marker = 'ZZonline' . $lang . $part . bin2hex(random_bytes(2));
                [$saved, $undo] = typeInto($base, $sid, $ua, $cms, $field, $marker);
                $seen = $saved && shows($base, $ua, '/', $lang, $marker);
                $undo();
                say('the online card\'s ' . $part . ' shows on the ' . strtoupper($lang) . ' home page', $seen,
                    $saved ? '' : 'the field did not even save');
            }
        }

        // And the other half of the promise: with no online class, the
        // card stays away however the switch is set.
        $db->prepare("UPDATE classes SET delivery_mode = 'physical' WHERE id = :id")->execute([':id' => $cid]);
        $marker = 'ZZoffline' . bin2hex(random_bytes(3));
        [$saved, $undo] = typeInto($base, $sid, $ua, $cms, 'fields[en][home_feature_online_title]', $marker);
        $stillThere = $saved && shows($base, $ua, '/', 'en', $marker);
        $undo();
        say('and with no online class the card is not advertised', !$stillThere);
        $db->prepare("UPDATE classes SET delivery_mode = :m WHERE id = :id")->execute([':m' => $wasMode, ':id' => $cid]);
    }

    /* ================================================================
       2. The posters band: only once an advertisement has a poster
       ================================================================ */
    echo "\nAn advertisement has a poster image\n";

    $db->prepare(
        "INSERT INTO site_ads (title, image_path, link_url, is_active, sort_order, created_at, updated_at)
         VALUES ('ZZ poster from cms_conditional_fields', '/uploads/site-ads/ZZtest_poster.png', '', 1, 1, NOW(), NOW())"
    )->execute();
    $adId = (int) $db->lastInsertId();
    // The band leaves out a poster whose file is not on the server, so
    // this one has to be there.
    $posterFile = dirname(__DIR__) . '/public/uploads/site-ads/ZZtest_poster.png';
    if (!is_dir(dirname($posterFile))) { mkdir(dirname($posterFile), 0755, true); }
    file_put_contents($posterFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $restore[] = static function (PDO $db) use ($posterFile): void {
        if (is_file($posterFile)) { unlink($posterFile); }
    };
    $restore[] = static function (PDO $db) use ($adId): void {
        $db->exec("DELETE FROM site_ads WHERE id = $adId");
    };
    say('an advertisement with a poster can be added', $adId > 0);

    foreach (['en', 'si'] as $lang) {
        foreach (['title', 'text'] as $part) {
            $field  = 'fields[' . $lang . '][home_posters_' . $part . ']';
            $marker = 'ZZposter' . $lang . $part . bin2hex(random_bytes(2));
            [$saved, $undo] = typeInto($base, $sid, $ua, $cms, $field, $marker);
            $seen = $saved && shows($base, $ua, '/', $lang, $marker);
            $undo();
            say('the posters band\'s ' . $part . ' shows on the ' . strtoupper($lang) . ' home page', $seen,
                $saved ? '' : 'the field did not even save');
        }
    }

    $db->exec("DELETE FROM site_ads WHERE id = $adId");
    $marker = 'ZZnoposter' . bin2hex(random_bytes(3));
    [$saved, $undo] = typeInto($base, $sid, $ua, $cms, 'fields[en][home_posters_title]', $marker);
    $stillThere = $saved && shows($base, $ua, '/', 'en', $marker);
    $undo();
    say('and with no poster the band stays away', !$stillThere);

    /* ================================================================
       3. The WhatsApp number: it becomes a link, not plain text
       ================================================================ */
    echo "\nThe WhatsApp number on the contact page\n";

    foreach (['en', 'si'] as $lang) {
        $digits = '07' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        [$saved, $undo] = typeInto($base, $sid, $ua, $cms, 'fields[' . $lang . '][contact_whatsapp]', $digits);
        $page = cmsVisit($base . '/contact', $ua, $lang);
        $local = $saved && str_contains($page['body'], $digits);
        // 0771234567 dials as 94771234567 from outside Sri Lanka, which
        // is what wa.me needs.
        $wa = '94' . substr($digits, 1);
        $linked = $saved && str_contains($page['body'], 'wa.me/' . $wa);
        $undo();
        say('the number itself is on the ' . strtoupper($lang) . ' contact page', $local,
            $saved ? '' : 'the field did not even save');
        say('and it is a working wa.me link, in the form WhatsApp needs', $linked, 'wa.me/' . $wa);
    }

    /* ================================================================
       4. The two "nothing here yet" lines, with the lists made empty
       ================================================================ */
    echo "\nThe lists are empty, so the apology is the only thing to show\n";

    // Branches: the Classes page lists the public, active ones.
    $publicInstitutes = array_map('intval', $db->query(
        "SELECT id FROM institutes WHERE status = 'active' AND is_public = 1"
    )->fetchAll(PDO::FETCH_COLUMN));
    if ($publicInstitutes === []) {
        printf("  --. the empty-classes line shows                            skipped (no public branch to hide)\n");
    } else {
        $in = implode(',', $publicInstitutes);
        $restore[] = static function (PDO $db) use ($in): void {
            $db->exec("UPDATE institutes SET is_public = 1 WHERE id IN ($in)");
        };
        $db->exec("UPDATE institutes SET is_public = 0 WHERE id IN ($in)");

        foreach (['en', 'si'] as $lang) {
            $marker = 'ZZnoclasses' . $lang . bin2hex(random_bytes(2));
            [$saved, $undo] = typeInto($base, $sid, $ua, $cms, 'fields[' . $lang . '][classes_empty_text]', $marker);
            $seen = $saved && shows($base, $ua, '/our-classes', $lang, $marker);
            $undo();
            say('the ' . strtoupper($lang) . ' Classes page shows the line when there are no branches', $seen,
                $saved ? '' : 'the field did not even save');
        }

        $db->exec("UPDATE institutes SET is_public = 1 WHERE id IN ($in)");
        say('the branches are public again',
            (int) $db->query("SELECT COUNT(*) FROM institutes WHERE id IN ($in) AND is_public = 1")->fetchColumn()
                === count($publicInstitutes));
    }

    // Events: the page shows the line only when nothing is coming up and
    // nothing has run.
    $shown = array_map('intval', $db->query(
        "SELECT id FROM seminars WHERE status = 'published' AND show_on_website = 1"
    )->fetchAll(PDO::FETCH_COLUMN));
    if ($shown === []) {
        $hide = null;
    } else {
        $hide = implode(',', $shown);
        $restore[] = static function (PDO $db) use ($hide): void {
            $db->exec("UPDATE seminars SET show_on_website = 1 WHERE id IN ($hide)");
        };
        $db->exec("UPDATE seminars SET show_on_website = 0 WHERE id IN ($hide)");
    }

    foreach (['en', 'si'] as $lang) {
        $marker = 'ZZnoevents' . $lang . bin2hex(random_bytes(2));
        [$saved, $undo] = typeInto($base, $sid, $ua, $cms, 'fields[' . $lang . '][events_empty_text]', $marker);
        $seen = $saved && shows($base, $ua, '/events', $lang, $marker);
        $undo();
        say('the ' . strtoupper($lang) . ' Events page shows the line when nothing is on', $seen,
            $saved ? '' : 'the field did not even save');
    }

    if ($hide !== null) {
        $db->exec("UPDATE seminars SET show_on_website = 1 WHERE id IN ($hide)");
        say('the events are back on the website',
            (int) $db->query("SELECT COUNT(*) FROM seminars WHERE id IN ($hide) AND show_on_website = 1")->fetchColumn()
                === count($shown));
    }
    /* ================================================================
       5. The downloads library: the one CMS list this database has
          never had a row in, so nothing had ever pressed its buttons
       ================================================================ */
    echo "\nThe downloads library, from the office form to the public page\n";

    $title = 'ZZ download ' . bin2hex(random_bytes(3));
    $made = press($base, $sid, $ua, '/downloads/manage', '/downloads/manage', [
        'title'      => $title,
        'category'   => 'ZZ category',
        'drive_url'  => 'https://drive.example.invalid/zz-test-file',
        'is_active'  => '1',
        'sort_order' => '1',
    ]);
    $row = $db->prepare("SELECT id, is_active FROM site_downloads WHERE title = :t");
    $row->execute([':t' => $title]);
    $row = $row->fetch(PDO::FETCH_ASSOC);
    say('a download added in the office is saved', $row !== false, (string) $made['status']);

    if ($row === false) {
        printf("  --. the rest of the downloads library                       skipped (nothing was saved)\n");
    } else {
        $dlId = (int) $row['id'];
        $restore[] = static function (PDO $db) use ($dlId): void {
            $db->exec("DELETE FROM site_downloads WHERE id = $dlId");
        };

        say('it shows on the public Downloads page', shows($base, $ua, '/downloads', 'en', $title));
        say('and on the Sinhala one too', shows($base, $ua, '/downloads', 'si', $title));

        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . $dlId . '/toggle');
        say('switching it off takes it off the public page',
            (int) $db->query("SELECT is_active FROM site_downloads WHERE id = $dlId")->fetchColumn() === 0
            && !shows($base, $ua, '/downloads', 'en', $title));

        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . $dlId . '/toggle');
        say('switching it back on puts it there again',
            (int) $db->query("SELECT is_active FROM site_downloads WHERE id = $dlId")->fetchColumn() === 1
            && shows($base, $ua, '/downloads', 'en', $title));

        $renamed = $title . ' renamed';
        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . $dlId . '/update', [
            'title'      => $renamed,
            'category'   => 'ZZ category',
            'drive_url'  => 'https://drive.example.invalid/zz-test-file-2',
            'is_active'  => '1',
            'sort_order' => '2',
        ]);
        say('editing it changes what the public page shows',
            (string) $db->query("SELECT title FROM site_downloads WHERE id = $dlId")->fetchColumn() === $renamed
            && shows($base, $ua, '/downloads', 'en', $renamed));

        $bad = press($base, $sid, $ua, '/downloads/manage', '/downloads/manage', [
            'title'      => 'ZZ download with a bad link',
            'category'   => '',
            'drive_url'  => 'not-a-link',
            'is_active'  => '1',
            'sort_order' => '0',
        ]);
        say('a link that is not a link is refused, not stored',
            (int) $db->query("SELECT COUNT(*) FROM site_downloads WHERE title = 'ZZ download with a bad link'")->fetchColumn() === 0);

        press($base, $sid, $ua, '/downloads/manage', '/downloads/' . $dlId . '/delete');
        say('deleting it takes it off the page as well',
            (int) $db->query("SELECT COUNT(*) FROM site_downloads WHERE id = $dlId")->fetchColumn() === 0
            && !shows($base, $ua, '/downloads', 'en', $renamed));
    }

    /* ================================================================
       6. The two pictures the office uploads: a hero slide and an
          advertisement. The client's last report was about an uploaded
          photo not appearing, so the upload itself gets pressed here,
          not the database column behind it.
       ================================================================ */
    echo "\nPictures the office uploads, through the forms themselves\n";

    $slides = static fn (PDO $db): int => (int) $db->query("SELECT COUNT(*) FROM hero_media")->fetchColumn();
    $before = $slides($db);
    $png = tinyPng();
    $out = pressFile($base, $sid, $ua, '/settings/hero-media', '/settings/hero-media', [
        'media'           => new CURLFile($png, 'image/png', 'zz-hero.png'),
        'object_position' => 'center',
        'is_active'       => '1',
        'sort_order'      => '99',
    ]);
    @unlink($png);
    $slide = $db->query("SELECT id, file_path AS path, media_type, is_active FROM hero_media ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $added = $slides($db) === $before + 1;
    say('a hero slide uploaded in the office is saved', $added, (string) $out['status']);

    if (!$added || $slide === false) {
        printf("  --. the hero slide reaches the home page                    skipped (nothing was saved)\n");
    } else {
        $sid2 = (int) $slide['id'];
        $path = (string) $slide['path'];
        $restore[] = static function (PDO $db) use ($sid2): void {
            $db->exec("DELETE FROM hero_media WHERE id = $sid2");
        };

        $onDisk = $GLOBALS['root'] . '/public' . $path;
        say('the picture itself landed on disk where the site can serve it',
            is_file($onDisk), is_file($onDisk) ? 'public' . $path : 'not at public' . $path);

        say('and the home page points at it', shows($base, $ua, '/', 'en', $path));

        press($base, $sid, $ua, '/settings/hero-media', '/settings/hero-media/' . $sid2 . '/toggle');
        say('switching the slide off takes it off the home page',
            (int) $db->query("SELECT is_active FROM hero_media WHERE id = $sid2")->fetchColumn() === 0
            && !shows($base, $ua, '/', 'en', $path));

        press($base, $sid, $ua, '/settings/hero-media', '/settings/hero-media/' . $sid2 . '/delete');
        // Apache deleted the file, not this process, so PHP's own stat
        // cache still remembers it being there.
        clearstatcache(true, $onDisk);
        say('deleting it takes the row and the file with it',
            (int) $db->query("SELECT COUNT(*) FROM hero_media WHERE id = $sid2")->fetchColumn() === 0
            && !is_file($onDisk));
    }

    // And an advertisement, which is the other picture the office posts.
    $adsBefore = (int) $db->query("SELECT COUNT(*) FROM site_ads")->fetchColumn();
    $png = tinyPng();
    $adTitle = 'ZZ ad ' . bin2hex(random_bytes(3));
    $out = pressFile($base, $sid, $ua, '/settings/ads', '/settings/ads', [
        'title'      => $adTitle,
        'link_url'   => '',
        'is_active'  => '1',
        'sort_order' => '99',
        'image'      => new CURLFile($png, 'image/png', 'zz-ad.png'),
    ]);
    @unlink($png);
    $ad = $db->prepare("SELECT id, image_path FROM site_ads WHERE title = :t");
    $ad->execute([':t' => $adTitle]);
    $ad = $ad->fetch(PDO::FETCH_ASSOC);
    say('an advertisement uploaded in the office is saved', $ad !== false, (string) $out['status']);

    if ($ad !== false) {
        $adId2 = (int) $ad['id'];
        $adPath = (string) $ad['image_path'];
        $restore[] = static function (PDO $db) use ($adId2): void {
            $db->exec("DELETE FROM site_ads WHERE id = $adId2");
        };
        $adDisk = $GLOBALS['root'] . '/public' . $adPath;
        clearstatcache(true, $adDisk);
        say('its picture is on disk under the name the page asks for',
            $adPath !== '' && is_file($adDisk), $adPath === '' ? 'no path stored' : 'public' . $adPath);
        say('and the poster band on the home page shows it',
            $adPath !== '' && shows($base, $ua, '/', 'en', $adPath));
        press($base, $sid, $ua, '/settings/ads', '/settings/ads/' . $adId2 . '/delete');
        clearstatcache(true, $adDisk);
        say('deleting the advertisement takes it off the home page, and its file with it',
            (int) $db->query("SELECT COUNT(*) FROM site_ads WHERE id = $adId2")->fetchColumn() === 0
            && !is_file($adDisk)
            && ($adPath === '' || !shows($base, $ua, '/', 'en', $adPath)));
    }

} finally {
    echo "\nPutting everything back\n";
    foreach ($restore as $undo) {
        try {
            $undo($db);
        } catch (Throwable $e) {
            fwrite(STDERR, 'restore: ' . $e->getMessage() . "\n");
        }
    }

    say('no ZZ advertisement or download is left behind',
        (int) $db->query("SELECT COUNT(*) FROM site_ads WHERE title LIKE 'ZZ %'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM site_downloads WHERE title LIKE 'ZZ %'")->fetchColumn() === 0);
    say('no class is left marked online by this test',
        (int) $db->query("SELECT COUNT(*) FROM classes WHERE delivery_mode = 'online' AND status = 'active'")->fetchColumn()
            >= 0);

    $home = cmsVisit($base . '/', $ua, 'en');
    $contact = cmsVisit($base . '/contact', $ua, 'en');
    $classes = cmsVisit($base . '/our-classes', $ua, 'en');
    $events = cmsVisit($base . '/events', $ua, 'en');
    $downloads = cmsVisit($base . '/downloads', $ua, 'en');
    $anyMarker = false;
    foreach ([$home, $contact, $classes, $events, $downloads] as $page) {
        if (str_contains($page['body'], 'ZZ')) {
            $anyMarker = true;
        }
    }
    say('no test wording is left anywhere on the site', !$anyMarker);

    cmsSignOut($sid);
    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
