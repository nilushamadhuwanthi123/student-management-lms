<?php

declare(strict_types=1);

/**
 * Catch a form field the save silently throws away.
 *
 * A model's $fillable is the list of columns it will write. A key
 * passed to create() or update() that is not on that list is dropped
 * without a word: the form takes the value, the page says saved, and
 * the column never changes. The branch's Google Maps link behaved
 * exactly like that -- the field was on the form, the help text
 * explained it, and nothing was ever stored.
 *
 * Usage:  php tests/model_fillable.php
 */

$root = dirname(__DIR__);

$fillable = [];
foreach (glob($root . '/app/Models/*.php') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    if (!preg_match('/\$fillable\s*=\s*\[(.*?)\]\s*;/s', $src, $m)) {
        continue;
    }
    preg_match_all("/'([a-zA-Z0-9_]+)'/", $m[1], $cols);
    $fillable[basename($file, '.php')] = $cols[1];
}

$problems = [];
$checked = 0;

foreach (glob($root . '/app/Controllers/*.php') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    $short = basename($file);

    $props = [];
    if (preg_match_all('/\$this->([a-zA-Z0-9_]+)\s*=\s*new\s+\\\\?([A-Za-z0-9_\\\\]+)\s*\(/', $src, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $props[$m[1]] = basename(str_replace('\\', '/', $m[2]));
        }
    }
    if ($props === []) {
        continue;
    }

    $pattern = '/\$this->([a-zA-Z0-9_]+)->(create|update)\s*\((?:[^,()]*,\s*)?\[(.*?)\n\s*\]\s*\)/s';
    if (!preg_match_all($pattern, $src, $calls, PREG_SET_ORDER)) {
        continue;
    }

    foreach ($calls as $call) {
        [$whole, $prop, $method, $body] = $call;
        $model = $props[$prop] ?? null;
        if ($model === null || !isset($fillable[$model])) {
            continue;
        }
        $checked++;

        preg_match_all("/'([a-zA-Z0-9_]+)'\s*=>/", $body, $keys);
        foreach (array_unique($keys[1]) as $key) {
            if (!in_array($key, $fillable[$model], true)) {
                $at = strpos($src, $whole);
                $line = substr_count(substr($src, 0, $at === false ? 0 : $at), "\n") + 1;
                $problems[] = [
                    'file'  => 'app/Controllers/' . $short,
                    'line'  => $line,
                    'model' => $model,
                    'key'   => $key,
                    'how'   => $method,
                ];
            }
        }
    }
}

echo "Form fields a model will not write\n";
echo str_repeat('=', 68), "\n\n";

if ($problems === []) {
    printf("  OK  %d save calls checked, every key is in its model's fillable list.\n", $checked);
    exit(0);
}

foreach ($problems as $p) {
    printf(
        "  %s:%d  passes '%s' to %s::%s(), which that model will not write\n",
        $p['file'],
        $p['line'],
        $p['key'],
        $p['model'],
        $p['how']
    );
}
printf("\n%d field%s dropped on save. Add them to the model's \$fillable.\n", count($problems), count($problems) === 1 ? '' : 's');

exit(1);
