<?php

/**
 * Every timed job in one run: scheduled notices whose time has come,
 * calendar reminders (tests, quizzes, extra classes), any published seminar
 * not yet announced, and once a day who owes how much (see TimedJobs).
 *
 * Schedule this ONE script every ten minutes -- Windows Task Scheduler on
 * the office computer, or cron on a web host:
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\student-management-lms\bin\run_jobs.php
 *   0,10,20,30,40,50 * * * * php /path/to/site/bin/run_jobs.php
 *
 * Every job records what it has sent before telling anyone, so running it
 * twice, or late, never sends anything twice. One job failing does not
 * stop the others.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/config/app.php';
require_once BASE_PATH . '/config/database.php';
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'App\\')
        ? BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php'
        : BASE_PATH . '/app/Models/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
if (is_file(BASE_PATH . '/config/lang.php')) {
    require_once BASE_PATH . '/config/lang.php';
}

$failed = (new App\Services\TimedJobs())->runAll(true, static function (string $name, string $result, bool $bad): void {
    fwrite($bad ? STDERR : STDOUT, sprintf("[%s] %-9s %s\n", date('Y-m-d H:i:s'), $name, ($bad ? 'failed: ' : '') . $result));
});
exit($failed > 0 ? 1 : 0);
