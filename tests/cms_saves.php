<?php

declare(strict_types=1);

/**
 * Does the CMS actually save what you type into it?
 *
 * Every fault the client found in testing was the same shape: a field
 * you can fill, a page that says saved, and a value that never lands.
 * Reading the code does not catch those -- the form looks right, the
 * controller looks right, and the one line that drops the value is
 * somewhere else entirely (a model's fillable list, a SELECT that
 * never asked for the column, a step="10" on a number box).
 *
 * So this types into the CMS the way the office does. For every
 * settings page it finds, it reads the form, fills each text box with
 * a marker, submits, re-reads the page, and checks the marker came
 * back. Then it puts the original values back and checks they stuck
 * too -- a test that leaves the website full of "ZZCMS" is worse than
 * no test.
 *
 * It signs in by writing a session file for an existing super admin,
 * so no password is read or changed. Development databases only.
 *
 * Usage:  php tests/cms_saves.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base    = 'http://127.0.0.1/student-management-lms';
$ua      = 'LMS-cms-saves/1.0';
$verbose = in_array('--verbose', array_slice($argv, 1), true);
$stamp   = 'ZZCMS' . date('His');

$db = Database::connect();

// ----------------------------------------------------------- signing in

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($u === false) {
    fwrite(STDERR, "No active super admin to sign in as.\n");
    exit(2);
}

$sid = 'cms' . bin2hex(random_bytes(9));
$sessionData = [
    'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
    'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
    'user_type' => 'user', 'credential_version' => (int) $u['cv'],
    'last_activity' => time(), 'lang' => 'en',
];
$encoded = '';
foreach ($sessionData as $k => $v) {
    $encoded .= $k . '|' . serialize($v);
}
$sessionDir = session_save_path() ?: sys_get_temp_dir();
file_put_contents(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

function req(string $url, string $sid, string $ua, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'body' => '', 'error' => $err];
    }
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $hlen), 'error' => null];
}

/** Load a page into a DOM, or null when it is not HTML we can read. */
function dom(string $html): ?DOMDocument
{
    if (trim($html) === '') {
        return null;
    }
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    return $ok ? $doc : null;
}

/**
 * Every field of one form, as it stands: name => current value, plus
 * what kind it is, so the filler knows what it may safely change.
 *
 * @return array<int, array{name: string, kind: string, value: string, options: array<int, string>}>
 */
function fieldsOf(DOMElement $form): array
{
    $out = [];
    $xp = new DOMXPath($form->ownerDocument);

    foreach ($xp->query('.//input | .//textarea | .//select', $form) as $el) {
        /** @var DOMElement $el */
        $name = trim($el->getAttribute('name'));
        if ($name === '') {
            continue;
        }
        $tag = strtolower($el->nodeName);

        if ($tag === 'textarea') {
            $out[] = ['name' => $name, 'kind' => 'textarea', 'value' => $el->textContent, 'options' => []];
            continue;
        }

        if ($tag === 'select') {
            $options = [];
            $value = '';
            foreach ($xp->query('.//option', $el) as $opt) {
                /** @var DOMElement $opt */
                $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                $options[] = $v;
                if ($opt->hasAttribute('selected')) {
                    $value = $v;
                }
            }
            if ($value === '' && $options !== []) {
                $value = $options[0];
            }
            $out[] = ['name' => $name, 'kind' => 'select', 'value' => $value, 'options' => $options];
            continue;
        }

        $type = strtolower($el->getAttribute('type') ?: 'text');
        $value = $el->getAttribute('value');

        if ($type === 'checkbox' || $type === 'radio') {
            $out[] = [
                'name'    => $name,
                'kind'    => $type,
                'value'   => $el->hasAttribute('checked') ? ($value !== '' ? $value : '1') : '',
                'options' => [$value !== '' ? $value : '1'],
            ];
            continue;
        }

        $out[] = ['name' => $name, 'kind' => $type, 'value' => $value, 'options' => []];
    }

    return $out;
}

