<?php

declare(strict_types=1);

/**
 * A file the server will refuse is turned away the moment it is picked, so
 * the form is not sent back empty, and a long list of photos is not cut.
 *
 * Reads only. Run:  php tests/photos_checked_when_picked.php
 */

$root = dirname(__DIR__);
$read = static fn (string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $f));
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};

$layout = $read('app/Views/layouts/admin.php');
$ok('every office page looks at a file when it is picked', str_contains($layout, "input.type !== 'file'"));
$ok('it knows how many files the server takes at once', str_contains($layout, "ini_get('max_file_uploads')"));
$ok('and how much in all', str_contains($layout, 'upload_size_limit()'));

// The limit the page states has to be the limit the code enforces.
foreach ([
    'app/Views/seminars/create.php'       => ['data-max-mb="3"', 'app/Controllers/SeminarController.php', '> 3 * 1024 * 1024'],
    'app/Views/settings/ads.php'          => ['data-max-mb="3"', 'app/Services/SiteAdService.php', '> 3 * 1024 * 1024'],
    'app/Views/institutes/edit.php'       => ['data-max-mb="3"', 'app/Models/Institute.php', '> 3 * 1024 * 1024'],
    'app/Views/institutes/create.php'     => ['data-max-video-mb="35"', 'app/Models/Institute.php', '> 35 * 1024 * 1024'],
    'app/Views/assignments/sit.php'       => ['data-max-mb="5"', 'app/Services/AttachmentService.php', 'MAX_BYTES = 5 * 1024 * 1024'],
    'app/Views/payments/slips-family.php' => ['data-max-mb="5"', 'app/Services/AttachmentService.php', 'MAX_BYTES = 5 * 1024 * 1024'],
    'app/Views/help/mine.php'             => ['data-max-mb="5"', 'app/Services/AttachmentService.php', 'MAX_BYTES = 5 * 1024 * 1024'],
    'app/Views/papers/create.php'         => ['data-max-mb="15"', 'app/Controllers/PastPaperController.php', 'MAX_BYTES = 15 * 1024 * 1024'],
    'app/Views/materials/create.php'      => ['data-max-mb="20"', 'app/Controllers/MaterialController.php', 'MAX_UPLOAD_BYTES = 20 * 1024 * 1024'],
    'app/Views/settings/site-content.php' => ['data-max-mb="3" data-max-video-mb="35"', 'app/Services/SiteContentService.php', '> 3 * 1024 * 1024'],
] as $view => [$says, $code, $does]) {
    $ok(basename(dirname($view)) . '/' . basename($view) . ' states the limit that is enforced', str_contains($read($view), $says) && str_contains($read($code), $does));
}
// The signed-in role is kept as 'user_role'. A page that asks for 'role' gets
// nothing, and hides its button from everybody: nobody could delete an album.
$wrong = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_contains((string) file_get_contents((string) $file), "session_get('role')")) {
        $wrong[] = basename((string) $file);
    }
}
$ok('no page asks for the role by the wrong name' . ($wrong === [] ? '' : ' -- ' . implode(', ', $wrong)), $wrong === []);
// A form sent back with an error comes back filled in, without its secrets.
$ok('what was typed is put back after an error', str_contains($layout, "var KEY = 'typed-form'") && str_contains($layout, 'kept.who === who'));
$ok('passwords, codes and files are not kept', str_contains($layout, 'hidden|password|file') && str_contains($layout, 'pass|secret|token|code|csrf'));
$classes = $read('app/Controllers/ClassController.php');
$ok('a class cannot end before it starts, new or edited', substr_count($classes, 'strtotime($endTime) <= strtotime($startTime)') === 2);
$enrol = $read('app/Controllers/EnrollmentController.php');
$store = substr($enrol, (int) strpos($enrol, 'public function store('), 5200);
$ok('the public enrolment form gives back what was typed', substr_count($store, '$this->backToForm();') === 3 && str_contains($read('app/Views/public/enroll.php'), 'enroll') && str_contains($enrol, "session_get_flash('enroll_typed')"));
$ok('and says at once that a slip is too large', str_contains($read('app/Views/public/enroll.php'), "getElementById('en-slip').addEventListener('change'"));
$manage = $read('app/Views/downloads/manage.php');
$ok('downloads: a folder is chosen, in every form, and sent in the same box', substr_count($manage, 'name="category" class="form-control"') === 3 && str_contains($manage, "querySelectorAll('input[name=\"category\"]')") && str_contains($manage, 'data-add-here'));
$ok('what is put on the calendar can be taken off again', str_contains($read('app/Views/calendar/index.php'), "/cancel\""));
$ok('editing a user says when the email is taken', str_contains($read('app/Controllers/UserController.php'), "\$taken ? 'This email address is already in use.'"));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
