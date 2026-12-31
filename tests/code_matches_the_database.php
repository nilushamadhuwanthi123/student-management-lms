<?php

declare(strict_types=1);

/**
 * Does the code name things that exist?
 *
 * Adding a test to the calendar answered 500 for every teacher: the line
 * that told the families asked for a class that was never written and,
 * behind that, for students.user_id, a column that was never there. PHP
 * says nothing about either until somebody presses the button.
 *
 *  1. Every App\ class the code mentions has a file, spelt with the same
 *     capitals. (Windows forgives the capitals. The live server does not.)
 *  2. Every fixed SQL statement is prepared -- not run -- against the real
 *     database, which answers at once if a table or column is missing.
 *  3. The two student forms build their class list from the names the
 *     address behind them really sends.
 *
 * Changes nothing. Run:  php tests/code_matches_the_database.php
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
if (!defined('BASE_URL')) { define('BASE_URL', ''); }
require_once $root . '/config/app.php';
require_once $root . '/config/database.php';

$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$fail): void {
    echo ($good ? '  ok    ' : '  FAIL  ') . $what . ($good ? '' : '   <- ' . $detail) . "\n";
    $fail += $good ? 0 : 1;
};

$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'php') { $files[] = strtr($f->getPathname(), '\\', '/'); }
}
$rootSlash = strtr($root, '\\', '/');

// ---- 1. classes -----------------------------------------------------
$have = [];
foreach ($files as $f) {
    $s = (string) file_get_contents($f);
    if (preg_match('/^namespace\s+([\w\\\\]+);/m', $s, $n)
        && preg_match_all('/^(?:final |abstract )?(?:class|interface|trait|enum)\s+(\w+)/m', $s, $m)) {
        foreach ($m[1] as $c) { $have[$n[1] . '\\' . $c] = $f; }
    }
}
$ok('classes were found', count($have) > 40, (string) count($have));

$badFile = [];
foreach ($have as $class => $f) {
    if ($rootSlash . '/app/' . strtr(substr($class, 4), '\\', '/') . '.php' !== $f) { $badFile[] = $class; }
}
$ok('every class is in the file the loader looks for', $badFile === [], implode(', ', $badFile));

$unknown = [];
foreach ($files as $f) {
    $code = (string) preg_replace('~/\*.*?\*/|(?<!:)//[^\n]*~s', '', (string) file_get_contents($f));
    preg_match_all('/^use\s+(App\\\\[\w\\\\]+)/m', $code, $u);
    preg_match_all('/(?:new\s+)?\\\\(App\\\\[\w\\\\]+)(?=\s*(?:\(|::))/', $code, $n);
    foreach (array_merge($u[1], $n[1]) as $class) {
        if (!isset($have[$class])) { $unknown[] = $class . ' in ' . basename($f); }
    }
}
$ok('every App\\ class that is used exists', $unknown === [], implode(', ', array_unique($unknown)));

// ---- 2. SQL ---------------------------------------------------------
$db = Database::connect();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$checked = 0;
$skipped = 0;
$bad = [];
foreach ($files as $f) {
    $src = (string) file_get_contents($f);
    $t = token_get_all($src);
    $c = count($t);
    $table = preg_match('/\$table\s*=\s*[\'"](\w+)/', $src, $mt) ? $mt[1] : null;
    $space = static fn ($x): bool => is_array($x) && in_array($x[0], [T_WHITESPACE, T_COMMENT], true);

    for ($i = 0; $i < $c; $i++) {
        $sql = null;
        $line = 0;
        if (is_array($t[$i]) && $t[$i][0] === T_CONSTANT_ENCAPSED_STRING) {
            $sql = stripcslashes(substr($t[$i][1], 1, -1));
            $line = $t[$i][2];
            // 'a' . 'b' is one statement; 'a' . $x is one we only half know.
            while (true) {
                $k = $i + 1;
                while ($k < $c && $space($t[$k])) { $k++; }
                if (($t[$k] ?? '') !== '.') { break; }
                $k++;
                while ($k < $c && $space($t[$k])) { $k++; }
                if (!is_array($t[$k] ?? 0) || $t[$k][0] !== T_CONSTANT_ENCAPSED_STRING) { break; }
                $sql .= stripcslashes(substr($t[$k][1], 1, -1));
                $i = $k;
            }
        } elseif ($t[$i] === '"') {
            $sql = '';
            for ($i++; $i < $c && $t[$i] !== '"'; $i++) {
                $x = $t[$i];
                if (is_array($x)) { $line = $line ?: $x[2]; }
                if (is_array($x) && $x[0] === T_ENCAPSED_AND_WHITESPACE) {
                    $sql .= stripcslashes($x[1]);
                } elseif (is_array($x) && $x[0] === T_CURLY_OPEN) {
                    $e = '';
                    while ($t[++$i] !== '}') { $e .= is_array($t[$i]) ? $t[$i][1] : $t[$i]; }
                    $sql .= $e === '$this->table' && $table !== null ? $table : "\x01";
                } else {
                    $sql .= "\x01";
                }
            }
        }
        if ($sql === null || !preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\s/', $sql)) { continue; }

        // A piece meant to sit inside a larger query names the outer
        // query's table, so it cannot be understood on its own.
        if (preg_match('/^\s*SELECT MAX\(x\.id\)/', $sql)) { continue; }

        $q = (string) preg_replace(
            ['/(IN\s*\()\s*\x01\s*(\))/i', '/(LIMIT|OFFSET)\s+\x01/i', '/AND\s+\x01/i', '/WHERE\s+\x01/i', '/ORDER BY\s+\x01/i', '/\x01/', '/(?<![\w:]):[a-z_]\w*/i'],
            ['${1}0$2', '$1 1', '', 'WHERE 1', '', ' ', '?'],
            $sql
        );
        try {
            $db->prepare($q);
            $checked++;
        } catch (PDOException $e) {
            // 1054 no such column, 1146 no such table, 1136 wrong number of values.
            if (preg_match('/\b(1054|1146|1136)\b/', $e->getMessage())) {
                $bad[] = basename($f) . ':' . $line . ' ' . preg_replace('/^.*?: \d+ /', '', $e->getMessage());
            } else {
                $skipped++;   // built from pieces, or not SQL at all
            }
        }
    }
}
$ok("the database understands {$checked} statements ({$skipped} are built from pieces and were not checked)", $bad === [] && $checked > 400, implode("\n            ", $bad));

// ---- 3. the class list on the student forms ---------------------------
$api = (string) file_get_contents($root . '/app/Controllers/ApiController.php');
foreach (['create', 'edit'] as $form) {
    $src = (string) file_get_contents($root . "/app/Views/students/{$form}.php");
    preg_match_all('/\bcls\.(\w+)/', $src, $m);
    $missing = array_filter(array_unique($m[1]), static fn (string $x): bool => !preg_match('/c\.' . $x . '\b/', $api));
    $ok("students/{$form}: the class list reads names that are sent", $m[1] !== [] && $missing === [], implode(', ', $missing));
}

echo $fail === 0 ? "\n  all good\n" : "\n  {$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