/**
 * A field whose value has a shape the server checks, so appending a
 * marker to it would be rejected and read as a bug in the page.
 *
 * The focus point is "50% 50%", a colour is "#1D4ED8", a link is a
 * URL. Each is validated on save and quietly replaced when it does not
 * parse -- correct behaviour, and a false alarm for this test. The
 * marker goes into free text only.
 */
function structured(string $name, string $value): bool
{
    $name = strtolower($name);
    foreach (['position', 'color', 'colour', 'url', 'link', 'email', 'phone', 'date', 'time', 'code', 'slug', 'key', 'hex', 'order'] as $hint) {
        if (str_contains($name, $hint)) {
            return true;
        }
    }

    $value = trim($value);
    if ($value === '') {
        return false;
    }

    return (bool) preg_match('/^-?\d{1,3}%\s+-?\d{1,3}%$/', $value)   // focus point
        || (bool) preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)          // colour
        || (bool) preg_match('#^https?://#i', $value)                  // link
        || (bool) preg_match('/^[-\d.:\/\s]+$/', $value);             // number, date, time
}

/** Build a POST body from fields, applying $change to text-ish values. */
function payload(array $fields, ?callable $change): array
{
    $post = [];
    foreach ($fields as $f) {
        $name = $f['name'];

        if (in_array($f['kind'], ['file', 'password', 'submit', 'button', 'image', 'reset'], true)) {
            continue;
        }
        if ($f['kind'] === 'checkbox' || $f['kind'] === 'radio') {
            // Leave switches exactly as they are: flipping "show this on
            // the website" mid-test changes the site, not the question.
            if ($f['value'] !== '') {
                $post[$name] = $f['value'];
            }
            continue;
        }
        if ($f['kind'] === 'select') {
            $post[$name] = $f['value'];
            continue;
        }

        $value = $f['value'];
        if ($change !== null && in_array($f['kind'], ['text', 'textarea'], true)
            && !str_contains(strtolower($name), 'csrf')
            && !str_contains(strtolower($name), 'token')
            && !structured($name, $f['value'])) {
            $value = $change($value, $name);
        }
        $post[$name] = $value;
    }

    return $post;
}

/** Forms this test must not press. */
function skipReason(DOMElement $form, string $action): ?string
{
    $method = strtolower($form->getAttribute('method'));
    if ($method !== 'post') {
        return 'not a save (GET form)';
    }
    if ($form->hasAttribute('data-confirm')) {
        return 'asks for confirmation -- destructive';
    }
    if (preg_match('#/(delete|remove|destroy|deactivate|reset|clear|purge|logout|send|test|publish|toggle-status|archive|cancel|restore|import|export)(/|$|\?)#i', $action)) {
        return 'a one-way action, not a save';
    }
    if (preg_match('#(create|store|add)(/|$|\?)#i', $action)) {
        return 'creates a new record rather than saving a setting';
    }
    // An "Add a new ad" form posts to the page it sits on, so the path
    // cannot tell it apart from a save. The button can: pressing it
    // would leave a record behind, which a test must never do.
    foreach ($form->getElementsByTagName('button') as $button) {
        if (preg_match('/\b(create|add|new|upload|post)\b/i', trim($button->textContent))) {
            return 'creates a new record rather than saving a setting';
        }
    }

    if ($form->getElementsByTagName('input')->length === 0
        && $form->getElementsByTagName('textarea')->length === 0) {
        return 'no fields';
    }

    return null;
}

// --------------------------------------------------- find the CMS pages

$seed = req($base . '/settings', $sid, $ua);
if ($seed['status'] !== 200) {
    fwrite(STDERR, "The settings page did not open (HTTP {$seed['status']}).\n");
    exit(2);
}

