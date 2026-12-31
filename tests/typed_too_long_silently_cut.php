<?php
/**
 * Text that is quietly cut in half on the way into the database.
 *
 * MySQL here runs without STRICT_TRANS_TABLES. A value longer than
 * its column is not refused: it is trimmed to fit and saved, with no
 * error and nothing in the log. The office types a full address, the
 * form says "saved", and half of it is gone -- which is the shape of
 * complaint the client keeps sending.
 *
 * A box is safe when it cannot take more than its column holds:
 * either the form limits it (maxlength) or the code cuts it on
 * purpose (mb_substr) before saving. Anything else is a trap, and
 * whether it has been sprung yet only depends on how long a name
 * somebody has typed.
 *
 * Usage:  php tests/typed_too_long_silently_cut.php [--verbose]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$db = Database::connect();

/** Boxes whose length is handled somewhere this check cannot see. */
const HANDLED_ELSEWHERE = [
    // key: "input name" => why
    '_csrf_token' => 'not a column',
    'password'    => 'hashed, never stored as typed',
];

echo "Text that would be quietly cut on the way in\n";
echo str_repeat('=', 72) . "\n";

$mode = (string) $db->query('SELECT @@sql_mode')->fetchColumn();
$strict = str_contains($mode, 'STRICT_TRANS_TABLES') || str_contains($mode, 'STRICT_ALL_TABLES');
printf("  sql_mode %s strict, so an over-long value is %s\n\n",
    $strict ? 'IS' : 'is NOT',
    $strict ? 'refused with an error' : 'silently trimmed to fit');

// ---- every text column, and how much it holds -------------------------
//
// The same column name lives in several tables -- phone1 is 20
// characters on institutes and more on students -- so the table is
// worked out from the folder the form sits in, and only falls back
// to the shortest column of that name when the folder says nothing.
$byTable = [];   // table => [column => length]
$shortest = [];  // column => ['len' =>, 'table' =>]
foreach ($db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $table) {
    foreach ($db->query("SHOW COLUMNS FROM `$table`") as $col) {
        if (!preg_match('/^varchar\((\d+)\)$/i', (string) $col['Type'], $m)) { continue; }
        $len = (int) $m[1];
        $name = (string) $col['Field'];
        $byTable[$table][$name] = $len;
        if (!isset($shortest[$name]) || $len < $shortest[$name]['len']) {
            $shortest[$name] = ['len' => $len, 'table' => $table];
        }
    }
}

/** The table a view's folder is about, if any. */
$tableForFolder = static function (string $viewPath) use ($byTable): ?string {
    if (!preg_match('#Views/([^/]+)/#', $viewPath, $m)) { return null; }
    $folder = strtolower($m[1]);
    $tries = [
        $folder,
        rtrim($folder, 's'),
        $folder . 's',
        rtrim($folder, 's') . 'es',
    ];
    foreach ($tries as $t) {
        if (isset($byTable[$t])) { return $t; }
    }

    return null;
};

// ---- where the code cuts a value on purpose ---------------------------
$cutsOnPurpose = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root . '/app', FilesystemIterator::SKIP_DOTS
));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    // mb_substr($title, 0, 190) sitting next to a bind of the same name
    if (preg_match_all('/mb_substr\(\s*\$(\w+)/', $src, $m)) {
        foreach ($m[1] as $var) { $cutsOnPurpose[strtolower($var)] = true; }
    }
    if (preg_match_all('/substr\(\s*\(string\)\s*\(?\$_POST\[[\'"](\w+)/', $src, $m)) {
        foreach ($m[1] as $var) { $cutsOnPurpose[strtolower($var)] = true; }
    }
}

// ---- every box a person can type into ---------------------------------
$views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root . '/app/Views', FilesystemIterator::SKIP_DOTS
));

$checked = 0;
$safeByForm = 0;
$safeByCode = 0;
$risky = [];
$seen = [];

foreach ($views as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    $short = ltrim(str_replace([str_replace('\\', '/', $root), '\\'], ['', '/'],
                   str_replace('\\', '/', $f->getPathname())), '/');

    if (!preg_match_all('/<input\b[^>]*>/is', $src, $tags, PREG_OFFSET_CAPTURE)) { continue; }

    foreach ($tags[0] as $hit) {
        $tag = $hit[0];
        if (!preg_match('/\bname\s*=\s*"([^"\[]+)"/', $tag, $nm)) { continue; }
        $name = $nm[1];

        // Only free text. A date, a number or a colour cannot overflow.
        $type = preg_match('/\btype\s*=\s*"(\w+)"/i', $tag, $tm) ? strtolower($tm[1]) : 'text';
        if (!in_array($type, ['text', 'email', 'url', 'tel', 'search'], true)) { continue; }
        if (isset(HANDLED_ELSEWHERE[$name])) { continue; }
        $table = $tableForFolder($short);
        if ($table !== null && isset($byTable[$table][$name])) {
            $limit = $byTable[$table][$name];
            $colLabel = $table . '.' . $name;
        } elseif (isset($shortest[$name])) {
            $limit = $shortest[$name]['len'];
            $colLabel = $shortest[$name]['table'] . '.' . $name . ' (nearest match)';
        } else {
            continue;                                        // not a column
        }

        $key = $short . '|' . $name;
        if (isset($seen[$key])) { continue; }
        $seen[$key] = true;
        $checked++;

        if (preg_match('/\bmaxlength\s*=\s*"?(\d+)/i', $tag, $lm) && (int) $lm[1] <= $limit) {
            $safeByForm++;
            continue;
        }
        if (isset($cutsOnPurpose[strtolower($name)])) {
            $safeByCode++;
            if ($verbose) {
                printf("  --      %-22s cut to fit in the code before saving\n", $name);
            }
            continue;
        }

        $line = substr_count(substr($src, 0, (int) $hit[1]), "\n") + 1;
        $risky[] = [
            'name' => $name,
            'where' => $short . ':' . $line,
            'col' => $colLabel,
            'len' => $limit,
            'max' => isset($lm[1]) ? (int) $lm[1] : null,
        ];
    }
}

printf("  %d boxes write to a text column\n", $checked);
printf("  %d are limited by the form, %d are cut in the code\n\n", $safeByForm, $safeByCode);

if ($risky === []) {
    echo "  Every one of them is held to what its column can hold.\n\n";
    echo str_repeat('=', 72) . "\n";
    echo "0 boxes that would lose what was typed\n";
    exit(0);
}

echo "  These take more than their column holds. On this server the\n";
echo "  extra is dropped without a word:\n\n";
foreach ($risky as $r) {
    printf("    %-20s %-28s holds %d%s\n",
        $r['name'], $r['col'], $r['len'],
        $r['max'] !== null ? ', form allows ' . $r['max'] : ', form has no limit');
    printf("      %s\n", $r['where']);
}
echo "\n  Add maxlength to the box, or cut it in the controller before\n";
echo "  saving and tell the person it was shortened.\n\n";
echo str_repeat('=', 72) . "\n";
echo count($risky) . " boxes that would lose what was typed\n";
exit(1);
