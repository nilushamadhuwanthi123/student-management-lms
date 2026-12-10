<?php

/**
 * One night's backup: the whole database as SQL, plus everything anyone
 * has uploaded (storage/uploads and public/uploads), written into
 * storage/backups and nothing else touched.
 *
 * Schedule it once a day -- Windows Task Scheduler on the office
 * computer, or cron on the web host:
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\student-management-lms\bin\backup.php
 *   15 1 * * * php /path/to/site/bin/backup.php
 *
 * Old backups are thrown away after KEEP_DAYS so the disk never fills.
 * A backup that sits on the same disk as the site is only half a backup:
 * copy storage/backups somewhere else (Google Drive, a pen drive) as
 * well, or the fire that takes the computer takes the backup with it.
 *
 *   --keep=30   how many days of backups to hold (default 14)
 *   --quiet     say nothing unless something goes wrong
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/config/app.php';

$args  = $argv ?? [];
$quiet = in_array('--quiet', $args, true);
$keep  = 14;
foreach ($args as $a) {
    if (preg_match('/^--keep=(\d+)$/', (string) $a, $m)) {
        $keep = max(1, (int) $m[1]);
    }
}

$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo $line, PHP_EOL;
    }
};
$fail = static function (string $line): never {
    fwrite(STDERR, 'BACKUP FAILED: ' . $line . PHP_EOL);
    exit(1);
};

$dir = BASE_PATH . '/storage/backups';
if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
    $fail('cannot create ' . $dir);
}

// Keep the backups out of anyone's browser, on Apache and on nginx alike.
$guard = $dir . '/.htaccess';
if (!is_file($guard)) {
    @file_put_contents($guard, "Require all denied\n");
}

$stamp = date('Y-m-d_His');
$host  = (string) env('DB_HOST', '127.0.0.1');
$port  = (string) env('DB_PORT', '3306');
$name  = (string) env('DB_NAME', 'student_lms');
$user  = (string) env('DB_USER', 'root');
$pass  = (string) env('DB_PASS', '');

/* ---- 1. the database ------------------------------------------------ */

$dump = $dir . '/db_' . $name . '_' . $stamp . '.sql';

$candidates = [];
if ($found = trim((string) @shell_exec((DIRECTORY_SEPARATOR === '\\' ? 'where' : 'which') . ' mysqldump 2>&1'))) {
    foreach (preg_split('/\R/', $found) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && !str_contains(strtolower($line), 'not found') && !str_contains($line, 'INFO:')) {
            $candidates[] = $line;
        }
    }
}
$candidates[] = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
$candidates[] = '/usr/bin/mysqldump';
$candidates[] = '/usr/local/mysql/bin/mysqldump';

$mysqldump = null;
foreach ($candidates as $c) {
    if (@is_file($c) || $c === 'mysqldump') {
        $mysqldump = $c;
        break;
    }
}

if ($mysqldump === null) {
    $fail('mysqldump was not found. On XAMPP it lives in C:\\xampp\\mysql\\bin.');
}

// The password goes in a throwaway options file, never on the command
// line, where every other user of the machine can read it in the process
// list.
$cnf = tempnam(sys_get_temp_dir(), 'bk');
if ($cnf === false) {
    $fail('cannot write a temporary options file');
}
@chmod($cnf, 0600);
file_put_contents($cnf, "[client]\nuser=\"$user\"\npassword=\"$pass\"\nhost=\"$host\"\nport=$port\n");

$cmd = escapeshellarg($mysqldump)
    . ' --defaults-extra-file=' . escapeshellarg($cnf)
    . ' --single-transaction --quick --routines --events --default-character-set=utf8mb4'
    . ' ' . escapeshellarg($name)
    . ' > ' . escapeshellarg($dump) . ' 2>&1';

$out  = [];
$code = 0;
exec($cmd, $out, $code);
@unlink($cnf);

if ($code !== 0 || !is_file($dump) || filesize($dump) < 1024) {
    $note = trim(implode(' ', $out));
    @unlink($dump);
    $fail('mysqldump exited ' . $code . ($note !== '' ? ' -- ' . $note : ''));
}
$say('database  ' . basename($dump) . '  ' . round(filesize($dump) / 1048576, 2) . ' MB');

/* ---- 2. what people have uploaded ---------------------------------- */

// Two trees, and both matter: storage/uploads holds the payment slips,
// homework and help attachments, public/uploads the pictures the site
// shows. Losing either one loses work nobody can type back in.
$trees = [];
foreach (['storage/uploads', 'public/uploads'] as $rel) {
    if (is_dir(BASE_PATH . '/' . $rel)) {
        $trees[$rel] = BASE_PATH . '/' . $rel;
    }
}

if ($trees !== [] && class_exists('ZipArchive')) {
    $zipPath = $dir . '/uploads_' . $stamp . '.zip';
    $zip     = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $n = 0;
        foreach ($trees as $rel => $tree) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                /** @var SplFileInfo $file */
                if ($file->isFile()) {
                    $inside = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($tree))), '/');
                    $zip->addFile($file->getPathname(), $rel . '/' . $inside);
                    $n++;
                }
            }
        }
        $zip->close();
        $say('uploads   ' . basename($zipPath) . '  ' . $n . ' files, ' . round((int) @filesize($zipPath) / 1048576, 2) . ' MB');
    } else {
        fwrite(STDERR, 'WARNING: could not write ' . $zipPath . PHP_EOL);
    }
} elseif ($trees !== []) {
    // No zip extension on this host. A plain copy is bigger but it is a
    // backup, and a backup that exists beats a tidy one that does not.
    $to = $dir . '/uploads_' . $stamp;
    $n  = 0;
    foreach ($trees as $rel => $tree) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            $inside = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($tree))), '/');
            $dest   = $to . '/' . $rel . '/' . $inside;
            if ($file->isDir()) {
                @mkdir($dest, 0775, true);
            } elseif ($file->isFile()) {
                @mkdir(dirname($dest), 0775, true);
                @copy($file->getPathname(), $dest) && $n++;
            }
        }
    }
    $say('uploads   ' . basename($to) . '/  ' . $n . ' files copied (no zip extension on this host)');
}

/* ---- 3. throw away what is older than --keep days ------------------ */

$cutoff  = time() - ($keep * 86400);
$removed = 0;
foreach (glob($dir . '/{db_,uploads_}*', GLOB_BRACE) ?: [] as $old) {
    if (filemtime($old) >= $cutoff) {
        continue;
    }
    if (is_file($old)) {
        @unlink($old) && $removed++;
    } elseif (is_dir($old)) {
        $inner = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($old, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($inner as $thing) {
            /** @var SplFileInfo $thing */
            $thing->isDir() ? @rmdir($thing->getPathname()) : @unlink($thing->getPathname());
        }
        @rmdir($old) && $removed++;
    }
}
if ($removed > 0) {
    $say('removed   ' . $removed . ' backup file(s) older than ' . $keep . ' days');
}

$say('Backup finished. Copy storage/backups off this computer too.');
exit(0);