// The Site Builder lives outside /settings but is the same CMS.
$pages = ['/settings' => true, '/site-builder' => true];
if (preg_match_all('#href="[^"]*?(/settings/[a-z0-9\-/]*)"#i', $seed['body'], $m)) {
    foreach ($m[1] as $path) {
        $pages[$path] = true;
    }
}
// One more hop: the settings pages link to each other.
foreach (array_keys($pages) as $path) {
    $r = req($base . $path, $sid, $ua);
    if ($r['status'] === 200 && preg_match_all('#href="[^"]*?(/settings/[a-z0-9\-/]*)"#i', $r['body'], $mm)) {
        foreach ($mm[1] as $p) {
            $pages[$p] = true;
        }
    }
}
$pages = array_keys($pages);
sort($pages);

printf("CMS: does what you type come back?\n%s\n\n", str_repeat('=', 68));
printf("Signed in as %s. %d settings pages found.\n\n", $u['full_name'], count($pages));

$saved = 0;
$broken = [];
$skipped = [];
$restoreFailed = [];

foreach ($pages as $path) {
    $page = req($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        continue;
    }
    $doc = dom($page['body']);
    if ($doc === null) {
        continue;
    }

    $forms = $doc->getElementsByTagName('form');
    foreach ($forms as $i => $form) {
        /** @var DOMElement $form */
        $action = $form->getAttribute('action');
        $actionPath = (string) parse_url($action !== '' ? $action : $path, PHP_URL_PATH);
        $actionPath = preg_replace('#^/student-management-lms#', '', $actionPath) ?: $path;

        $why = skipReason($form, $actionPath);
        if ($why !== null) {
            $skipped[] = [$path, $actionPath, $why];
            continue;
        }

        $fields = fieldsOf($form);
        $textish = array_filter(
            $fields,
            static fn (array $f): bool => in_array($f['kind'], ['text', 'textarea'], true)
                && !str_contains(strtolower($f['name']), 'csrf')
                && !structured($f['name'], $f['value'])
        );
        if ($textish === []) {
            $skipped[] = [$path, $actionPath, 'nothing typed in it to check'];
            continue;
        }

        $marker = $stamp;
        $before = payload($fields, null);
        $after = payload($fields, static function (string $v) use ($marker): string {
            return trim($v) === '' ? $marker : $v . ' ' . $marker;
        });

        $post = req($base . $actionPath, $sid, $ua, $after);
        $reread = req($base . $path, $sid, $ua);
        $landed = str_contains($reread['body'], $marker);

        // Put it back whatever happened, then make sure it went back.
        req($base . $actionPath, $sid, $ua, $before);
        $restored = req($base . $path, $sid, $ua);
        if (str_contains($restored['body'], $marker)) {
            $restoreFailed[] = [$path, $actionPath];
        }

        if ($landed) {
            $saved++;
            if ($verbose) {
                printf("  OK      %-42s %d fields\n", $actionPath, count($textish));
            }
        } else {
            $broken[] = [
                'page'   => $path,
                'action' => $actionPath,
                'fields' => array_values(array_map(static fn (array $f): string => $f['name'], $textish)),
                'status' => $post['status'],
            ];
        }
    }
}

// ------------------------------------------------------------- report

printf("%d form%s saved and read back correctly.\n", $saved, $saved === 1 ? '' : 's');

if ($broken !== []) {
    printf("\n%d FORM%s DID NOT SAVE\n", count($broken), count($broken) === 1 ? '' : 'S');
    foreach ($broken as $b) {
        printf("  %s\n    posts to %s (HTTP %d)\n    fields: %s\n", $b['page'], $b['action'], $b['status'], implode(', ', $b['fields']));
    }
}

if ($restoreFailed !== []) {
    printf("\nCOULD NOT PUT THESE BACK -- check them by hand:\n");
    foreach ($restoreFailed as [$page, $action]) {
        printf("  %s (posted to %s)\n", $page, $action);
    }
}

if ($verbose && $skipped !== []) {
    printf("\nSkipped:\n");
    foreach ($skipped as [$page, $action, $why]) {
        printf("  %-34s %-30s %s\n", $page, $action, $why);
    }
}

@unlink(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);

exit($broken === [] && $restoreFailed === [] ? 0 : 1);
