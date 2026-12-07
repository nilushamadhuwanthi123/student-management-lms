<?php

declare(strict_types=1);

/**
 * Does every Edit form in the office side save what you type?
 *
 * The branch Edit form is where the client found most of the faults:
 * a number box that refused ordinary values, a Maps link that was
 * dropped on save. There are two dozen more Edit forms in here --
 * students, users, classes, notices, seminars, papers, topics -- and
 * every one of them was written the same way, by the same hands, on
 * the same afternoon. If one lost a field quietly, so can they.
 *
 * So this types into all of them. It finds the Edit page of a real
 * record for each kind, fills every free-text box with a marker,
 * saves, re-reads the form, and checks the marker came back. Then it
 * puts the original values back and checks those stuck -- a test that
 * leaves "ZZEDIT" in a student's name is worse than no test.
 *
 * Structured values are left alone on purpose: a colour, a date, a
 * URL, a focus point are checked for shape on save and replaced when
 * they do not parse, which is correct and would read here as a fault.
 *
 * It signs in by writing a session file for an existing super admin,
 * so no password is read or changed. Development databases only.
 *
 * Usage:  php tests/edit_forms.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base    = 'http://127.0.0.1/student-management-lms';
$ua      = 'LMS-edit-forms/1.0';
$verbose = in_array('--verbose', array_slice($argv, 1), true);
$marker  = 'ZZEDIT' . date('His');

$db = Database::connect();

$u = $db->query(
    "SELECT id, full_name, COALESCE(credential_version, 1) cv
       FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if ($u === false) {
    fwrite(STDERR, "No active super admin to sign in as.\n");
    exit(2);
}

$sid = 'edit' . bin2hex(random_bytes(9));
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
 * A value whose shape the server checks, so a marker appended to it
 * would be rejected and read here as a fault in the page.
 */
function structured(string $name, string $value): bool
{
    $name = strtolower($name);
    foreach (['position', 'color', 'colour', 'url', 'link', 'email', 'phone', 'whatsapp', 'date', 'time',
              'code', 'slug', 'key', 'hex', 'order', 'nic', 'id_display', 'password'] as $hint) {
        if (str_contains($name, $hint)) {
            return true;
        }
    }

    $value = trim($value);
    if ($value === '') {
        return false;
    }

    return (bool) preg_match('/^-?\d{1,3}%\s+-?\d{1,3}%$/', $value)
        || (bool) preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)
        || (bool) preg_match('#^https?://#i', $value)
        || (bool) preg_match('/^[-\d.:\/\s]+$/', $value);
}

/** @return array<int, array{name: string, kind: string, value: string}> */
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
            $out[] = ['name' => $name, 'kind' => 'textarea', 'value' => $el->textContent];
            continue;
        }

        if ($tag === 'select') {
            $value = '';
            $first = '';
            foreach ($xp->query('.//option', $el) as $i => $opt) {
                /** @var DOMElement $opt */
                $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                if ($i === 0) {
                    $first = $v;
                }
                if ($opt->hasAttribute('selected')) {
                    $value = $v;
                }
            }
            $out[] = ['name' => $name, 'kind' => 'select', 'value' => $value !== '' ? $value : $first];
            continue;
        }

        $type = strtolower($el->getAttribute('type') ?: 'text');
        $value = $el->getAttribute('value');

        if ($type === 'checkbox' || $type === 'radio') {
            $out[] = [
                'name'  => $name,
                'kind'  => $type,
                'value' => $el->hasAttribute('checked') ? ($value !== '' ? $value : '1') : '',
            ];
            continue;
        }

        $out[] = ['name' => $name, 'kind' => $type, 'value' => $value];
    }

    return $out;
}

