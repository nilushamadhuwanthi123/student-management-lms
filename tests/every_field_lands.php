<?php

declare(strict_types=1);

/**
 * Type into one box. Does that box reach the database?
 *
 * tests/edit_forms.php filled every box on a form with the same marker,
 * saved, and then looked for that marker anywhere on the page. It passed
 * the student Edit form while three of its fields -- the guardian's name,
 * phone and email -- were being thrown away on save, because the name
 * field kept the marker and the page therefore still contained it. One
 * field landing was enough to hide every other field failing. It also
 * asked the page rather than the database, so a form that simply echoed
 * back what was typed would have passed as well.
 *
 * This asks one field at a time, and asks the database. Every other box
 * keeps its current value, one box gets a marker of its own, the form is
 * saved, and then every text column of every table is searched for that
 * marker.
 *
 *   found            the field reaches storage; the report names the column
 *   refused          the save declined it and said why -- a decision, not a loss
 *   goes nowhere     the office can type in that box all day and nothing happens
 *
 * The third is the bug. The second is the system doing its job out loud.
 *
 * The audit log and the notifications do not count as storage: a value
 * reaching only those means something was recorded about the save, not
 * that the field was kept.
 *
 * Fields that are checked for shape on save -- a colour, a date, a URL, a
 * number -- are skipped, because a marker is not a valid colour and being
 * refused there is correct.
 *
 * Everything is put back after each field, and the put-back is checked.
 *
 * Development databases only.
 *
 * Usage:  php tests/every_field_lands.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base     = 'http://127.0.0.1/student-management-lms';
$basePath = (string) parse_url($base, PHP_URL_PATH);
$ua       = 'LMS-field-lands/1.0';
$verbose  = in_array('--verbose', array_slice($argv, 1), true);

$db = Database::connect();
[$sid, $who] = cmsSignIn($db, 'lands');

/** History, not storage. */
const HISTORY_TABLES = ['audit_log', 'notifications', 'workflows', 'workflow_steps', 'password_resets'];

/* ---- every text column there is, grouped by table ------------------ */
$columns = [];
foreach ($db->query(
    "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE()
        AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext')
   ORDER BY TABLE_NAME, ORDINAL_POSITION"
)->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $columns[(string) $r['TABLE_NAME']][] = (string) $r['COLUMN_NAME'];
}

function whereDidItLand(PDO $db, array $columns, string $needle, bool $skipHistory = false): ?string
{
    $ordered = [];
    foreach ($columns as $table => $cols) {
        if (!in_array($table, HISTORY_TABLES, true)) {
            $ordered[$table] = $cols;
        }
    }
    if (!$skipHistory) {
        foreach ($columns as $table => $cols) {
            if (in_array($table, HISTORY_TABLES, true)) {
                $ordered[$table] = $cols;
            }
        }
    }

    foreach ($ordered as $table => $cols) {
        // One placeholder per column: this connection has emulation off,
        // where reusing a named placeholder in a statement is an error.
        $where = [];
        $args  = [];
        foreach (array_values($cols) as $i => $c) {
            $where[] = '`' . $c . '` LIKE :m' . $i;
            $args[':m' . $i] = '%' . $needle . '%';
        }
        try {
            $stmt = $db->prepare(
                'SELECT ' . implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $cols))
                . ' FROM `' . $table . '` WHERE ' . implode(' OR ', $where) . ' LIMIT 1'
            );
            $stmt->execute($args);
            $hit = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            continue;
        }
        if ($hit === false) {
            continue;
        }
        foreach ($hit as $col => $value) {
            if (is_string($value) && str_contains($value, $needle)) {
                return $table . '.' . $col;
            }
        }
    }

    return null;
}


/**
 * What to type into this box, and what to search the database for.
 *
 * A plain text box takes a marker. A box that is checked for shape --
 * a phone number, an email address, a link -- takes a value of that
 * shape that nothing else in the database could be: those are the boxes
 * the client's faults lived in (a WhatsApp number typed at registration
 * and never stored), so skipping them is how a test misses them.
 *
 * Colours, dates, numbers and pickers are left alone: there is no value
 * of that shape that is also unique enough to search for.
 *
 * @return array{0: string, 1: string}|null  [what to type, what to look for]
 */
function shapedValue(array $f): ?array
{
    $name = strtolower((string) $f['name']);
    $kind = (string) $f['kind'];
    $tag  = strtoupper(bin2hex(random_bytes(4)));

    if ($kind === 'tel' || str_contains($name, 'phone') || str_contains($name, 'whatsapp') || str_contains($name, 'mobile')) {
        $digits = '07' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        return [$digits, $digits];
    }
    if ($kind === 'email' || str_contains($name, 'email')) {
        $value = 'zzland' . strtolower($tag) . '@example.invalid';
        return [$value, $value];
    }
    if ($kind === 'url' || str_contains($name, 'url') || str_contains($name, 'link')) {
        $value = 'https://example.invalid/zzland' . strtolower($tag);
        return [$value, 'zzland' . strtolower($tag)];
    }
    if (in_array($kind, ['text', 'textarea'], true) && !cmsStructured((string) $f['name'], (string) ($f['value'] ?? ''))) {
        $value = 'ZZLAND' . $tag;
        return [$value, $value];
    }

    return null;
}

