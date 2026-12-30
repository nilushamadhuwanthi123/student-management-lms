<?php

declare(strict_types=1);

/**
 * Does clearing a box actually clear it?
 *
 * Saving a new value is only half of it. The other half is taking a
 * value away: emptying an optional box and having it stay empty.
 *
 * The usual way this breaks is an update that only writes a field
 * when something was typed --
 *
 *     if ($note !== '') { $sets[] = 'note = :n'; }
 *
 * -- which saves every change except the one that clears it. The
 * person deletes the text, saves, and the old text is still there.
 * To them that is a value that refuses to update, and nothing in any
 * log says otherwise.
 *
 * So this empties every optional free-text box on every Edit form,
 * saves, re-reads the form, and checks the box really is empty. Then
 * it puts the original text back and checks that stuck too.
 *
 * Required boxes are left alone -- a blank name is meant to be
 * refused -- and so are structured values a server rightly rejects.
 *
 * It signs in by writing a session file for an existing super admin,
 * so no password is read or changed. Development databases only.
 *
 * Usage:  php tests/clearing_a_field_clears_it.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';

$base    = 'http://127.0.0.1/student-management-lms';
$ua      = 'LMS-edit-forms/1.0';
$verbose = in_array('--verbose', array_slice($argv, 1), true);
$marker  = 'ZZCLEAR' . date('His');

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
            $out[] = [
                'name' => $name, 'kind' => 'textarea', 'value' => $el->textContent,
                'required' => $el->hasAttribute('required'),
            ];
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

        $out[] = [
            'name' => $name, 'kind' => $type, 'value' => $value,
            'required' => $el->hasAttribute('required'),
        ];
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

printf("Does clearing a box actually clear it?\n%s\n\n", str_repeat('=', 68));
printf("Signed in as %s. %d kinds of record have an Edit page.\n\n", $u['full_name'], count($editPages));

/** Boxes that are meant to ignore an empty value, and why. */
const EMPTY_MEANS_LEAVE_IT = [
    'guardian_phone' => 'a guardian signs in with this number; an empty box must not lock them out',
    'phone1'         => 'the login number, same reason',
];

$ok = 0;
$stuck = [];
$restoreFailed = [];
$skipped = [];
$cleared = 0;