function payload(array $fields, ?string $marker): array
{
    $post = [];
    foreach ($fields as $f) {
        $name = $f['name'];
        if (in_array($f['kind'], ['file', 'password', 'submit', 'button', 'image', 'reset'], true)) {
            continue;
        }
        if ($f['kind'] === 'checkbox' || $f['kind'] === 'radio') {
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
        if ($marker !== null
            && in_array($f['kind'], ['text', 'textarea'], true)
            && !str_contains(strtolower($name), 'csrf')
            && !str_contains(strtolower($name), 'token')
            && !structured($name, $f['value'])) {
            $value = trim($value) === '' ? $marker : $value . ' ' . $marker;
        }
        $post[$name] = $value;
    }

    return $post;
}

// ------------------------------------------------- find the Edit pages

// Walk the office side looking for links that end in /edit. One per
// kind of record is enough: the forms of a kind share their code.
$basePath = (string) parse_url($base, PHP_URL_PATH);
$seen = [];
$queue = ['/dashboard' => true];
$editPages = [];
$visited = 0;

while ($queue !== [] && $visited < 120) {
    $path = array_key_first($queue);
    unset($queue[$path]);
    if (isset($seen[$path])) {
        continue;
    }
    $seen[$path] = true;

    if (preg_match('#/(logout|lang/|download|file|export|print)#i', $path)) {
        continue;
    }

    $r = req($base . $path, $sid, $ua);
    $visited++;
    if ($r['status'] !== 200) {
        continue;
    }

    // Links carry BASE_URL, so strip it: a path kept with the prefix
    // asks the server for /student-management-lms/student-management-lms/...
    // and every Edit page comes back 404.
    $strip = static function (string $href) use ($basePath): string {
        $path = (string) parse_url(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }

        return $path === '' ? '/' : $path;
    };

    if (preg_match_all('#href="([^"]+/\d+/edit)"#i', $r['body'], $m)) {
        foreach ($m[1] as $href) {
            $editPath = $strip($href);
            $kind = preg_replace('#/\d+/edit$#', '', $editPath);
            if ($kind !== '' && !isset($editPages[$kind])) {
                $editPages[$kind] = $editPath;
            }
        }
    }

    // Keep walking index pages only; one hop past the dashboard is enough.
    if (preg_match_all('#href="([^"]+)"#i', $r['body'], $mm)) {
        foreach ($mm[1] as $href) {
            if (preg_match('#^(https?:)?//#i', $href) || preg_match('/^(mailto|tel|javascript|#)/i', $href)) {
                continue;
            }
            $next = $strip($href);
            if (!isset($seen[$next]) && !isset($queue[$next]) && substr_count($next, '/') === 1 && $next !== '/') {
                $queue[$next] = true;
            }
        }
    }
}

ksort($editPages);

printf("Edit forms: does what you type come back?\n%s\n\n", str_repeat('=', 68));
printf("Signed in as %s. %d kinds of record have an Edit page.\n\n", $u['full_name'], count($editPages));

$ok = 0;
$broken = [];
$restoreFailed = [];
$skipped = [];

foreach ($editPages as $kind => $path) {
    $page = req($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        $skipped[] = [$kind, $path, 'did not open (HTTP ' . $page['status'] . ')'];
        continue;
    }
    $doc = dom($page['body']);
    if ($doc === null) {
        $skipped[] = [$kind, $path, 'could not be read'];
        continue;
    }

    // The Edit form is the one that saves this record. Some post back
    // to the Edit page, others post to the record itself with a
    // _method override -- students do -- so both count. The rest are
    // search boxes and delete buttons.
    $record = preg_replace('#/edit$#', '', $path) ?: $path;
    $target = null;
    $postTo = $path;
    foreach ($doc->getElementsByTagName('form') as $form) {
        /** @var DOMElement $form */
        if (strtolower($form->getAttribute('method')) !== 'post') {
            continue;
        }
        $action = (string) parse_url($form->getAttribute('action'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($action, $basePath)) {
            $action = substr($action, strlen($basePath));
        }
        if ($action === $path || $action === $record) {
            $target = $form;
            $postTo = $action;
            break;
        }
    }

    if ($target === null) {
        $skipped[] = [$kind, $path, 'no form posts back to this page'];
        continue;
    }

    $fields = fieldsOf($target);
    $textish = array_values(array_filter(
        $fields,
        static fn (array $f): bool => in_array($f['kind'], ['text', 'textarea'], true)
            && !str_contains(strtolower($f['name']), 'csrf')
            && !structured($f['name'], $f['value'])
    ));

    if ($textish === []) {
        $skipped[] = [$kind, $path, 'nothing free-text to check'];
        continue;
    }

    $before = payload($fields, null);
    $after = payload($fields, $marker);

    $post = req($base . $postTo, $sid, $ua, $after);
    $reread = req($base . $path, $sid, $ua);
    $landed = str_contains($reread['body'], $marker);

    req($base . $postTo, $sid, $ua, $before);
    $restored = req($base . $path, $sid, $ua);
    if (str_contains($restored['body'], $marker)) {
        $restoreFailed[] = [$kind, $path];
    }

    if ($landed) {
        $ok++;
        if ($verbose) {
            printf("  OK      %-32s %d fields\n", $kind, count($textish));
        }
    } else {
        $broken[] = [
            'kind'   => $kind,
            'path'   => $path,
            'status' => $post['status'],
            'fields' => array_map(static fn (array $f): string => $f['name'], $textish),
        ];
    }
}

printf("%d Edit form%s saved and read back correctly.\n", $ok, $ok === 1 ? '' : 's');

if ($broken !== []) {
    printf("\n%d EDIT FORM%s DID NOT SAVE\n", count($broken), count($broken) === 1 ? '' : 'S');
    foreach ($broken as $b) {
        printf("  %-22s %s (HTTP %d)\n    fields: %s\n", $b['kind'], $b['path'], $b['status'], implode(', ', $b['fields']));
    }
}

if ($restoreFailed !== []) {
    printf("\nCOULD NOT PUT THESE BACK -- check them by hand:\n");
    foreach ($restoreFailed as [$kind, $path]) {
        printf("  %-22s %s\n", $kind, $path);
    }
}

if ($verbose && $skipped !== []) {
    printf("\nSkipped:\n");
    foreach ($skipped as [$kind, $path, $why]) {
        printf("  %-22s %-34s %s\n", $kind, $path, $why);
    }
}

@unlink(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);

exit($broken === [] && $restoreFailed === [] ? 0 : 1);