/** What the page says after a save: the flash message, if there is one. */
function flashOn(string $body): string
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
    // A page can carry more than one message -- a leftover "saved" from
    // the last put-back, then the complaint about this one. The complaint
    // is the answer; taking the first message would hide it.
    foreach ($messages as $text) {
        if (!preg_match('/successfully|saved|updated\.?$|added\.?$|created\.?$/i', $text)) {
            return $text;
        }
    }

    return $messages === [] ? '' : $messages[0];
}

/* ---- the pages that edit a record ---------------------------------- */
$pages = [];

// Every GET route that ends in /edit, with a real record behind it.
$routes = (string) file_get_contents($root . '/routes/web.php');
$tableFor = [
    'students' => 'students', 'users' => 'users', 'classes' => 'classes',
    'institutes' => 'institutes', 'seminars' => 'seminars', 'parents' => 'parents',
    'notices' => 'notices', 'topics' => 'topics',
];
if (preg_match_all("#router->get\('(/([a-z-]+)/\{[a-zA-Z]+\}/edit)'#", $routes, $m, PREG_SET_ORDER)) {
    foreach ($m as $hit) {
        $table = $tableFor[$hit[2]] ?? null;
        if ($table === null || !isset($columns[$table])) {
            continue;
        }
        try {
            // Nobody manages their own account from the Users page, and a
            // second super admin is nobody's to manage either, so the
            // first row would bounce us to a redirect.
            $pick = $table === 'users'
                ? "SELECT id FROM `users` WHERE role <> 'super_admin' AND status = 'active' ORDER BY id LIMIT 1"
                : "SELECT id FROM `$table` ORDER BY id LIMIT 1";
            $id = $db->query($pick)->fetchColumn();
        } catch (Throwable $e) {
            continue;
        }
        if ($id === false) {
            continue;
        }
        $pages['/' . $hit[2]] = preg_replace('#\{[a-zA-Z]+\}#', (string) (int) $id, $hit[1]);
    }
}

// List pages that edit their rows in place.
foreach (['/downloads/manage', '/settings/ads', '/settings/hero-media', '/topics'] as $listPage) {
    $pages[$listPage] = $listPage;
}

ksort($pages);

printf("Type into one box: does that box reach the database?\n%s\n\n", str_repeat('=', 68));
printf(
    "Signed in as %s.\n  %d pages that edit a record.\n  %d tables with text in them to search.\n\n",
    $who,
    count($pages),
    count($columns)
);

$landed = [];
$refused = [];
$nowhere = [];
$skipped = [];
$restoreFailed = [];

