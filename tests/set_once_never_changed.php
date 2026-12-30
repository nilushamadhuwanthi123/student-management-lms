<?php
/**
 * Values you can set when creating, but that editing never changes.
 *
 * This is the shape of fault the client keeps finding: the field is in
 * both forms, it saves the first time, and then editing it appears to
 * do nothing -- because the UPDATE statement never names that column.
 * Nothing errors, nothing is logged, and the old value simply stays.
 *
 * The check: for every table the code both inserts into and updates,
 * compare the columns of its INSERTs against the columns of its
 * UPDATEs. A column that only ever appears in an INSERT is reported,
 * unless it is one a record is not meant to change.
 */
declare(strict_types=1);

$root = dirname(__DIR__);

/**
 * Columns that are set once on purpose, each with the reason.
 *
 * Anything reported that is not on this list is a field someone can
 * type into and never change -- add it here only after reading the
 * code and finding a real reason.
 */
const SET_ONCE_ON_PURPOSE = [
    'parents.student_id' =>
        'which child a guardian belongs to; a guardian is added to a child, never moved between them',
    'topics.grade' =>
        'the update deliberately keeps the topic in its own grade list (TopicController::update)',
    'topics.subject' =>
        'the update deliberately keeps the topic in its own subject list (TopicController::update)',
];

/** Columns a record is not supposed to change after it is written. */
const SET_ONCE_BY_DESIGN = [
    'id', 'uuid', 'token', 'created_at', 'created_by', 'created_by_id',
    'creator_id', 'added_by', 'uploaded_by', 'recorded_by', 'issued_by',
    'posted_by', 'sent_by', 'raised_by', 'requested_by', 'submitted_by',
    'actor_id', 'performed_by', 'user_agent', 'ip_address', 'ip',
];

/** @return list<string> every .php file under a directory */
function php_files(string $dir): array
{
    if (!is_dir($dir)) { return []; }
    $out = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if ($f->getExtension() === 'php') { $out[] = $f->getPathname(); }
    }
    sort($out);

    return $out;
}

// Which controllers actually offer an Edit form? A table nobody can
// edit is not a fault: a contact message or an absence alert is
// written once by design. Only a record with an Edit page can
// disappoint someone by refusing to change.
$routes = (string) file_get_contents($root . '/routes/web.php');
$editable = [];
if (preg_match_all(
    '/\$router->post\(\s*[\'"][^\'"]*\/edit[\'"]\s*,\s*\[\s*[\'"]([^\'"]+)[\'"]/i',
    $routes, $rm
)) {
    foreach ($rm[1] as $class) {
        $editable[basename(str_replace('\\', '/', $class)) . '.php'] = true;
    }
}

$files = array_merge(
    php_files($root . '/app/Controllers'),
    php_files($root . '/app/Services'),
    php_files($root . '/app/Models')
);

/** @var array<string, array<string, list<string>>> table => column => where inserted */
$inserted = [];
/** @var array<string, array<string, true>> table => column => true */
$updated = [];
/** @var array<string, true> tables whose rows are replaced wholesale */
$replaced = [];

