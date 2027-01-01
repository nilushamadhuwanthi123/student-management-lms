<?php

declare(strict_types=1);

/**
 * A settings page that saves back to its own address: does it save?
 *
 * The walkers follow /edit and /create pages. The settings pages are
 * neither, so nothing ever filled one in. Two of them were throwing
 * away everything typed into them and still saying "updated
 * successfully": the deactivation thresholds and the deletion approval
 * chain. The client would have set them, been told it worked, and come
 * back to the old values.
 *
 * tests/every_field_lands.php asks where a free-text box lands in the
 * database. These pages have almost no free text in them -- they are
 * numbers and radio buttons -- so that test skipped every field on
 * them. This one changes a number to a different number and a radio to
 * a different choice, saves, loads the page again, and asks whether the
 * page now shows what was chosen. The page is reloaded after a redirect,
 * so a value it shows has been read back out of storage; it cannot be
 * an echo of what was posted.
 *
 * Nothing is left changed: every field is put back and the put-back is
 * checked too.
 *
 * Usage:  php tests/settings_pages_save.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require __DIR__ . '/lib/cms_forms.php';

if ((string) env('APP_ENV', 'development') === 'production') {
    fwrite(STDERR, "Refusing to run against a production database.\n");
    exit(2);
}

$verbose = in_array('--verbose', $argv, true);
$db      = Database::connect();
$base    = rtrim((string) env('APP_URL', 'http://localhost/student-management-lms'), '/');
$ua      = 'settings-pages-save/1.0';
$basePath = (string) parse_url($base, PHP_URL_PATH);

[$sid, $who] = cmsSignIn($db, 'setsave');

/** A name that must never be typed into: write-only by design. */
function isSecret(string $name): bool
{
    // The form's own machinery is not a secret, and the token has to be
    // sent or every save comes back 403 and every field looks broken.
    if (in_array($name, ['_csrf_token', '_token', '_method'], true)) {
        return false;
    }

    return (bool) preg_match('/(key|password|secret|token|api)/i', $name);
}

/**
 * Every field of a form, with the attributes that decide what a valid
 * different value would be. Radios of one name are one field.
 *
 * @return array<string, array<string, mixed>>
 */
function fieldsWithLimits(DOMElement $form): array
{
    $xp = new DOMXPath($form->ownerDocument);
    $out = [];
    foreach ($xp->query('.//input | .//textarea | .//select', $form) as $el) {
        /** @var DOMElement $el */
        $name = trim($el->getAttribute('name'));
        if ($name === '') {
            continue;
        }
        $tag  = strtolower($el->nodeName);
        $type = $tag === 'input' ? strtolower($el->getAttribute('type') ?: 'text') : $tag;

        if ($type === 'radio') {
            $out[$name] ??= ['name' => $name, 'type' => 'radio', 'value' => '', 'choices' => []];
            $v = $el->getAttribute('value');
            $out[$name]['choices'][] = $v;
            if ($el->hasAttribute('checked')) {
                $out[$name]['value'] = $v;
            }
            continue;
        }
        if ($type === 'select') {
            $choices = [];
            $value = '';
            foreach ($xp->query('.//option', $el) as $opt) {
                /** @var DOMElement $opt */
                $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                $choices[] = $v;
                if ($opt->hasAttribute('selected')) {
                    $value = $v;
                }
            }
            $out[$name] = ['name' => $name, 'type' => 'select', 'value' => $value !== '' ? $value : ($choices[0] ?? ''), 'choices' => $choices];
            continue;
        }
        if ($tag === 'textarea') {
            // A rich-text box keeps its text in the editable div beside
            // it and copies that into the hidden textarea on submit, so
            // the textarea is always rendered empty. Reading it would
            // report every rich-text field as never saving.
            $editor = null;
            for ($up = $el->parentNode; $up instanceof DOMElement; $up = $up->parentNode) {
                if (str_contains($up->getAttribute('class'), 'rte')) {
                    foreach ($xp->query('.//*[@contenteditable]', $up) as $ed) {
                        $editor = $ed;
                        break;
                    }
                    break;
                }
            }
            if ($editor instanceof DOMElement) {
                $out[$name] = ['name' => $name, 'type' => 'richtext', 'value' => trim($editor->textContent), 'choices' => []];
                continue;
            }
            $out[$name] = ['name' => $name, 'type' => 'textarea', 'value' => $el->textContent, 'choices' => []];
            continue;
        }

        $out[$name] = [
            'name'    => $name,
            'type'    => $type,
            'value'   => $el->getAttribute('value'),
            'choices' => [],
            'min'     => $el->hasAttribute('min') ? (int) $el->getAttribute('min') : null,
            'max'     => $el->hasAttribute('max') ? (int) $el->getAttribute('max') : null,
            'checked' => $el->hasAttribute('checked'),
        ];
    }

    return $out;
}

