<?php

declare(strict_types=1);

/**
 * Does every POST route check the CSRF token?
 *
 * One route that forgets is enough: a page on another site can then
 * make a logged-in teacher's browser delete a class or mark a fee
 * paid, with nothing on screen to show it happened. Nothing catches
 * this -- the route works perfectly for the people using it, and a
 * crawl of the site never sees the hole.
 *
 * So this reads it out of the code instead of guessing: every POST
 * route in routes/web.php, the method it points at, and whether that
 * method (or a helper it calls in the same class) verifies the token.
 * Nothing is requested and nothing is written.
 *
 * Usage:  php tests/csrf_coverage.php
 */

$root = dirname(__DIR__);
$routes = (string) file_get_contents($root . '/routes/web.php');

preg_match_all(
    '/\$router->post\(\s*([\'"])(?<path>[^\'"]+)\1\s*,\s*\[\s*[\'"](?<class>[^\'"]+)[\'"]\s*,\s*[\'"](?<method>\w+)[\'"]/',
    $routes,
    $m,
    PREG_SET_ORDER
);

if ($m === []) {
    echo "No POST routes found -- the pattern no longer matches routes/web.php.\n";
    exit(2);
}

/**
 * Routes that deliberately do not verify a token, with the reason.
 * An exception stated in the open is a decision; an exception left
 * silent is a hole nobody remembers choosing.
 */
const ALLOWED = [
    // Ending a session is not a change worth protecting, and GET
    // /logout exists on purpose -- several controllers redirect a
    // broken login there, and a redirect is always a GET. Protecting
    // the POST while the GET stands would protect nothing.
    'POST /logout' => 'GET /logout exists by design; controllers redirect to it',
];

/** Every method body of one class file, by name, including inherited ones. */
function methodBodies(string $file, string $root = '', int $depth = 0): array
{
    $src = (string) file_get_contents($file);
    $parts = preg_split(
        '/\n    (?:final\s+|abstract\s+)?(?:public|private|protected)(?:\s+static)?\s+function\s+(\w+)/',
        $src,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );

    $bodies = [];
    for ($i = 1; $i < count($parts); $i += 2) {
        $bodies[$parts[$i]] = $parts[$i + 1] ?? '';
    }

    // A controller often inherits the method the route names --
    // HomeController's contact form lives in PublicController -- so the
    // parent's methods count as this class's own.
    if ($root !== '' && $depth < 5 && preg_match('/\bclass\s+\w+\s+extends\s+([\w\\\\]+)/', $src, $ext) === 1) {
        $parentFile = $root . '/app/Controllers/' . basename(str_replace('\\', '/', $ext[1])) . '.php';
        if (is_file($parentFile)) {
            $bodies += methodBodies($parentFile, $root, $depth + 1);
        }
    }

    return $bodies;
}

/** Does this body verify the token, directly or through a helper of the same class? */
function verifies(string $name, array $bodies, int $depth = 0): bool
{
    $body = $bodies[$name] ?? '';
    if ($body === '') {
        return false;
    }
    if (str_contains($body, 'verifyCsrfToken(')) {
        return true;
    }
    if ($depth > 2) {
        return false;
    }
    preg_match_all('/\$this->(\w+)\s*\(/', $body, $calls);
    foreach (array_unique($calls[1]) as $called) {
        if ($called !== $name && verifies($called, $bodies, $depth + 1)) {
            return true;
        }
    }

    return false;
}

$missing = [];
$allowed = [];
$checked = 0;
$cache = [];

foreach ($m as $route) {
    $class = ltrim($route['class'], '\\');
    $file = $root . '/' . str_replace(['App\\', '\\'], ['app/', '/'], $class) . '.php';
    if (!is_file($file)) {
        $missing[] = $route['path'] . '  ->  ' . $class . ' (file not found)';
        continue;
    }
    $cache[$file] ??= methodBodies($file, $root);
    $bodies = $cache[$file];

    $checked++;
    if (verifies($route['method'], $bodies)) {
        continue;
    }
    if (isset(ALLOWED['POST ' . $route['path']])) {
        $allowed[] = sprintf('%-30s %s', $route['path'], ALLOWED['POST ' . $route['path']]);
        continue;
    }
    $missing[] = sprintf('%-52s %s::%s', $route['path'], $class, $route['method']);
}

printf("%d POST routes read from routes/web.php\n", $checked);

foreach ($allowed as $line) {
    echo '  allowed on purpose: ' . $line . "\n";
}
echo "\n";

if ($missing === []) {
    printf("Every POST route verifies the CSRF token%s. OK\n",
        $allowed === [] ? '' : ' but the ' . count($allowed) . ' named above');
    exit(0);
}

echo "THESE POST ROUTES DO NOT VERIFY THE CSRF TOKEN:\n";
foreach ($missing as $line) {
    echo '  ' . $line . "\n";
}
echo "\n" . count($missing) . " of {$checked} unprotected.\n";

exit(1);
