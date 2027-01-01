<?php

declare(strict_types=1);

/**
 * Main Entry Point / Front Controller
 */

// Define base path
define('BASE_PATH', dirname(__DIR__));

// Base URL for subfolder deployment (e.g. /student-management-lms)
$_baseUrl = '';
if (file_exists(BASE_PATH . '/.env')) {
    $_envLines = file(BASE_PATH . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($_envLines as $_el) {
        if (str_starts_with(trim($_el), 'APP_URL=')) {
            $_baseUrl = trim(explode('=', $_el, 2)[1], " \t\n\r\0\x0B\"'");
        }
    }
}
$_parsedPath = $_baseUrl ? (parse_url($_baseUrl, PHP_URL_PATH) ?: '') : '';
define('BASE_URL', rtrim($_parsedPath, '/'));

// ──────────────────────────────────────────────────────────
// Autoloader for app/ classes and global models
// ──────────────────────────────────────────────────────────
spl_autoload_register(function (string $class): void {
    $class = ltrim($class, '\\');

    // Namespaced classes: App\Controllers\Foo => app/Controllers/Foo.php
    if (str_starts_with($class, 'App\\')) {
        $relativePath = str_replace('\\', '/', substr($class, 4));
        $filePath = BASE_PATH . '/app/' . $relativePath . '.php';
        if (file_exists($filePath)) {
            require_once $filePath;
            return;
        }
    }

    // Support global models in app/Models/
    $modelFile = BASE_PATH . '/app/Models/' . $class . '.php';
    if (file_exists($modelFile)) {
        require_once $modelFile;
        return;
    }
});

// ──────────────────────────────────────────────────────────
// Query strings are plain values
// ──────────────────────────────────────────────────────────
// PHP turns ?date[]=x into an array, and trim() or strtotime() on an
// array is a fatal error: 34 pages answered 500 to it. Only the
// student report really takes a list (sections[]), so any other list
// is dropped and the page falls back to its default.
foreach ($_GET as $_qk => $_qv) {
    if (is_array($_qv) && $_qk !== 'sections') {
        unset($_GET[$_qk]);
    }
}
unset($_qk, $_qv);

// The same for a posted form: title[]=x sent to any form with a title
// answered 500. These are the fields that really are lists; anything else
// that arrives as one is treated as not filled in, so the form gives its
// ordinary "this is required" answer. tests/posted_lists_are_known.php
// fails if a form gains a list field that is not named here.
$_postLists = [
    'branches', 'classes', 'class_ids', 'features', 'fields', 'hide', 'icons',
    'icons_present', 'photo_captions', 'remove_images', 'schedule_days',
    'settings', 'widgets',
];
$_path = (string) ($_SERVER['REQUEST_URI'] ?? '');
foreach ($_POST as $_qk => $_qv) {
    if (!is_array($_qv) || in_array($_qk, $_postLists, true)) {
        continue;
    }
    // Two names are a list on one screen and a single value everywhere else.
    if (($_qk === 'status' && str_contains($_path, '/attendance/register'))
        || ($_qk === 'scholarship_type' && str_contains($_path, '/students'))) {
        continue;
    }
    unset($_POST[$_qk]);
}
unset($_qk, $_qv, $_path, $_postLists);

// ──────────────────────────────────────────────────────────
// Load configuration
// ──────────────────────────────────────────────────────────
require_once BASE_PATH . '/config/app.php';
require_once BASE_PATH . '/config/database.php';

// Create global PDO connection for controllers that use global $pdo
$pdo = Database::connect();

require_once BASE_PATH . '/config/session.php';
require_once BASE_PATH . '/config/csrf.php';
require_once BASE_PATH . '/config/lang.php';
// One map of which roles may open which page; views ask can() before
// drawing a control, so no role is shown a link its route refuses.
require_once BASE_PATH . '/config/permissions.php';
require_once BASE_PATH . '/config/security.php';

// ──────────────────────────────────────────────────────────
// Error handling
// ──────────────────────────────────────────────────────────
$appDebug = env('APP_DEBUG', 'false') === 'true';

if ($appDebug) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(0);
    ini_set('display_errors', '0');
}

