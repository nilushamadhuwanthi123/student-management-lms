<?php
/**
 * Links in the views that no route can answer.
 *
 * The ID-card page had a "Back to the class" button pointing at
 * /classes/12, which is not a route: a class is seen in the list or
 * opened for editing. Every click gave a 404. Nothing caught it,
 * because the page itself rendered perfectly.
 *
 * This reads every href and form action out of the views, turns the
 * PHP in them back into a route shape, and asks the router whether
 * anything would answer it.
 *
 *   php tests/links_go_somewhere.php [--verbose]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$verbose = in_array('--verbose', array_slice($argv, 1), true);

echo "Links in the views that no route can answer\n";
echo str_repeat('=', 68) . "\n\n";

/** Every route pattern the app declares, as a regex. */
$routesSrc = (string) file_get_contents($root . '/routes/web.php');
$patterns = [];
if (preg_match_all('/\$router->(get|post|put|delete|any)\(\s*[\'"]([^\'"]+)[\'"]/i',
                   $routesSrc, $m, PREG_SET_ORDER)) {
    foreach ($m as $hit) {
        $path = $hit[2];
        $re = preg_quote($path, '#');
        $re = preg_replace('/\\\\\{[a-zA-Z_][a-zA-Z0-9_]*\\\\\}/', '[^/]+', $re);
        $patterns[] = ['method' => strtoupper($hit[1]), 'path' => $path, 're' => '#^' . $re . '$#'];
    }
}
printf("  %d routes declared.\n", count($patterns));

/**
 * Turn a link written in a view into the shape a route would have.
 *
 * <?= BASE_URL ?>/classes/<?= (int) $c['id'] ?>/edit  ->  /classes/{x}/edit
 * Anything still containing PHP after that is too dynamic to judge,
 * and is skipped rather than guessed at.
 */
function routeShape(string $raw): ?string
{
    $s = $raw;
    $s = preg_replace('/<\?=\s*BASE_URL\s*\?>/', '', $s);
    // A PHP block that builds a query string -- "?grade=" . $g -- is not
    // part of the path. Routes never see it, so it goes before the rest
    // of the PHP is reduced to a parameter.
    $s = preg_replace('/<\?=(?:(?!\?>).)*[\'"][?&](?:(?!\?>).)*\?>/s', '', $s);
    $s = preg_replace('/<\?=.*?\?>/s', '{x}', $s);   // any other PHP is a parameter
    $s = preg_replace('/\?.*$/', '', $s);             // a literal query string
    $s = preg_replace('/#.*$/', '', $s);
    $s = trim($s);

    // Files Apache serves directly: a stylesheet, a script, a picture,
    // an upload. They are not routes and never were.
    if (preg_match('#^/(assets|uploads|storage|favicon)#', $s)
        || preg_match('#\.(css|js|png|jpe?g|gif|svg|ico|webp|woff2?|ttf|pdf|map)$#i', $s)) {
        return null;
    }

    if ($s === '' || $s[0] !== '/') {
        return null;   // external, mailto, tel, anchor-only
    }
    if (str_contains($s, '<?')) {
        return null;   // PHP we could not reduce
    }

    return rtrim($s, '/') === '' ? '/' : rtrim($s, '/');
}

$views = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views'));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $views[$f->getPathname()] = (string) file_get_contents($f->getPathname());
    }
}

$checked = 0;
$dead = [];
$seen = [];
foreach ($views as $path => $text) {
    $short = str_replace($root . DIRECTORY_SEPARATOR, '', $path);
    $hits = [];
    preg_match_all('/href="([^"]*)"/', $text, $m1);
    foreach ($m1[1] as $h) { $hits[] = ['GET', $h]; }
    preg_match_all('/action="([^"]*)"/', $text, $m2);
    foreach ($m2[1] as $h) {
        // A form with no method= is a GET form.
        $hits[] = ['POST', $h];
    }

    foreach ($hits as [$method, $raw]) {
        $shape = routeShape($raw);
        if ($shape === null) {
            continue;
        }
        $key = $method . ' ' . $shape;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $checked++;

        $found = false;
        foreach ($patterns as $r) {
            if (preg_match($r['re'], $shape)) {
                $found = true;   // any method answering it is enough:
                break;           // a GET form posts as GET, a link may be either
            }
        }
        if (!$found) {
            $dead[] = [$shape, $short, $raw];
        }
    }
}

printf("  %d distinct links and form actions reduced to a route shape.\n\n", $checked);

if ($dead === []) {
    echo "  OK  Every link in the views lands on a route.\n";
    echo "\n" . str_repeat('=', 68) . "\n";
    echo "0 dead links.\n";
    exit(0);
}

echo "  LINKS WITH NO ROUTE BEHIND THEM\n";
echo "  " . str_repeat('-', 64) . "\n";
foreach ($dead as [$shape, $where, $raw]) {
    printf("  %-40s %s\n", $shape, $where);
    if ($verbose) {
        printf("      written as: %s\n", $raw);
    }
}
echo "\n  Each of these gives a 404 when someone clicks it.\n";

echo "\n" . str_repeat('=', 68) . "\n";
printf("%d dead link(s).\n", count($dead));
exit(1);