foreach ($files as $file) {
    $src = file_get_contents($file);
    $short = str_replace($root . '/', '', str_replace('\\', '/', $file));

    // A model writes "UPDATE {$this->table} SET ...". The name is in
    // the class, a few lines up -- substitute it so the statement can
    // be read like any other.
    if (preg_match('/\$table\s*=\s*[\'"](\w+)[\'"]/', $src, $tm)) {
        $src = str_replace(
            ['{$this->table}', '{$this->tableName}', '" . self::TABLE . "', '" . static::TABLE . "'],
            $tm[1],
            $src
        );
    }

    // INSERT INTO <table> (a, b, c)
    if (preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?\s*\(([^)]*)\)/is', $src, $m,
                       PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $table = strtolower($hit[1][0]);
            $hit = [$hit[0][0], $hit[1][0], $hit[2][0], 'offset' => $hit[0][1]];
            foreach (preg_split('/\s*,\s*/', trim($hit[2])) as $col) {
                $col = strtolower(trim($col, " \t\n`"));
                if ($col === '' || !preg_match('/^\w+$/', $col)) { continue; }
                $inserted[$table][$col][] = $short;
            }
            // "ON DUPLICATE KEY UPDATE" writes the same columns again.
            // Take the tail from THIS statement's own position: a file
            // with two inserts into one table would otherwise be read
            // from the first one every time.
            $tail = substr($src, $hit['offset'] + strlen($hit[0]), 600);
            if (stripos($tail, 'ON DUPLICATE KEY UPDATE') !== false) {
                foreach (preg_split('/\s*,\s*/', trim($hit[2])) as $col) {
                    $col = strtolower(trim($col, " \t\n`"));
                    if ($col !== '' && preg_match('/^\w+$/', $col)) { $updated[$table][$col] = true; }
                }
            }
        }
    }

    // REPLACE INTO <table> -- the whole row is rewritten every time.
    if (preg_match_all('/REPLACE\s+INTO\s+`?(\w+)`?/i', $src, $m)) {
        foreach ($m[1] as $t) { $replaced[strtolower($t)] = true; }
    }

    // Plenty of update statements are built at run time:
    //     $sets[] = 'venue = :v';
    //     'UPDATE seminars SET ' . implode(', ', $sets) . ' WHERE id = :id'
    // The column names are still in the file, in the fragments. Collect
    // them and credit them to whatever tables this file updates.
    $fragments = [];
    if (preg_match_all('/[\'"]\s*`?(\w+)`?\s*=\s*[:?]/', $src, $fm)) {
        foreach ($fm[1] as $col) { $fragments[strtolower($col)] = true; }
    }
    $dynamicTables = [];
    if (preg_match_all('/UPDATE\s+`?(\w+)`?\s+SET\s*[\'"]\s*\./i', $src, $dm)) {
        foreach ($dm[1] as $t) { $dynamicTables[] = strtolower($t); }
    }
    foreach ($dynamicTables as $t) {
        foreach ($fragments as $col => $_) { $updated[$t][$col] = true; }
    }

    // "UPDATE $table SET password_hash = ..." -- the table is chosen at
    // run time from a short list the file itself holds. Credit the
    // columns to every table that list names: over-crediting here only
    // hides a finding if that column really is updated somewhere, and
    // under-crediting invents one that is not real.
    if (preg_match_all('/UPDATE\s+\$(\w+)\s+SET\s+(.*?)\bWHERE\b/is', $src, $vm, PREG_SET_ORDER)) {
        $candidates = [];
        if (preg_match_all('/[\'"](\w+)[\'"]\s*=>\s*[\'"](\w+)[\'"]/', $src, $cm)) {
            foreach ($cm[2] as $t) { $candidates[strtolower($t)] = true; }
        }
        foreach ($vm as $hit) {
            if (preg_match_all('/`?(\w+)`?\s*=/', $hit[2], $cols)) {
                foreach (array_keys($candidates) as $t) {
                    foreach ($cols[1] as $col) { $updated[$t][strtolower($col)] = true; }
                }
            }
        }
    }

    // UPDATE <table> SET a = :a, b = :b ...  (up to WHERE)
    if (preg_match_all('/UPDATE\s+`?(\w+)`?\s+SET\s+(.*?)(?:\bWHERE\b|"\s*\))/is', $src, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $table = strtolower($hit[1]);
            if (preg_match_all('/`?(\w+)`?\s*=/', $hit[2], $cols)) {
                foreach ($cols[1] as $col) { $updated[$table][strtolower($col)] = true; }
            }
        }
    }
}

echo "Values you can set once, but editing never changes\n";
echo str_repeat('=', 72) . "\n";
printf("  %d files read, %d tables inserted into, %d tables updated\n",
    count($files), count($inserted), count($updated));
printf("  %d controllers offer an Edit form\n\n", count($editable));

$findings = [];
foreach ($inserted as $table => $cols) {
    // Only entities the app actually edits are interesting. A table it
    // never updates is a log or a journal, not something with an Edit
    // form, and its columns are set once on purpose.
    if (!isset($updated[$table]) || isset($replaced[$table])) { continue; }

    foreach ($cols as $col => $where) {
        if (in_array($col, SET_ONCE_BY_DESIGN, true)) { continue; }
        if (str_ends_with($col, '_at') || str_ends_with($col, '_by')) { continue; }
        if (isset($updated[$table][$col])) { continue; }

        $where = array_values(array_unique($where));
        $fromEditable = false;
        foreach ($where as $w) {
            if (isset($editable[basename($w)])) { $fromEditable = true; break; }
        }
        if (!$fromEditable) { continue; }

        $findings[] = [
            'table' => $table,
            'column' => $col,
            'where' => $where,
            'known' => SET_ONCE_ON_PURPOSE[$table . '.' . $col] ?? null,
        ];
    }
}

$known = array_values(array_filter($findings, static fn ($f) => $f['known'] !== null));
$findings = array_values(array_filter($findings, static fn ($f) => $f['known'] === null));

if ($known !== []) {
    echo "  Set once on purpose, and why:\n";
    foreach ($known as $k) {
        printf("    %-28s %s\n", $k['table'] . '.' . $k['column'], $k['known']);
    }
    echo "\n";
}

if ($findings === []) {
    echo "  Every column an editable record can be created with can also\n";
    echo "  be changed by editing it.\n\n";
    echo str_repeat('=', 72) . "\n";
    echo count($known) . " set once on purpose, 0 that should change and cannot\n";
    exit(0);
}

usort($findings, static fn ($a, $b) => [$a['table'], $a['column']] <=> [$b['table'], $b['column']]);

echo "  These columns are written when the record is created, and no\n";
echo "  UPDATE anywhere in the app ever writes them again:\n\n";
$lastTable = '';
foreach ($findings as $f) {
    if ($f['table'] !== $lastTable) {
        echo "\n  " . $f['table'] . "\n";
        $lastTable = $f['table'];
    }
    printf("    %-28s set in %s\n", $f['column'], implode(', ', $f['where']));
}

echo "\n" . str_repeat('=', 72) . "\n";
echo count($findings) . " columns that SHOULD change and cannot ("
     . count($known) . " set once on purpose)\n";
exit(1);