/** A valid value that is not the one the box already holds, or null. */
function aDifferentValue(array $f): ?string
{
    switch ($f['type']) {
        case 'radio':
        case 'select':
            foreach ($f['choices'] as $c) {
                if ((string) $c !== (string) $f['value'] && trim((string) $c) !== '') {
                    return (string) $c;
                }
            }
            return null;

        case 'number':
            $now = (int) $f['value'];
            $max = $f['max'] ?? ($now + 1);
            $min = $f['min'] ?? 0;
            if ($now + 1 <= $max) {
                return (string) ($now + 1);
            }
            if ($now - 1 >= $min) {
                return (string) ($now - 1);
            }
            return null;

        case 'color':
            // Only a colour will do here, so pick a different colour.
            return strtoupper((string) $f['value']) === '#123456' ? '#654321' : '#123456';

        case 'text':
        case 'textarea':
        case 'richtext':
            // A colour picker is often a plain text box with a hex in it.
            if (preg_match('/^#[0-9a-f]{3,8}$/i', trim((string) $f['value']))) {
                return strtoupper(trim((string) $f['value'])) === '#123456' ? '#654321' : '#123456';
            }
            // The SMS gateway address is refused unless it starts with https://.
            if ($f['name'] === 'sms_custom_url') {
                return 'https://example.invalid/zzset' . date('His');
            }
            return 'ZZSET' . date('His');

        case 'email':
            return 'zzset' . date('His') . '@example.invalid';

        case 'url':
            return 'https://example.invalid/zzset' . date('His');

        case 'tel':
            return '0' . substr('77' . date('His') . '0000000', 0, 9);

        default:
            // Checkboxes are the website's own switches -- flipping one
            // changes what visitors see, so they are left alone here and
            // covered by tests/cms_switches.php.
            return null;
    }
}

