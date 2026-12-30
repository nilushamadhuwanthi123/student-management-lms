<?php
/**
 * Settings that are saved and then never read.
 *
 * The client reported that the branch photo frame would not change.
 * The CMS field was there, the controller wrote it, the column held
 * the value -- and the public page never selected it, so nothing the
 * office chose made any difference. Every lint, schema and save test
 * passed, because each half was correct on its own.
 *
 * This looks for the whole class of that fault. For every column an
 * admin form writes, it asks whether anything ever reads it back. A
 * column written and never read is either dead weight or a promise the
 * system does not keep -- and the second kind is what a client finds.
 *
 *   php tests/saved_but_never_read.php [--verbose]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$db = Database::connect();

echo "Settings that are saved and then never read\n";
echo str_repeat('=', 68) . "\n\n";

/** Every PHP file in the application, with its text. */
function sources(string $root): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app'));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') {
            $out[$f->getPathname()] = (string) file_get_contents($f->getPathname());
        }
    }
    foreach (['routes', 'bin', 'config'] as $dir) {
        foreach (glob($root . '/' . $dir . '/*.php') ?: [] as $p) {
            $out[$p] = (string) file_get_contents($p);
        }
    }

    return $out;
}

$files = sources($root);
$appText = implode("\n", $files);

/**
 * Columns a form writes: every key in an array passed to a model's
 * create/update, plus every column named in an INSERT or UPDATE.
 */
$written = [];   // table => [column => [where]]
foreach ($files as $path => $text) {
    $short = str_replace($root . DIRECTORY_SEPARATOR, '', $path);

    // UPDATE <table> SET a = :a, b = :b
    if (preg_match_all('/UPDATE\s+`?(\w+)`?\s+SET\s+(.+?)(?:WHERE|$)/is', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $table = strtolower($hit[1]);
            if (preg_match_all('/`?(\w+)`?\s*=\s*[:?]/', $hit[2], $cols)) {
                foreach ($cols[1] as $c) {
                    $written[$table][strtolower($c)][] = $short;
                }
            }
        }
    }
    // INSERT INTO <table> (a, b, c)
    if (preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?\s*\(([^)]*)\)/is', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $table = strtolower($hit[1]);
            foreach (preg_split('/\s*,\s*/', trim($hit[2])) as $c) {
                $c = strtolower(trim($c, " \t\n`"));
                if ($c !== '' && preg_match('/^\w+$/', $c)) {
                    $written[$table][$c][] = $short;
                }
            }
        }
    }
}

/**
 * Is this column ever read back?
 *
 * Read means: named in a SELECT list, or reached in PHP as $row['col'],
 * or used in a WHERE/ORDER BY. SELECT * counts as reading everything in
 * that table, so a table only ever selected with * is not examined.
 */
$selectStar = [];
if (preg_match_all('/SELECT\s+(?:DISTINCT\s+)?(?:\w+\.)?\*\s+FROM\s+`?(\w+)`?/i', $appText, $m)) {
    foreach ($m[1] as $t) { $selectStar[strtolower($t)] = true; }
}
// "SELECT a.*" style, where a is an alias of a table joined below
if (preg_match_all('/FROM\s+`?(\w+)`?\s+(\w+)\b/i', $appText, $m, PREG_SET_ORDER)) {
    foreach ($m as $hit) {
        $alias = strtolower($hit[2]);
        if ($alias !== 'as' && str_contains(strtolower($appText), $alias . '.*')) {
            $selectStar[strtolower($hit[1])] = true;
        }
    }
}

function isRead(string $column, string $appText): bool
{
    $c = preg_quote($column, '/');
    $patterns = [
        '/\$\w+\[\s*[\'"]' . $c . '[\'"]\s*\]/',          // $row['column']
        '/[\'"]' . $c . '[\'"]\s*=>/',                     // 'column' => ... (view data)
        '/SELECT[^;]{0,4000}?\b' . $c . '\b/is',           // named in a select list
        '/\bWHERE\b[^;]{0,400}?\b' . $c . '\b/is',
        '/\bORDER\s+BY\b[^;]{0,200}?\b' . $c . '\b/is',
        '/\bGROUP\s+BY\b[^;]{0,200}?\b' . $c . '\b/is',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $appText)) {
            return true;
        }
    }

    return false;
}

