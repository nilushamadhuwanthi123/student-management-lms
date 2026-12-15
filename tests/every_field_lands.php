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

// This test types into real records and creates real ones. It is for a
// development copy, and says so rather than finding out the hard way.
if ((string) env('APP_ENV', 'development') === 'production') {
    fwrite(STDERR, "Refusing to run against a production database.\n");
    exit(2);
}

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

/**
 * What a row of this table is called in the audit log and in the bell
 * notifications. Spellings differ, so every plausible one is tried.
 */
function entityNamesFor(string $table): array
{
    $special = [
        'classes'         => ['class'],
        'class_materials' => ['material', 'class_material'],
        'recordings'      => ['recording', 'class_recording'],
        'institutes'      => ['institute', 'branch'],
        'past_papers'     => ['past_paper', 'paper'],
    ];
    $names = $special[$table] ?? [rtrim($table, 's')];
    $names[] = $table;

    return array_values(array_unique($names));
}

/**
 * Is this message only "it worked", or does it go on to say something?
 *
 * "Branch saved. That is not a Google Maps link, so the map was left as
 * it was." contains the word saved, but it is a complaint: the sentence
 * does not stop there. Only a message that ENDS on the good word is a
 * plain success.
 */
function looksLikeSuccess(string $message): bool
{
    return (bool) preg_match('/(successfully|saved|updated|added|created|registered|removed|deleted)\s*[.!]?\s*$/i', $message);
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
        if (!looksLikeSuccess($text)) {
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
/* Every marker this run types anywhere, so the log lines and the bell
 * notifications it sets off can be taken back at the end. Changing a
 * class's hall tells every student in it; putting the hall back does
 * not take that message off their screens. */
$allMarkers = [];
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
            $allMarkers[] = $marker;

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
                if ($said !== '' && !looksLikeSuccess($said)) {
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

/* ================================================================== *
 * The same question on the way in: a record being made for the first
 * time.
 *
 * The WhatsApp number asked for at registration was never stored, and
 * no test noticed, because the Edit pages are the ones that get walked.
 * A create form is harder to test safely -- it leaves a record behind --
 * so this one fills a form once, asks where each box went, and then
 * removes what it made, children first.
 * ================================================================== */

echo "\nAnd on the way in: making a record for the first time\n";

/** Child rows that must go before their parent can. */
const CHILDREN_OF = [
    'students'   => [['parents', 'student_id'], ['enrollments', 'student_id'], ['student_goals', 'student_id'], ['attendance', 'student_id'], ['payments', 'student_id']],
    'classes'    => [['enrollments', 'class_id'], ['attendance', 'class_id'], ['payments', 'class_id']],
    'institutes' => [],
    'users'      => [['user_institutes', 'user_id'], ['user_classes', 'user_id']],
    'seminars'   => [['seminar_registrations', 'seminar_id']],
    'notices'    => [],
];

/* Before a single record is made: the highest id in every table. Anything
 * above these at the end is a row this run left behind, whether or not a
 * marker of ours is still in it. */
$highestBefore = [];
foreach (array_keys($columns) as $table0) {
    try {
        $highestBefore[$table0] = (int) $db->query("SELECT COALESCE(MAX(id), 0) FROM `$table0`")->fetchColumn();
    } catch (Throwable $e) {
        // No id column: nothing to compare.
    }
}

$createPages = [];
$routesText = (string) file_get_contents($root . '/routes/web.php');
if (preg_match_all("#router->get\('(/[a-z-]+/create)'#", $routesText, $m)) {
    foreach ($m[1] as $path) {
        $createPages[$path] = $path;
    }
}
// The ones that live inside a class need a real class to live in.
$aClass = (int) ($db->query("SELECT id FROM classes WHERE status = 'active' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
if ($aClass > 0 && preg_match_all("#router->get\('(/classes/\{[a-zA-Z]+\}/([a-z-]+)/create)'#", $routesText, $mm, PREG_SET_ORDER)) {
    foreach ($mm as $hit) {
        $createPages['/classes/' . $hit[2] . '/create'] = str_replace(['{classId}', '{id}'], (string) $aClass, $hit[1]);
    }
}
ksort($createPages);

$madeLanded = [];
$madeNowhere = [];
$madeRefused = [];
$couldNotCreate = [];
$leftBehind = [];

foreach ($createPages as $kind => $path) {
    $page = cmsReq($base . $path, $sid, $ua);
    if ($page['status'] !== 200) {
        $couldNotCreate[] = [$kind, 'the page did not open (HTTP ' . $page['status'] . ')'];
        continue;
    }
    $doc = cmsDom($page['body']);
    if ($doc === null) {
        $couldNotCreate[] = [$kind, 'the page could not be read'];
        continue;
    }

    $form = null;
    $action = $path;
    foreach ($doc->getElementsByTagName('form') as $f) {
        /** @var DOMElement $f */
        if (strtolower($f->getAttribute('method')) !== 'post') {
            continue;
        }
        $a = (string) parse_url($f->getAttribute('action'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($a, $basePath)) {
            $a = substr($a, strlen($basePath));
        }
        if ($a === '' ) {
            $a = $path;
        }
        // The form that creates: it posts to this page or to the list it
        // belongs to, and it has more than a search box in it.
        if (count(cmsFieldsOf($f)) >= 3) {
            $form = $f;
            $action = $a;
            break;
        }
    }
    if ($form === null) {
        $couldNotCreate[] = [$kind, 'no form on the page makes a record'];
        continue;
    }

    // Fill it the way a person would: every box that takes free text
    // gets its own value, so each one can be looked for separately.
    $fields = cmsFieldsOf($form);
    $post = cmsPayload($fields, null);
    $markers = [];
    foreach ($fields as $f) {
        $name = (string) $f['name'];
        if (str_contains(strtolower($name), 'csrf') || $name === '_method' || !array_key_exists($name, $post)) {
            continue;
        }
        if ($f['kind'] === 'select') {
            // A required picker with nothing chosen stops the save, so
            // take the first real option.
            if (trim((string) $post[$name]) === '') {
                foreach (($f['options'] ?? []) as $opt) {
                    if (trim((string) $opt) !== '') {
                        $post[$name] = $opt;
                        break;
                    }
                }
            }
            continue;
        }
        $shape = shapedValue($f);
        if ($shape === null) {
            // Dates and numbers: give the save something it will accept.
            if ($f['kind'] === 'date' && trim((string) $post[$name]) === '') {
                $post[$name] = date('Y-m-d');
            }
            if ($f['kind'] === 'number' && trim((string) $post[$name]) === '') {
                $post[$name] = '1';
            }
            continue;
        }
        [$typed, $needle] = $shape;
        $post[$name] = $typed;
        $markers[$name] = $needle;
        $allMarkers[] = $needle;
    }

    if ($markers === []) {
        $couldNotCreate[] = [$kind, 'nothing on the form takes free text'];
        continue;
    }

    $sent = cmsReq($base . $action, $sid, $ua, $post);

    // What did the save say? One message covers the whole form here,
    // so a box that stored nothing while the page complained is a
    // refusal with a reason, not a box that swallows what is typed.
    $said = flashOn($sent['body']);
    if ($said === '') {
        $said = flashOn(cmsReq($base . $path, $sid, $ua)['body']);
    }
    $complaint = ($said !== '' && !looksLikeSuccess($said)) ? $said : '';

    // Where did each box go?
    $foundAny = null;
    $landedHere = [];
    $nowhereHere = [];
    $refusedHere = [];
    foreach ($markers as $name => $needle) {
        $at = whereDidItLand($db, $columns, $needle);
        if ($at !== null && in_array(explode('.', $at)[0], HISTORY_TABLES, true)) {
            $at = null;
        }
        if ($at !== null) {
            $landedHere[] = [$kind, $name, $at];
            $foundAny = $foundAny ?? $at;
        } elseif ($complaint !== '') {
            $refusedHere[] = [$kind, $name, $complaint];
        } else {
            $nowhereHere[] = [$kind, $name];
        }
    }

    if ($foundAny === null) {
        // Nothing was created, so nothing can be said about the boxes on
        // this form -- and there is nothing to take away either.
        $couldNotCreate[] = [$kind, $said !== '' ? $said : 'nothing was created (HTTP ' . (int) $sent['status'] . ')'];
        continue;
    }

    $madeLanded = array_merge($madeLanded, $landedHere);
    $madeNowhere = array_merge($madeNowhere, $nowhereHere);
    $madeRefused = array_merge($madeRefused, $refusedHere);

    if ($verbose) {
        foreach ($landedHere as [, $n, $at]) {
            printf("  lands     %-26s %-26s -> %s\n", $kind, $n, $at);
        }
    }
    foreach ($refusedHere as [, $n, $why]) {
        printf("  refused   %-26s %-26s %s\n", $kind, $n, mb_substr($why, 0, 60));
    }
    foreach ($nowhereHere as [, $n]) {
        printf("  NOWHERE   %-26s %s\n", $kind, $n);
    }

    /* ---- put the database back ------------------------------------ *
     * Every marker is a string only this run has ever written, so any
     * row holding one was made by this run. Known children go by their
     * parent's id first; then the whole sweep is repeated until a pass
     * finds nothing, which lets a parent go once its children have.
     * --------------------------------------------------------------- */
    for ($pass = 1; $pass <= 4; $pass++) {
        $stillAny = false;
        foreach ($markers as $needle2) {
            foreach ($columns as $table2 => $cols2) {
                if (in_array($table2, HISTORY_TABLES, true) || $cols2 === []) {
                    continue;
                }
                $where = [];
                $args = [];
                foreach (array_values($cols2) as $i => $c) {
                    $where[] = '`' . $c . '` LIKE :m' . $i;
                    $args[':m' . $i] = '%' . $needle2 . '%';
                }
                try {
                    $stmt = $db->prepare("SELECT `id` FROM `$table2` WHERE " . implode(' OR ', $where));
                    $stmt->execute($args);
                    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                } catch (Throwable $e) {
                    continue; // No id column, or a view: nothing to remove here.
                }
                foreach ($ids as $rowId) {
                    $stillAny = true;
                    foreach (CHILDREN_OF[$table2] ?? [] as [$childTable, $childCol]) {
                        try {
                            $db->prepare("DELETE FROM `$childTable` WHERE `$childCol` = :i")->execute([':i' => $rowId]);
                        } catch (Throwable $e) {
                            // A table this database does not have is not a problem.
                        }
                    }
                    // The log lines and the bell notifications this
                    // record set off. Left alone they would show the
                    // office a seminar or notice that no longer exists.
                    foreach (entityNamesFor($table2) as $entityName) {
                        try {
                            $db->prepare("DELETE FROM `audit_log` WHERE entity_id = :i AND entity_type = :t")
                               ->execute([':i' => $rowId, ':t' => $entityName]);
                        } catch (Throwable $e) {
                        }
                        try {
                            $db->prepare("DELETE FROM `notifications` WHERE related_entity_id = :i AND related_entity_type = :t")
                               ->execute([':i' => $rowId, ':t' => $entityName]);
                        } catch (Throwable $e) {
                        }
                    }
                    try {
                        $db->prepare("DELETE FROM `$table2` WHERE `id` = :i")->execute([':i' => $rowId]);
                    } catch (Throwable $e) {
                        // Something still points at it; a later pass tries again.
                    }
                }
            }
        }
        if (!$stillAny) {
            break;
        }
    }

    // A notification or log line that quotes the record by name is still
    // this run's litter, even though those tables do not count as storage.
    foreach ($markers as $needle2) {
        foreach (['notifications' => ['title', 'body'], 'audit_log' => ['description', 'details']] as $logTable => $logCols) {
            foreach ($logCols as $logCol) {
                try {
                    $db->prepare("DELETE FROM `$logTable` WHERE `$logCol` LIKE :m")
                       ->execute([':m' => '%' . $needle2 . '%']);
                } catch (Throwable $e) {
                    // That table does not have that column here.
                }
            }
        }
    }

    foreach ($markers as $needle2) {
        $still = whereDidItLand($db, $columns, $needle2, true);
        if ($still !== null) {
            $leftBehind[] = [$kind, $still, $needle2];
        }
    }
}

/* Anything new still sitting in a table that the sweep did not account
 * for. History tables are meant to grow, so they do not count. */
$newRows = [];
foreach ($highestBefore as $table0 => $was) {
    if (in_array($table0, HISTORY_TABLES, true)) {
        continue;
    }
    try {
        $now = (int) $db->query("SELECT COUNT(*) FROM `$table0` WHERE id > " . $was)->fetchColumn();
    } catch (Throwable $e) {
        continue;
    }
    if ($now > 0) {
        $newRows[$table0] = $now;
    }
}

$madeTried = count($madeLanded) + count($madeRefused) + count($madeNowhere);
printf(
    "\n%d box%s on the create forms.\n  %d reach the database.\n  %d refused, with a reason.\n  %d go nowhere.\n  %d form%s could not be used.\n",
    $madeTried,
    $madeTried === 1 ? '' : 'es',
    count($madeLanded),
    count($madeRefused),
    count($madeNowhere),
    count($couldNotCreate),
    count($couldNotCreate) === 1 ? '' : 's'
);

if ($madeRefused !== []) {
    echo "\nRefused on the way in, and said why:\n";
    foreach ($madeRefused as [$kind, $name, $why]) {
        printf("  %-26s %-26s %s\n", $kind, $name, mb_substr($why, 0, 70));
    }
}

if ($couldNotCreate !== []) {
    echo "\nForms this test could not make a record with (a file to attach, a\nrequired picker it cannot guess, or the save refusing it):\n";
    foreach ($couldNotCreate as [$kind, $why]) {
        printf("  %-26s %s\n", $kind, mb_substr($why, 0, 70));
    }
    echo "  (a form that insists on a file is filled with a real file by\n   tests/every_write_path.php instead, which this test cannot do.)\n";
}

if ($madeNowhere !== []) {
    echo "\nBOXES ON A CREATE FORM THAT GO NOWHERE:\n";
    foreach ($madeNowhere as [$kind, $name]) {
        printf("  %-26s %s\n", $kind, $name);
    }
}

if ($newRows !== []) {
    echo "\nNEW ROWS LEFT IN THE DATABASE by this run -- please look at these:\n";
    foreach ($newRows as $table0 => $n) {
        printf("  %-26s %d row%s above id %d\n", $table0, $n, $n === 1 ? '' : 's', $highestBefore[$table0]);
    }
}

if ($leftBehind !== []) {
    echo "\nCOULD NOT BE REMOVED -- please look at these rows:\n";
    foreach ($leftBehind as [$kind, $where, $needle]) {
        printf("  %-26s %-30s %s\n", $kind, $where, $needle);
    }
}

$bad += count($madeNowhere) + count($leftBehind) + count($newRows);


if ($bad === 0) {
    echo "\nEvery box, on the way in and on the way back, either reaches the\ndatabase or says why it will not. OK\n";
}

/* ---- the messages this run set off ------------------------------- *
 * The records are back as they were, but a saved change also writes a
 * log line and tells people in the bell. Those quote the marker, so
 * they can be found exactly and taken back -- otherwise the office is
 * left reading "the hall is now ZZEDIT104529".
 * ------------------------------------------------------------------ */
$noise = 0;
foreach (array_unique($allMarkers) as $marker) {
    foreach (['notifications' => ['title', 'body'], 'audit_log' => ['description', 'details']] as $logTable => $logCols) {
        foreach ($logCols as $logCol) {
            try {
                $stmt = $db->prepare("DELETE FROM `$logTable` WHERE `$logCol` LIKE :m");
                $stmt->execute([':m' => '%' . $marker . '%']);
                $noise += $stmt->rowCount();
            } catch (Throwable $e) {
                // That table does not have that column here.
            }
        }
    }
}
if ($noise > 0) {
    printf("\n%d message%s this run set off %s taken back, so nobody is left\nreading a notice about a change that no longer exists.\n", $noise, $noise === 1 ? '' : 's', $noise === 1 ? 'was' : 'were');
}

cmsSignOut($sid);
exit($bad > 0 ? 1 : 0);
