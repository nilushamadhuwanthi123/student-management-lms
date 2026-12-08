<?php

declare(strict_types=1);

/**
 * Catch a controller calling a model method that was never written.
 *
 * PHP says nothing about this until the line runs. ClassController
 * guarded every class deletion with $this->classModel->getStudentCount(),
 * a method that did not exist anywhere -- so pressing Delete on a class
 * returned a blank 500 page, and the class stayed. Both the guard and
 * the delete failed at once, and nothing in the code looked wrong.
 *
 * Only paths a person rarely takes hide this long. Delete is one.
 * There may be others, so this looks at all of them at once: every
 * $this->someModel->method() in the controllers, checked against the
 * methods that model and its parents actually have.
 *
 * Usage:  php tests/model_methods.php
 */

$root = dirname(__DIR__);

/** Methods a class has, following `extends` up the chain. */
function methodsOf(string $class, array $sources, array $parents, array &$cache): array
{
    if (isset($cache[$class])) {
        return $cache[$class];
    }
    $cache[$class] = [];

    $own = [];
    if (isset($sources[$class])) {
        preg_match_all('/function\s+([a-zA-Z0-9_]+)\s*\(/', $sources[$class], $m);
        $own = array_map('strtolower', $m[1]);
    }

    $inherited = [];
    if (isset($parents[$class]) && $parents[$class] !== $class) {
        $inherited = methodsOf($parents[$class], $sources, $parents, $cache);
    }

    $cache[$class] = array_unique(array_merge($own, $inherited));

    return $cache[$class];
}

// Every class this project defines, with its parent and its source.
$sources = [];
$parents = [];
foreach (['app/Models', 'app/Services', 'app/Controllers'] as $dir) {
    foreach (glob($root . '/' . $dir . '/*.php') ?: [] as $file) {
        $src = (string) file_get_contents($file);
        if (!preg_match('/\bclass\s+([A-Za-z0-9_]+)(?:\s+extends\s+\\\\?([A-Za-z0-9_\\\\]+))?/', $src, $m)) {
            continue;
        }
        $name = $m[1];
        $sources[$name] = $src;
        if (isset($m[2])) {
            $parents[$name] = basename(str_replace('\\', '/', $m[2]));
        }
    }
}

$cache = [];
$problems = [];
$checked = 0;

foreach (glob($root . '/app/Controllers/*.php') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    $short = basename($file);

    // $this->x = new Y(...)  tells us what $this->x is.
    $props = [];
    if (preg_match_all('/\$this->([a-zA-Z0-9_]+)\s*=\s*new\s+\\\\?([A-Za-z0-9_\\\\]+)\s*\(/', $src, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $props[$m[1]] = basename(str_replace('\\', '/', $m[2]));
        }
    }
    if ($props === []) {
        continue;
    }

    if (!preg_match_all('/\$this->([a-zA-Z0-9_]+)->([a-zA-Z0-9_]+)\s*\(/', $src, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        continue;
    }

    foreach ($calls as $call) {
        $prop = $call[1][0];
        $method = $call[2][0];
        $offset = (int) $call[0][1];

        $class = $props[$prop] ?? null;
        if ($class === null || !isset($sources[$class])) {
            continue;   // not a class this project defines; PDO, for one
        }

        $checked++;
        $have = methodsOf($class, $sources, $parents, $cache);

        // A class with __call answers for anything.
        if (in_array('__call', $have, true)) {
            continue;
        }

        if (!in_array(strtolower($method), $have, true)) {
            $line = substr_count(substr($src, 0, $offset), "\n") + 1;
            $problems[] = [
                'file'   => 'app/Controllers/' . $short,
                'line'   => $line,
                'class'  => $class,
                'method' => $method,
            ];
        }
    }
}

echo "Methods the controllers call but the models do not have\n";
echo str_repeat('=', 68), "\n\n";

if ($problems === []) {
    printf("  OK  %d calls checked, every one lands on a method that exists.\n", $checked);
    exit(0);
}

foreach ($problems as $p) {
    printf("  %s:%d  calls %s::%s(), which does not exist\n", $p['file'], $p['line'], $p['class'], $p['method']);
}
printf(
    "\n%d call%s will be a blank 500 the moment someone takes that path.\n",
    count($problems),
    count($problems) === 1 ? '' : 's'
);

exit(1);
