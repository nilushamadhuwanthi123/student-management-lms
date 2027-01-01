<?php

/**
 * Apply database migrations that have not been applied yet.
 *
 *   php bin/migrate.php --status      list applied and pending files
 *   php bin/migrate.php --dry-run     show what would run, change nothing
 *   php bin/migrate.php               apply pending files in number order
 *   php bin/migrate.php --baseline=012
 *        For a database that already has 001-012 applied by hand (an existing
 *        install): record them as applied WITHOUT running them. Do this once.
 *
 * It looks at the database itself as well as at what was recorded, so a
 * database that was partly updated by hand is finished, not refused. See
 * App\Services\DatabaseUpdate. The same thing can be done without a command
 * line: log in as super admin and open Settings > System check.
 *
 * Take a backup first (docs/BACKUP_AND_RESTORE.md). MariaDB/MySQL commit
 * schema changes immediately, so a failed file cannot be rolled back
 * automatically: the run stops at the first error and records nothing for
 * that file, and the backup is the way back.
 */

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

$db = Database::connect();
$update = new App\Services\DatabaseUpdate($db);
echo 'Database: ' . env('DB_NAME', '?') . ' on ' . $db->query('SELECT VERSION()')->fetchColumn() . "\n";

$files = array_map('basename', glob(BASE_PATH . '/database/migrations/*.sql') ?: []);
sort($files, SORT_STRING);

if (($upTo = cli_option('baseline')) !== null) {
    if (!preg_match('/^\d{3}$/', $upTo)) {
        fwrite(STDERR, "--baseline needs a three-digit number, e.g. --baseline=012\n");
        exit(2);
    }
    foreach ($files as $name) {
        if (strcmp(substr($name, 0, 3), $upTo) <= 0) {
            $update->record($name);
            echo "  recorded as applied: $name\n";
        }
    }
    exit(0);
}

$plan = $update->plan();

if (cli_flag('status') || cli_flag('dry-run')) {
    $recorded = $update->recorded();
    foreach ($files as $name) {
        if (isset($recorded[$name])) {
            if (cli_flag('status')) {
                $same = $recorded[$name] === hash_file('sha256', BASE_PATH . '/database/migrations/' . $name);
                echo "  applied  $name" . ($same ? '' : '   (file changed since it was applied)') . "\n";
            }
        } else {
            echo ($plan[$name] ?? 'run') === 'run' ? "  PENDING  $name\n" : "  in place $name   (not recorded; will be)\n";
        }
    }
    echo count(array_keys($plan, 'run', true)) . " pending.\n";
    exit(0);
}

if ($plan === []) {
    echo "Nothing to apply.\n";
    exit(0);
}

$result = $update->apply(static function (string $line): void { echo $line . "\n"; });
if ($result['failed'] !== null) {
    fwrite(STDERR, "Stopped at {$result['failed']}. It was not recorded: fix the cause and run this again, or restore the backup.\n");
    exit(1);
}
echo "Done.\n";
exit(0);
