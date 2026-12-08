<?php

declare(strict_types=1);

/**
 * Does the database have everything the code asks it for?
 *
 * "Failed to create the ad" on the live site was this and nothing
 * else: the code knew about design_template, the server's database did
 * not, because the migrations had not been run there. The message gave
 * no hint, and an afternoon went into guessing.
 *
 * A missing column is invisible until the statement runs, so the rare
 * paths hide it longest -- the same way a class could not be deleted
 * for months. This reads the live schema, then reads every table and
 * column the code names, and says which ones are not there.
 *
 * Run it on the server straight after deploying: it answers "is this
 * database caught up with this code" in one line, which is the
 * question behind most of those blank 500s.
 *
 * It only reports what it is sure of -- a table named plainly, a
 * column in an INSERT list. Anything assembled at runtime is left
 * alone, because a checker that cries wolf gets ignored.
 *
 * Usage:  php tests/schema_matches_code.php [--verbose]
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';

$verbose = in_array('--verbose', array_slice($argv, 1), true);

$db = Database::connect();

// ------------------------------------------------------ the live schema

$tables = [];
foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $cols = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
    $tables[strtolower((string) $table)] = array_map('strtolower', $cols);
}

if ($tables === []) {
    fwrite(STDERR, "The database has no tables; nothing to compare against.\n");
    exit(2);
}

// ------------------------------------------------------- what code asks

$files = [];
foreach (['app', 'bin', 'config', 'routes'] as $dir) {
    $path = $root . '/' . $dir;
    if (!is_dir($path)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') {
            $files[] = $f->getPathname();
        }
    }
}
sort($files);

$missingTables = [];
$missingColumns = [];
$checkedTables = 0;
$checkedColumns = 0;

// Words that follow FROM or JOIN but are not tables of ours.
// information_schema is MySQL's own and never appears in SHOW TABLES.
$notTables = ['select', 'dual', 'lateral', 'information_schema'];

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $rel = str_replace([$root . DIRECTORY_SEPARATOR, '\\'], ['', '/'], $file);

    // Only real string literals: a word in a comment is not a query.
    foreach (token_get_all($src) as $token) {
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] !== T_CONSTANT_ENCAPSED_STRING && $token[0] !== T_ENCAPSED_AND_WHITESPACE) {
            continue;
        }

        $sql = trim($token[1], "'\"");
        $line = $token[2];

        // It must look like a statement, not a sentence. "Failed to
        // update the class" contains the word UPDATE, and the first
        // version of this checker duly reported a table called "the".
        $isSql = (bool) preg_match('/\bSELECT\b.*?\bFROM\b/is', $sql)
            || (bool) preg_match('/\bINSERT\s+INTO\b\s*`?\w+`?\s*[(]/is', $sql)
            || (bool) preg_match('/\bUPDATE\b\s*`?\w+`?\s+SET\b/is', $sql)
            || (bool) preg_match('/\bDELETE\s+FROM\b/is', $sql);

        if (!$isSql) {
            continue;
        }
        // A statement built around {$this->table} names its table at
        // runtime; there is nothing here to check.
        if (str_contains($sql, '{') || str_contains($sql, '$')) {
            continue;
        }

        // Table names: after FROM or JOIN, after INSERT INTO when a
        // column list follows, and after UPDATE when SET follows.
        $named = [];
        // Not preceded by ':' -- "BETWEEN :from AND :to" contains the
        // word FROM, and the first version of this read ":from AND" as
        // a table called "and".
        if (preg_match_all('/(?<![:\\w])(?:FROM|JOIN)\\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?/i', $sql, $mf)) {
            $named = array_merge($named, $mf[1]);
        }
        if (preg_match_all('/\\bINSERT\\s+INTO\\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?\\s*[(]/i', $sql, $mi)) {
            $named = array_merge($named, $mi[1]);
        }
        if (preg_match_all('/\\bUPDATE\\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?\\s+SET\\b/i', $sql, $mu)) {
            $named = array_merge($named, $mu[1]);
        }

        foreach ($named as $name) {
            $name = strtolower($name);
            if (in_array($name, $notTables, true)) {
                continue;
            }
            $checkedTables++;
            if (!isset($tables[$name])) {
                $missingTables[$name][] = $rel . ':' . $line;
            }
        }

        // INSERT INTO t (a, b, c) -- the column list is unambiguous.
        if (preg_match_all('/INSERT\s+INTO\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*\(([^)]*)\)/is', $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $table = strtolower($hit[1]);
                if (!isset($tables[$table])) {
                    continue;   // already reported as a missing table
                }
                foreach (preg_split('/\s*,\s*/', trim($hit[2])) ?: [] as $col) {
                    $col = strtolower(trim($col, " `\r\n\t"));
                    if ($col === '' || !preg_match('/^[a-z_][a-z0-9_]*$/', $col)) {
                        continue;
                    }
                    $checkedColumns++;
                    if (!in_array($col, $tables[$table], true)) {
                        $missingColumns[$table . '.' . $col][] = $rel . ':' . $line;
                    }
                }
            }
        }

        // UPDATE t SET a = ..., b = ...
        if (preg_match('/UPDATE\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s+SET\s+(.*?)(?:\bWHERE\b|\bORDER\b|\bLIMIT\b|$)/is', $sql, $m)) {
            $table = strtolower($m[1]);
            if (isset($tables[$table]) && !str_contains($m[2], '.')) {
                // Only a name at the start of an assignment, so that
                // "settled = 1, x = y" cannot be read as "settled1".
                if (preg_match_all('/(?:^|,)\s*`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*=/', $m[2], $cm)) {
                    foreach ($cm[1] as $col) {
                        $col = strtolower($col);
                        $checkedColumns++;
                        if (!in_array($col, $tables[$table], true)) {
                            $missingColumns[$table . '.' . $col][] = $rel . ':' . $line;
                        }
                    }
                }
            }
        }
    }
}

// ------------------------------------------------------------- report

echo "Does the database have what the code asks for?\n";
echo str_repeat('=', 68), "\n\n";
printf("  %d tables in the database, %d table references and %d columns checked.\n\n",
    count($tables), $checkedTables, $checkedColumns);

if ($missingTables === [] && $missingColumns === []) {
    echo "  OK  Every table and column the code names is there.\n";
    exit(0);
}

if ($missingTables !== []) {
    printf("  %d TABLE%s THE CODE USES AND THE DATABASE DOES NOT HAVE\n",
        count($missingTables), count($missingTables) === 1 ? '' : 'S');
    foreach ($missingTables as $name => $where) {
        printf("    %-32s %s\n", $name, implode(', ', array_slice($where, 0, $verbose ? 50 : 2)));
    }
    echo "\n";
}

if ($missingColumns !== []) {
    printf("  %d COLUMN%s THE CODE WRITES AND THE DATABASE DOES NOT HAVE\n",
        count($missingColumns), count($missingColumns) === 1 ? '' : 'S');
    foreach ($missingColumns as $name => $where) {
        printf("    %-40s %s\n", $name, implode(', ', array_slice($where, 0, $verbose ? 50 : 2)));
    }
    echo "\n";
}

echo "  This database is behind this code. Run: php bin/migrate.php\n";

exit(1);
