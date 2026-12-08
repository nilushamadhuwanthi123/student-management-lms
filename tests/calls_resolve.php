<?php

declare(strict_types=1);

/**
 * Every call in the project, checked against something that exists.
 *
 * A class could not be deleted because the controller called
 * getStudentCount(), a method nobody had written. PHP does not notice
 * until that line runs, and Delete is a path you take once a term, so
 * it sat there for months as a blank 500.
 *
 * That is not a one-off shape, it is the shape of every rarely-taken
 * branch in a codebase this size: a helper renamed, a method moved, a
 * typo in a path only reached when a form is left empty or a file is
 * the wrong kind. None of it shows up in a page load, a lint pass or a
 * crawl. It shows up the day someone presses the button.
 *
 * So this resolves them all without running anything:
 *
 *   - plain function calls, against PHP's own functions and the
 *     project's helpers
 *   - Foo::bar(), against what Foo and its parents define
 *   - $this->bar(), against the class it sits in and its parents
 *
 * It is deliberately quiet about what it cannot be sure of: a variable
 * class name, a method on something built elsewhere, a class with
 * __call. A checker that cries wolf gets ignored, and then the real
 * one is missed too.
 *
 * Usage:  php tests/calls_resolve.php [--verbose]
 */

$root = dirname(__DIR__);
$verbose = in_array('--verbose', array_slice($argv, 1), true);

// --------------------------------------------------- what the project has