/** The form on this page that saves it, and the field list for it. */
function theFormOn(string $body, string $path, string $basePath): ?array
{
    $doc = cmsDom($body);
    if ($doc === null) {
        return null;
    }
    foreach ($doc->getElementsByTagName('form') as $f) {
        /** @var DOMElement $f */
        if (strtolower($f->getAttribute('method')) !== 'post') {
            continue;
        }
        $a = (string) parse_url($f->getAttribute('action'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($a, $basePath)) {
            $a = substr($a, strlen($basePath));
        }
        if ($a !== $path) {
            continue;
        }
        $fields = fieldsWithLimits($f);
        if ($fields !== []) {
            return [$f, $fields];
        }
    }

    return null;
}

/** The POST body for this form with one field changed. */
function payloadFrom(array $fields, string $changeName, string $changeTo): array
{
    $post = [];
    foreach ($fields as $name => $f) {
        if (in_array($f['type'], ['file', 'password', 'submit', 'button', 'reset', 'image'], true)) {
            continue;
        }
        if (isSecret($name)) {
            continue;   // write-only: sending it empty leaves it alone
        }
        if ($f['type'] === 'checkbox') {
            if (!empty($f['checked'])) {
                $post[$name] = $f['value'] !== '' ? $f['value'] : '1';
            }
            continue;
        }
        if ($f['type'] === 'radio' && (string) $f['value'] === '') {
            continue;
        }
        $post[$name] = (string) $f['value'];
    }
    $post[$changeName] = $changeTo;

    return $post;
}

/* ---- the pages ------------------------------------------------------ */
$routes = (string) file_get_contents($root . '/routes/web.php');
$pages = [];
if (preg_match_all("#router->get\('(/settings[a-z0-9/-]*)'#", $routes, $g)) {
    foreach ($g[1] as $path) {
        if (!preg_match("#router->post\('" . preg_quote($path, '#') . "'#", $routes)) {
            continue;
        }
        if (preg_match('#/(test|preview)$#', $path)) {
            continue;   // these send a message to the outside world
        }
        // These two are lists with an "add one" form on them, not a page
        // of settings. A new row needs a file attached, so nothing can be
        // created here. tests/every_field_lands.php walks them instead.
        if (in_array($path, ['/settings/ads', '/settings/hero-media'], true)) {
            continue;
        }
        // The website wording page carries hundreds of boxes in two
        // languages. Walking them here took eight minutes and told us
        // nothing new: tests/cms_saves.php already saves and reads back
        // every one of them, and tests/cms_shows_on_site.php checks each
        // one reaches the page it belongs on.
        if ($path === '/settings/site-content') {
            continue;
        }
        $pages[$path] = $path;
    }
}
ksort($pages);

printf("A settings page that saves to itself: does it save?\n%s\n\n", str_repeat('=', 68));
printf("Signed in as %s.\n  %d settings pages that save to their own address.\n\n", $who, count($pages));

$kept = [];
$refused = [];
$broken = [];
$putBackFailed = [];
$skipped = [];

foreach ($pages as $path) {
    $page = cmsReq($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        $skipped[] = [$path, '(the page did not open: HTTP ' . $page['status'] . ')'];
        continue;
    }
    $found = theFormOn($page['body'], $path, $basePath);
    if ($found === null) {
        $skipped[] = [$path, '(no form on the page saves to this address)'];
        continue;
    }
    [, $fields] = $found;

    foreach ($fields as $name => $f) {
        if (isSecret($name) || in_array($f['type'], ['file', 'password', 'submit', 'button', 'reset', 'image', 'hidden'], true)) {
            continue;
        }
        $want = aDifferentValue($f);
        if ($want === null) {
            $skipped[] = [$path . '  ' . $name, '(no second value to choose)'];
            continue;
        }
        $was = (string) $f['value'];

        // Change it, save, and load the page again.
        cmsReq($base . $path, $sid, $ua, payloadFrom($fields, $name, $want));
        $after = cmsReq($base . $path, $sid, $ua);
        $said = flashOnPage($after['body']);
        $now = theFormOn($after['body'], $path, $basePath);
        $got = $now === null ? null : (string) ($now[1][$name]['value'] ?? '');

        if ($got === $want) {
            $kept[] = [$path, $name, $was . ' -> ' . $want];
            if ($verbose) {
                printf("  saves     %-26s %-26s %s\n", $path, $name, $was . ' -> ' . $want);
            }
        } elseif ($said !== '' && !settingsLooksLikeSuccess($said)) {
            $refused[] = [$path, $name, $said];
            printf("  refused   %-26s %-26s %s\n", $path, $name, mb_substr($said, 0, 50));
        } else {
            $broken[] = [$path, $name, $was, $want, $got, $said];
            printf("  NOT SAVED %-26s %-26s wanted %s, still %s\n", $path, $name, $want, var_export($got, true));
        }

        // Put it back, whatever happened, and check that it went back.
        if ($got !== $was && $now !== null) {
            cmsReq($base . $path, $sid, $ua, payloadFrom($now[1], $name, $was));
            $back = cmsReq($base . $path, $sid, $ua);
            $backForm = theFormOn($back['body'], $path, $basePath);
            $backValue = $backForm === null ? null : (string) ($backForm[1][$name]['value'] ?? '');
            if ($backValue !== $was) {
                $putBackFailed[] = [$path, $name, $was, $backValue];
            }
            $fields = $backForm[1] ?? $fields;
        }
    }
}

/** The flash message on a page, if any. */
function flashOnPage(string $body): string
{
    $messages = [];
    if (preg_match_all('#class="[^"]*flash[^"]*"[^>]*>(.*?)</div>#s', $body, $m)) {
        foreach ($m[1] as $block) {
            $text = html_entity_decode(trim(preg_replace('/\s+/', ' ', strip_tags($block)) ?? ''), ENT_QUOTES, 'UTF-8');
            $text = trim(str_replace(['✓', '✗', '×'], '', $text));
            if ($text !== '' && mb_strlen($text) > 3) {
                $messages[] = $text;
            }
        }
    }
    foreach ($messages as $text) {
        if (!settingsLooksLikeSuccess($text)) {
            return $text;
        }
    }

    return $messages === [] ? '' : $messages[0];
}

/** Only "it worked", or does the message go on to say something? */
function settingsLooksLikeSuccess(string $message): bool
{
    return (bool) preg_match('/(successfully|saved|updated|added|created|registered)\s*[.!]?\s*$/i', $message);
}

$tried = count($kept) + count($refused) + count($broken);
printf(
    "\n%d field%s changed, one at a time.\n  %d are kept.\n  %d refused, with a reason.\n  %d SAY THEY SAVED AND DID NOT.\n  %d skipped.\n",
    $tried,
    $tried === 1 ? '' : 's',
    count($kept),
    count($refused),
    count($broken),
    count($skipped)
);

if ($verbose && $skipped !== []) {
    echo "\nSkipped\n";
    foreach ($skipped as [$what, $why]) {
        printf("  %-40s %s\n", $what, $why);
    }
}

if ($refused !== []) {
    echo "\nRefused, and said why -- the page working, not a fault:\n";
    foreach ($refused as [$path, $name, $said]) {
        printf("  %-26s %-26s %s\n", $path, $name, mb_substr($said, 0, 60));
    }
}

if ($broken !== []) {
    echo "\nTHESE SETTINGS DO NOT SAVE. The page says it worked:\n";
    foreach ($broken as [$path, $name, $was, $want, $got, $said]) {
        printf(
            "  %-26s %-22s was %s, chose %s, page still shows %s\n      the page said: %s\n",
            $path,
            $name,
            var_export($was, true),
            var_export($want, true),
            var_export($got, true),
            $said === '' ? '(nothing)' : mb_substr($said, 0, 60)
        );
    }
}

if ($putBackFailed !== []) {
    echo "\nCOULD NOT BE PUT BACK -- please look at these settings:\n";
    foreach ($putBackFailed as [$path, $name, $was, $backValue]) {
        printf("  %-26s %-26s should be %s, is %s\n", $path, $name, var_export($was, true), var_export($backValue, true));
    }
}

$bad = count($broken) + count($putBackFailed);
if ($bad === 0) {
    echo "\nEvery settings field either keeps what is chosen or says why it\nwill not, and every one of them is back as it was. OK\n";
}

cmsSignOut($sid);
exit($bad > 0 ? 1 : 0);