set_exception_handler(function (Throwable $e) use ($appDebug): void {
    // Something typed that the database cannot hold: a name of 300 letters, a
    // date that is not one. That is the person's to put right, not a crash.
    if ($e instanceof PDOException && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !headers_sent()
        && in_array((int) ($e->errorInfo[1] ?? 0), [1264, 1265, 1292, 1366, 1406], true)) {
        error_log('Refused by the database: ' . $e->getMessage());
        session_flash('error', t('Something you typed is too long or not valid. Nothing was saved. Please check it and try again.'));
        header('Location: ' . (csrfSafeReturnUrl($_SERVER['HTTP_REFERER'] ?? '') ?? BASE_URL . '/'), true, 303);

        return;
    }

    http_response_code(500);

    if ($appDebug) {
        echo '<h1>Application Error</h1>';
        echo '<p><strong>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</strong></p>';
        echo '<pre>' . htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8') . '</pre>';
    } else {
        // The usual reason after a new version: a table or column that the
        // new code uses and the database does not have yet.
        $behind = $e instanceof PDOException && in_array((string) $e->getCode(), ['42S02', '42S22'], true);
        $boss = session_get('user_role') === 'super_admin';
        echo '<!DOCTYPE html><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<body style="font-family:system-ui,sans-serif;max-width:34rem;margin:15vh auto;padding:0 1rem;line-height:1.6;color:#1C2538">';
        echo '<h1 style="font-size:1.4rem">' . te($behind ? 'This page is being updated' : 'Something went wrong') . '</h1>';
        if ($behind && $boss) {
            echo '<p>' . te('The site was updated but its database was not. Some pages will not work until it is.') . '</p>'
                . '<p><a href="' . BASE_URL . '/settings/system">' . te('Put it right') . '</a></p>';
        } else {
            echo '<p>' . te('Please try again in a little while. The rest of the site is working.') . '</p>'
                . '<p><a href="' . BASE_URL . '/">' . te('Go to the home page') . '</a></p>';
        }
    }

    error_log($e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
});

// Uploaded files: brought back if this folder is a new one, and copied
// aside after an upload. See App\Services\UploadKeeper.
(new \App\Services\UploadKeeper())->arrive();
if ($_FILES !== [] || ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    register_shutdown_function(static function (): void {
        try {
            $had = false;
            foreach ($_FILES as $f) {
                $had = $had || array_filter((array) ($f['name'] ?? '')) !== [];
            }
            // Deleting is told to the copy as well, or it would keep the file.
            if ($had || str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/delete')) {
                if (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
                elseif (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
                (new \App\Services\UploadKeeper())->copyNew();
            }
        } catch (Throwable $e) {
            error_log('UploadKeeper: ' . $e->getMessage());
        }
    });
}

// Notices set for later, reminders, seminar alerts: done here when the
// server's own timer is not doing it. See App\Services\TimedJobs.
register_shutdown_function(static function (): void {
    try {
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        if (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
        elseif (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
        $_SESSION = [];
        ignore_user_abort(true);
        // tools/run-tests.ps1 puts this file here: a job that runs by itself
        // in the middle of a test would change what the test is counting.
        $testing = BASE_PATH . '/storage/testing.lock';
        if (is_file($testing) && filemtime($testing) > time() - 3600) { return; }
        (new \App\Services\TimedJobs())->runIfDue();
    } catch (Throwable $e) {
        error_log('TimedJobs: ' . $e->getMessage());
    }
});

// Always send an explicit UTF-8 charset with the response, so the
// browser never has to guess (or fall back to a different default)
// before it reaches the <meta charset="UTF-8"> tag in the HTML --
// without this, Sinhala text can render as mojibake in some browsers.
header('Content-Type: text/html; charset=UTF-8');

// Apply security headers
\App\Middleware\SecurityHeaders::apply();

// ──────────────────────────────────────────────────────────
// Load routes
// ──────────────────────────────────────────────────────────
$router = require BASE_PATH . '/routes/web.php';

// ──────────────────────────────────────────────────────────
// Parse request and dispatch
// ──────────────────────────────────────────────────────────
$requestMethod = $_SERVER['REQUEST_METHOD'];
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';

// Strip query string
if (($qPos = strpos($requestUri, '?')) !== false) {
    $requestUri = substr($requestUri, 0, $qPos);
}

// Strip base path for subfolder deployment so routes match /login not /student-management-lms/public/login
$basePath = BASE_URL . '/public';
$basePaths = [$basePath, BASE_URL ?: '/'];
foreach ($basePaths as $bp) {
    if ($bp !== '' && $bp !== '/' && str_starts_with($requestUri, $bp)) {
        $requestUri = substr($requestUri, strlen($bp));
        break;
    }
}
if ($requestUri === '' || $requestUri === false) {
    $requestUri = '/';
}

// Match the route
$match = $router->match($requestMethod, $requestUri);

if ($match === null) {
    // A photo that is not in the site's folder but is in the second copy.
    if ($requestMethod === 'GET' && str_starts_with($requestUri, '/uploads/')
        && (new \App\Services\UploadKeeper())->missed(rawurldecode($requestUri))) {
        header('Location: ' . BASE_URL . $requestUri, true, 302);
        exit;
    }
    http_response_code(404);

    if (file_exists(BASE_PATH . '/app/Views/errors/404.php')) {
        require BASE_PATH . '/app/Views/errors/404.php';
    } else {
        echo '<h1>404 - Page Not Found</h1>';
        echo '<p>The page you are looking for does not exist.</p>';
    }
    exit;
}

// ──────────────────────────────────────────────────────────
// Execute middleware
// ──────────────────────────────────────────────────────────
foreach ($match['middleware'] as $middleware) {
    match ($middleware) {
        'auth' => \App\Middleware\AuthMiddleware::requireAuth(),
        'guest' => \App\Middleware\AuthMiddleware::requireGuest(),
        'super_admin' => \App\Middleware\AuthMiddleware::requireSuperAdmin(),
        'admin' => \App\Middleware\AuthMiddleware::requireAdmin(),
        'coordinator' => \App\Middleware\AuthMiddleware::requireCoordinator(),
        'staff' => \App\Middleware\AuthMiddleware::requireStaff(),
        'teacher' => \App\Middleware\AuthMiddleware::requireTeacher(),
        'csrf' => verifyCsrfToken(),
        default => null,
    };
}

// ──────────────────────────────────────────────────────────
// Execute the handler
// ──────────────────────────────────────────────────────────
$handler = $match['handler'];
$params = $match['params'];

if (is_array($handler)) {
    [$controllerClass, $method] = $handler;

    if (!class_exists($controllerClass)) {
        throw new RuntimeException("Controller class {$controllerClass} not found.");
    }

    $controller = new $controllerClass();

    if (!method_exists($controller, $method)) {
        throw new RuntimeException("Method {$method} not found in {$controllerClass}.");
    }

    // Call controller method with route parameters
    call_user_func_array([$controller, $method], $params);
} elseif (is_callable($handler)) {
    call_user_func_array($handler, $params);
} else {
    throw new RuntimeException('Invalid route handler.');
}