$files = [];
foreach (['app', 'config', 'routes', 'bin', 'tests'] as $dir) {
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

$functions = [];                       // lower-case name => true
$classMethods = [];                    // Class => [lower-case method, ...]
$classParent = [];                     // Class => Parent
$classHasCall = [];                    // Class => bool
$fileClass = [];                       // file => Class it defines

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $tokens = token_get_all($src);

    $class = null;
    $depth = 0;
    $classDepth = null;

    for ($i = 0, $len = count($tokens); $i < $len; $i++) {
        $t = $tokens[$i];

        if ($t === '{') {
            $depth++;
            continue;
        }
        if ($t === '}') {
            $depth--;
            if ($classDepth !== null && $depth < $classDepth) {
                $class = null;
                $classDepth = null;
            }
            continue;
        }
        if (!is_array($t)) {
            continue;
        }

        // "{$this->table}" opens a brace that closes with a plain '}'.
        // Counting the close but not the open walks the depth down one
        // every time, so a class full of interpolated SQL -- which is
        // most of the models -- appeared to end at its first query, and
        // every method after that looked like it did not exist. The
        // first run of this checker reported two hundred such calls,
        // all of them real.
        if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            continue;
        }

        if ($t[0] === T_CLASS || $t[0] === T_TRAIT || $t[0] === T_INTERFACE) {
            // Skip anonymous classes and ::class.
            $j = $i + 1;
            while ($j < $len && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            if (!isset($tokens[$j]) || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;
            }
            $class = $tokens[$j][1];
            $classDepth = $depth + 1;
            $fileClass[$file] = $class;
            $classMethods[$class] ??= [];

            // extends Parent
            $k = $j;
            while ($k < $len && $tokens[$k] !== '{') {
                if (is_array($tokens[$k]) && $tokens[$k][0] === T_EXTENDS) {
                    $m = $k + 1;
                    $name = '';
                    while ($m < $len && (is_array($tokens[$m]) && in_array($tokens[$m][0], [T_WHITESPACE, T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true))) {
                        if ($tokens[$m][0] !== T_WHITESPACE) {
                            $name .= $tokens[$m][1];
                        } elseif ($name !== '') {
                            break;
                        }
                        $m++;
                    }
                    if ($name !== '') {
                        $classParent[$class] = basename(str_replace('\\', '/', $name));
                    }
                    break;
                }
                $k++;
            }
            continue;
        }

        if ($t[0] === T_FUNCTION) {
            $j = $i + 1;
            while ($j < $len && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            if (!isset($tokens[$j]) || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;   // a closure
            }
            $name = strtolower($tokens[$j][1]);
            if ($class !== null) {
                $classMethods[$class][] = $name;
                if ($name === '__call' || $name === '__callstatic') {
                    $classHasCall[$class] = true;
                }
            } else {
                $functions[$name] = true;
            }
        }
    }
}

$internal = [];
foreach (get_defined_functions()['internal'] as $fn) {
    $internal[strtolower($fn)] = true;
}

/** @return array<int, string> every method a class has, parents included */
function methodsOf(string $class, array $classMethods, array $classParent, array &$seen = []): array
{
    if (isset($seen[$class])) {
        return [];
    }
    $seen[$class] = true;

    $own = $classMethods[$class] ?? [];
    if (isset($classParent[$class])) {
        $own = array_merge($own, methodsOf($classParent[$class], $classMethods, $classParent, $seen));
    }

    return $own;
}

/** True when the class, or anything it extends, answers for anything. */
function answersAnything(string $class, array $classHasCall, array $classParent, array &$seen = []): bool
{
    if (isset($seen[$class])) {
        return false;
    }
    $seen[$class] = true;

    if (!empty($classHasCall[$class])) {
        return true;
    }
    if (isset($classParent[$class])) {
        return answersAnything($classParent[$class], $classHasCall, $classParent, $seen);
    }

    return false;
}

// Classes defined outside this project: their methods are not ours to
// check, and guessing produces noise.
$known = array_keys($classMethods);

// ------------------------------------------------------------ the calls

$problems = [];
$checked = 0;

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $rel = str_replace([$root . DIRECTORY_SEPARATOR, '\\'], ['', '/'], $file);
    $here = $fileClass[$file] ?? null;

    // Foo::bar(...)
    if (preg_match_all('/(?<![\$>:\w])([A-Z][A-Za-z0-9_]*)::([a-zA-Z_][A-Za-z0-9_]*)\s*\(/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $class = $hit[1][0];
            $method = strtolower($hit[2][0]);
            if (!in_array($class, $known, true) || $method === 'class') {
                continue;
            }
            $checked++;
            $seen = [];
            if (answersAnything($class, $classHasCall, $classParent, $seen)) {
                continue;
            }
            $seen = [];
            if (!in_array($method, methodsOf($class, $classMethods, $classParent, $seen), true)) {
                $problems[] = [$rel, substr_count(substr($src, 0, (int) $hit[0][1]), "\n") + 1,
                               $class . '::' . $hit[2][0] . '()'];
            }
        }
    }

    // $this->bar(...)
    if ($here !== null && preg_match_all('/\$this->([a-zA-Z_][A-Za-z0-9_]*)\s*\(/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        $seen = [];
        $have = methodsOf($here, $classMethods, $classParent, $seen);
        $seen = [];
        $loose = answersAnything($here, $classHasCall, $classParent, $seen)
            || (isset($classParent[$here]) && !in_array($classParent[$here], $known, true));

        if (!$loose) {
            foreach ($m as $hit) {
                $method = strtolower($hit[1][0]);
                $checked++;
                if (!in_array($method, $have, true)) {
                    $problems[] = [$rel, substr_count(substr($src, 0, (int) $hit[0][1]), "\n") + 1,
                                   '$this->' . $hit[1][0] . '()'];
                }
            }
        }
    }

    // Plain function calls, read from tokens rather than matched in
    // the text. A regex here found AVG( inside a SQL string and
    // Address( inside a sentence, and buried the real findings under
    // two hundred of those. The tokenizer hands back a whole string
    // as one token, so none of that is a call.
    $tokens = token_get_all($src);
    $count = count($tokens);

    $skipAfter = [
        T_NEW, T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CLASS,
        T_INTERFACE, T_TRAIT, T_EXTENDS, T_IMPLEMENTS, T_CONST, T_GOTO,
    ];
    if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
        $skipAfter[] = T_NULLSAFE_OBJECT_OPERATOR;
    }
    if (defined('T_ATTRIBUTE')) {
        $skipAfter[] = T_ATTRIBUTE;
    }

    $constructs = [
        'if', 'elseif', 'else', 'for', 'foreach', 'while', 'switch', 'match', 'catch', 'fn',
        'function', 'return', 'echo', 'print', 'array', 'list', 'isset', 'unset', 'empty',
        'require', 'require_once', 'include', 'include_once', 'new', 'clone', 'exit', 'die',
        'and', 'or', 'xor', 'use', 'static', 'declare', 'yield', 'throw', 'do', 'try',
        'self', 'parent', 'class', 'int', 'float', 'string', 'bool', 'object', 'void',
    ];

    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || $t[0] !== T_STRING) {
            continue;
        }

        // The next thing that matters must be an opening bracket.
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if (!isset($tokens[$j]) || $tokens[$j] !== '(') {
            continue;
        }

        // The thing before must not make this a declaration, a method
        // or a class name.
        $k = $i - 1;
        while ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $k--;
        }
        if ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], $skipAfter, true)) {
            continue;
        }
        if ($k >= 0 && (is_array($tokens[$k]) ? $tokens[$k][0] === T_STRING : false)) {
            continue;   // "new Foo (" with a space, and the like
        }

        $name = strtolower($t[1]);
        if (isset($internal[$name]) || isset($functions[$name]) || in_array($name, $constructs, true)) {
            continue;
        }
        // A name this project defines as a class is being instantiated
        // or referenced, not called.
        if (in_array($t[1], $known, true)) {
            continue;
        }

        $checked++;
        $problems[] = [$rel, $t[2], $t[1] . '()'];
    }
}

echo "Calls that do not resolve to anything\n";
echo str_repeat('=', 68), "\n\n";

if ($problems === []) {
    printf("  OK  %d calls checked across %d files, every one resolves.\n", $checked, count($files));
    exit(0);
}

// Group, so one missing helper used in ten places reads as one fault.
$grouped = [];
foreach ($problems as [$file, $line, $call]) {
    $grouped[$call][] = $file . ':' . $line;
}
ksort($grouped);

foreach ($grouped as $call => $where) {
    printf("  %-44s %d place%s\n", $call, count($where), count($where) === 1 ? '' : 's');
    foreach (array_slice($where, 0, $verbose ? 50 : 3) as $w) {
        printf("      %s\n", $w);
    }
    if (!$verbose && count($where) > 3) {
        printf("      ... and %d more\n", count($where) - 3);
    }
}

printf(
    "\n%d call%s resolve to nothing. Each is a blank 500 the moment that line runs.\n",
    count($problems),
    count($problems) === 1 ? '' : 's'
);

exit(1);