$tables = [];
foreach ($db->query('SHOW TABLES') as $row) { $tables[] = strtolower(array_values($row)[0]); }


/**
 * Columns the database itself reads.
 *
 * A column in a UNIQUE index is read on every insert -- that is how
 * "notify each parent at most once" and "one absence alert per day"
 * are enforced. Nothing SELECTs them, and nothing should.
 */
$guarded = [];
foreach ($tables as $t) {
    foreach ($db->query('SHOW INDEX FROM `' . $t . '`') as $r) {
        if ((string) $r['Non_unique'] === '0' && $r['Key_name'] !== 'PRIMARY') {
            $guarded[$t][strtolower((string) $r['Column_name'])] = true;
        }
    }
}

/**
 * Columns an office person can actually set.
 *
 * A column that only a background job writes -- how many parents were
 * notified, which message was queued -- is a record of what happened,
 * not a setting anyone chose. Those are worth knowing about but they
 * are not what a client reports, so they are listed apart.
 */
$formFields = [];
foreach (glob($root . '/app/Views/*/*.php') ?: [] as $v) {
    $text = (string) file_get_contents($v);
    if (preg_match_all('/name="([a-z0-9_]+)"/i', $text, $m)) {
        foreach ($m[1] as $n) { $formFields[strtolower($n)] = true; }
    }
}

$suspect = [];
$recorded = [];
$checked = 0;
foreach ($written as $table => $cols) {
    if (!in_array($table, $tables, true)) { continue; }
    if (isset($selectStar[$table])) { continue; }
    foreach ($cols as $col => $where) {
        // Bookkeeping columns are written by every save and read by none.
        if (in_array($col, ['created_at', 'updated_at', 'created_by', 'updated_by',
                            'deleted_at', 'modified_at', 'id'], true)) {
            continue;
        }
        if (isset($guarded[$table][$col])) {
            continue;   // the unique index reads it on every insert
        }
        $checked++;
        if (isRead($col, $appText)) {
            continue;
        }
        $row = [$table, $col, array_values(array_unique($where))];
        if (isset($formFields[$col])) {
            $suspect[] = $row;      // someone can type this in and nothing shows it
        } else {
            $recorded[] = $row;     // written by a job; kept as a record
        }
    }
}

printf("  %d columns are written by a form or a service.\n", $checked);
printf("  %d tables are read with SELECT *, so every column in them is read.\n\n",
       count($selectStar));

if ($recorded !== []) {
    echo "  RECORDED BUT NOT DISPLAYED ANYWHERE\n";
    echo "  " . str_repeat('-', 64) . "\n";
    foreach ($recorded as [$table, $col, $where]) {
        printf("  %-22s %-26s %s\n", $table, $col, implode(', ', array_slice($where, 0, 1)));
    }
    echo "  Written by a background job, not by a person. Not a fault --\n";
    echo "  but nothing reports them, so they answer no question today.\n\n";
}

if ($suspect === []) {
    echo "  OK  Every setting a person can type in is read back somewhere.\n";
    echo "\n" . str_repeat('=', 68) . "\n";
    printf("0 settings are saved and then ignored. %d recorded-only columns noted above.\n", count($recorded));
    exit(0);
}

echo "  WRITTEN BUT NEVER READ BACK\n";
echo "  " . str_repeat('-', 64) . "\n";
foreach ($suspect as [$table, $col, $where]) {
    printf("  %-22s %-26s written in %s\n", $table, $col,
           implode(', ', array_slice($where, 0, 2)));
}
echo "\n  Each of these is a value the office can set and nothing displays.\n";
echo "  That is what the branch banner size was: the field saved, and the\n";
echo "  page never asked for it.\n";

echo "\n" . str_repeat('=', 68) . "\n";
printf("%d to look at.\n", count($suspect));
exit(1);