foreach ($pages as $kind => $path) {
    $page = cmsReq($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        $skipped[] = [$kind, '-', 'the page did not open (HTTP ' . $page['status'] . ')'];
        continue;
    }
    $doc = cmsDom($page['body']);
    if ($doc === null) {
        $skipped[] = [$kind, '-', 'the page could not be read'];
        continue;
    }

    $record = preg_replace('#/edit$#', '', $path) ?: $path;
    $donePatterns = [];

    foreach ($doc->getElementsByTagName('form') as $form) {
        /** @var DOMElement $form */
        if (strtolower($form->getAttribute('method')) !== 'post') {
            continue;
        }
        $action = (string) parse_url($form->getAttribute('action'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($action, $basePath)) {
            $action = substr($action, strlen($basePath));
        }
        if ($action === '') {
            $action = $path;
        }

        // On an Edit page, the form that saves that record. On a list
        // page, a row's own save -- never the "add one" form at the top,
        // which would have this test creating records instead of editing
        // them. One row of each kind is enough.
        $isEditPage = str_ends_with($path, '/edit');
        $isRecordForm = $isEditPage && ($action === $path || $action === $record);
        $isRowForm = (bool) preg_match('#/\d+/(update|edit)$#', $action);
        if (!$isRecordForm && !$isRowForm) {
            continue;
        }
        $pattern = preg_replace('#/\d+/#', '/{id}/', $action);
        if (isset($donePatterns[$pattern])) {
            continue;
        }
        $donePatterns[$pattern] = true;

        $fields = cmsFieldsOf($form);
        $before = cmsPayload($fields, null);

        foreach ($fields as $f) {
            $name = (string) $f['name'];
            if (str_contains(strtolower($name), 'csrf') || $name === '_method' || str_contains(strtolower($name), 'token')) {
                continue;
            }
            $shape = shapedValue($f);
            if ($shape === null) {
                $skipped[] = [$kind, $name, 'no value of that shape is unique enough to search for'];
                continue;
            }
            [$typed, $marker] = $shape;

            // Build the payload from what the form already holds and
            // change this one box by hand. The shared helper only changes
            // boxes it considers free text, so asking it to change a
            // phone number posted the old number back and the field would
            // have been reported as going nowhere when nothing had been
            // typed into it at all.
            $post = cmsPayload($fields, null);
            if (!array_key_exists($name, $post)) {
                $skipped[] = [$kind, $name, 'the form does not post this box'];
                continue;
            }
            $post[$name] = $typed;
            if (($post[$name] ?? null) !== $typed) {
                $skipped[] = [$kind, $name, 'could not be typed into'];
                continue;
            }
            $sent = cmsReq($base . $action, $sid, $ua, $post);

            $at = whereDidItLand($db, $columns, $marker);
            if ($at !== null && in_array(explode('.', $at)[0], HISTORY_TABLES, true)) {
                $at = null;   // only the audit log has it: nothing was stored
            }

            if ($at !== null) {
                $landed[] = [$kind, $name, $at];
                if ($verbose) {
                    printf("  lands     %-26s %-26s -> %s\n", $kind, $name, $at);
                }
            } else {
                // Did the save say why, or did it just swallow it?
                $said = flashOn(cmsReq($base . $path, $sid, $ua)['body']);
                if ($said !== '' && !preg_match('/successfully|updated\.?$|saved/i', $said)) {
                    $refused[] = [$kind, $name, $said];
                    printf("  refused   %-26s %-26s %s\n", $kind, $name, mb_substr($said, 0, 60));
                } else {
                    $nowhere[] = [$kind, $name, (int) $sent['status']];
                    printf("  NOWHERE   %-26s %-26s (saved with no complaint, HTTP %d)\n", $kind, $name, (int) $sent['status']);
                }
            }

            cmsReq($base . $action, $sid, $ua, $before);
            // Read the page once so the put-back's own "saved" message is
            // consumed here, and cannot be mistaken for the next field's
            // answer.
            cmsReq($base . $path, $sid, $ua);
            if (whereDidItLand($db, $columns, $marker, true) !== null) {
                $restoreFailed[] = [$kind, $name, $marker];
            }
        }
    }
}

/* ---- the report ---------------------------------------------------- */
$tried = count($landed) + count($refused) + count($nowhere);
printf(
    "\n%d field%s typed into, one at a time.\n  %d reach the database.\n  %d refused, with a reason.\n  %d go nowhere.\n  %d skipped.\n",
    $tried,
    $tried === 1 ? '' : 's',
    count($landed),
    count($refused),
    count($nowhere),
    count($skipped)
);

if ($verbose && $skipped !== []) {
    echo "\nSkipped\n";
    foreach ($skipped as [$kind, $name, $why]) {
        printf("  %-26s %-26s %s\n", $kind, $name, $why);
    }
}

if ($refused !== []) {
    echo "\nRefused, and said so -- the system working, not a fault:\n";
    foreach ($refused as [$kind, $name, $said]) {
        printf("  %-26s %-26s %s\n", $kind, $name, mb_substr($said, 0, 70));
    }
}

if ($restoreFailed !== []) {
    echo "\nCOULD NOT BE PUT BACK from the form -- the box has no way to empty it:\n";
    foreach ($restoreFailed as [$kind, $name, $marker]) {
        $at = whereDidItLand($db, $columns, $marker, true);
        printf("  %-26s %-26s %s\n", $kind, $name, $at ?? '(gone now)');
        if ($at !== null) {
            [$table, $col] = explode('.', $at);
            try {
                $db->prepare("UPDATE `$table` SET `$col` = NULL WHERE `$col` LIKE :m")
                   ->execute([':m' => '%' . $marker . '%']);
            } catch (Throwable $e) {
                $db->prepare("UPDATE `$table` SET `$col` = '' WHERE `$col` LIKE :m2")
                   ->execute([':m2' => '%' . $marker . '%']);
            }
        }
    }
    echo "  (cleared by hand, so nothing of the test is left behind)\n";
}

if ($nowhere !== []) {
    echo "\nTHESE BOXES GO NOWHERE, AND SAY NOTHING. Typing in them changes nothing:\n";
    foreach ($nowhere as [$kind, $name, $status]) {
        printf("  %-26s %-26s HTTP %d\n", $kind, $name, $status);
    }
}

$bad = count($nowhere);
if ($bad === 0) {
    echo "\nEvery box either reaches the database or says why it will not. OK\n";
}

cmsSignOut($sid);
exit($bad > 0 ? 1 : 0);
