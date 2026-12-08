<?php

declare(strict_types=1);

/**
 * Reading and filling the CMS's own forms.
 *
 * Written when a second test needed what tests/cms_saves.php already
 * did: one asks whether the CMS keeps what you type, the other whether
 * the website then shows it. Both have to read a form out of a page,
 * tell a text box from a colour picker, and rebuild the POST body the
 * browser would have sent -- and they must agree about all of that, or
 * they report different things about the same form.
 *
 * Nothing here requests or writes anything by itself.
 */

/** One call as a signed-in user, with a forged session cookie. */
function cmsReq(string $url, string $sid, string $ua, ?array $post = null): array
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

/** The same page as a stranger sees it: no session at all. */
function cmsVisit(string $url, string $ua, string $lang = 'en'): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIE         => 'lms_lang=' . $lang,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $code, 'body' => $body === false ? '' : (string) $body];
}

/** Load a page into a DOM, or null when it is not HTML we can read. */
function cmsDom(string $html): ?DOMDocument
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
 * Every field of one form, as it stands: name, kind, current value.
 *
 * @return array<int, array{name: string, kind: string, value: string, options: array<int, string>}>
 */
function cmsFieldsOf(DOMElement $form): array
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
 * parse -- correct behaviour, and a false alarm for a test. The marker
 * goes into free text only.
 */
function cmsStructured(string $name, string $value): bool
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
        || (bool) preg_match('/^[-\d.:\/\s]+$/', $value);              // number, date, time
}

/**
 * Is this a free-text field a test may safely type into?
 *
 * @param array{name: string, kind: string, value: string, options: array<int, string>} $f
 */
function cmsEditable(array $f): bool
{
    if (!in_array($f['kind'], ['text', 'textarea'], true)) {
        return false;
    }
    $name = strtolower($f['name']);
    if (str_contains($name, 'csrf') || str_contains($name, 'token')) {
        return false;
    }

    return !cmsStructured($f['name'], $f['value']);
}

/**
 * The POST body the browser would send, with $change applied to the
 * free-text fields (or to just one of them, when $only is given).
 */
function cmsPayload(array $fields, ?callable $change, ?string $only = null): array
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
        if ($change !== null && cmsEditable($f) && ($only === null || $only === $name)) {
            $value = $change($value, $name);
        }
        $post[$name] = $value;
    }

    return $post;
}

/** Forms a test must not press. */
function cmsSkipReason(DOMElement $form, string $action): ?string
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

/**
 * Sign in as an existing super admin by writing a session file: no
 * password is read, and none is changed. Returns the session id.
 */
function cmsSignIn(PDO $db, string $prefix = 'cms'): array
{
    $u = $db->query(
        "SELECT id, full_name, COALESCE(credential_version, 1) cv
           FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($u === false) {
        fwrite(STDERR, "No active super admin to sign in as.\n");
        exit(2);
    }

    $sid = $prefix . bin2hex(random_bytes(9));
    $data = [
        'user_id' => (int) $u['id'], 'user_name' => $u['full_name'], 'user_role' => 'super_admin',
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'user', 'credential_version' => (int) $u['cv'],
        'last_activity' => time(), 'lang' => 'en',
    ];
    $encoded = '';
    foreach ($data as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

    return [$sid, (string) $u['full_name']];
}

function cmsSignOut(string $sid): void
{
    $dir = session_save_path() ?: sys_get_temp_dir();
    @unlink(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
}