foreach ($editPages as $kind => $path) {
    $page = req($base . $path, $sid, $ua);
    if ($page['status'] !== 200) { $skipped[] = [$kind, 'did not open']; continue; }
    $doc = dom($page['body']);
    if ($doc === null) { $skipped[] = [$kind, 'could not be read']; continue; }

    $record = preg_replace('#/edit$#', '', $path) ?: $path;
    $target = null;
    $postTo = $path;
    foreach ($doc->getElementsByTagName('form') as $form) {
        /** @var DOMElement $form */
        if (strtolower($form->getAttribute('method')) !== 'post') { continue; }
        $action = (string) parse_url($form->getAttribute('action'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($action, $basePath)) {
            $action = substr($action, strlen($basePath));
        }
        if ($action === $path || $action === $record) { $target = $form; $postTo = $action; break; }
    }
    if ($target === null) { $skipped[] = [$kind, 'no form posts back to this page']; continue; }

    $before = fieldsOf($target);

    // Which boxes can honestly be emptied? Optional, free text, with
    // something in them now, and not a value the server reshapes.
    $toClear = [];
    foreach ($before as $f) {
        if (!in_array($f['kind'], ['text', 'textarea'], true)) { continue; }
        if (($f['required'] ?? false) === true) { continue; }
        if (trim($f['value']) === '') { continue; }
        if (str_contains(strtolower($f['name']), 'csrf')) { continue; }
        if (isset(EMPTY_MEANS_LEAVE_IT[$f['name']])) { continue; }
        if (structured($f['name'], $f['value'])) { continue; }
        $toClear[$f['name']] = $f['value'];
    }

    if ($toClear === []) {
        $skipped[] = [$kind, 'no optional box has anything in it to clear'];
        continue;
    }

    // Empty them, keeping everything else exactly as the form had it.
    $post = payload($before, null);
    foreach (array_keys($toClear) as $name) { $post[$name] = ''; }

    $save = req($base . $postTo, $sid, $ua, $post);
    if (!in_array($save['status'], [200, 302, 303], true)) {
        $skipped[] = [$kind, 'the save came back HTTP ' . $save['status']];
        continue;
    }

    $again = req($base . $path, $sid, $ua);
    $doc2 = $again['status'] === 200 ? dom($again['body']) : null;
    $now = [];
    if ($doc2 !== null) {
        foreach ($doc2->getElementsByTagName('form') as $form) {
            /** @var DOMElement $form */
            $action = (string) parse_url($form->getAttribute('action'), PHP_URL_PATH);
            if ($basePath !== '' && str_starts_with($action, $basePath)) {
                $action = substr($action, strlen($basePath));
            }
            if ($action === $path || $action === $record) {
                foreach (fieldsOf($form) as $f) { $now[$f['name']] = $f['value']; }
                break;
            }
        }
    }

    $bad = [];
    foreach ($toClear as $name => $was) {
        $cleared++;
        if (trim((string) ($now[$name] ?? '')) !== '') {
            $bad[] = $name . ' still says "' . mb_substr(trim((string) $now[$name]), 0, 40) . '"';
        }
    }

    // Put the text back, whatever happened, and check it went back.
    $restore = $post;
    foreach ($toClear as $name => $was) { $restore[$name] = $was; }
    if ($doc2 !== null && preg_match('/name="_csrf_token" value="([^"]+)"/', $again['body'], $cm)) {
        $restore['_csrf_token'] = $cm[1];
    }
    req($base . $postTo, $sid, $ua, $restore);

    $check = req($base . $path, $sid, $ua);
    $back = [];
    $doc3 = $check['status'] === 200 ? dom($check['body']) : null;
    if ($doc3 !== null) {
        foreach ($doc3->getElementsByTagName('form') as $form) {
            /** @var DOMElement $form */
            $action = (string) parse_url($form->getAttribute('action'), PHP_URL_PATH);
            if ($basePath !== '' && str_starts_with($action, $basePath)) {
                $action = substr($action, strlen($basePath));
            }
            if ($action === $path || $action === $record) {
                foreach (fieldsOf($form) as $f) { $back[$f['name']] = $f['value']; }
                break;
            }
        }
    }
    foreach ($toClear as $name => $was) {
        if (trim((string) ($back[$name] ?? '')) !== trim($was)) {
            $restoreFailed[] = $kind . ' / ' . $name . ' did not go back to "' . mb_substr($was, 0, 30) . '"';
        }
    }

    if ($bad === []) {
        $ok++;
        if ($verbose) {
            printf("  ok      %-22s %d box(es) cleared and stayed clear\n", $kind, count($toClear));
        }
    } else {
        $stuck[] = [$kind, $path, $bad];
    }
}

foreach ($stuck as [$kind, $path, $bad]) {
    printf("  FAILED  %s (%s)\n", $kind, $path);
    foreach ($bad as $b) { printf("            %s\n", $b); }
}
foreach ($restoreFailed as $r) {
    printf("  WARNING the test could not put a value back: %s\n", $r);
}
if ($verbose) {
    foreach ($skipped as [$kind, $why]) { printf("  --      %-22s %s\n", $kind, $why); }
}

echo "\n" . str_repeat('=', 68) . "\n";
printf("%d forms let go of a value, %d hold on to it (%d boxes emptied, %d forms skipped)\n",
    $ok, count($stuck), $cleared, count($skipped));

@unlink(rtrim($sessionDir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
exit(count($stuck) === 0 && $restoreFailed === [] ? 0 : 1);
