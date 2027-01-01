<?php

declare(strict_types=1);

/**
 * Registering a name that is already here asks first, and "Forgot password"
 * answers the same whether the ID exists or not.
 *
 * Reads only. Run:  php tests/same_name_and_reset_words.php
 */

$root = dirname(__DIR__);
$read = static fn (string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $f));
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good) use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s\n", $good ? 'ok    ' : 'FAILED', $what);
};

$c = $read('app/Controllers/StudentController.php');
$ask = strpos($c, "empty(\$_POST['same_name_ok'])");
$make = strpos($c, 'createWithGeneratedId($insertData)');
$ok('the question comes before anything is saved', $ask !== false && $make !== false && $ask < $make);
$between = substr($c, (int) $ask, 1200);
$ok('it only looks, it changes nothing', !preg_match('/INSERT|UPDATE|DELETE/', substr($between, 0, (int) strpos($between, 'student_id_display collision') ?: 1000)));
$ok('another branch is not told who it is', str_contains($between, 'allowsStudent'));
$ok('the form can still be sent for a different child', str_contains($read('app/Views/students/create.php'), 'name="same_name_ok"'));
$ok('the form keeps what was typed', str_contains($c, "session_get_flash('student_typed')"));

$e = $read('app/Controllers/EnrollmentController.php');
$e = substr($e, (int) strpos($e, 'public function approve('));
$asks = strpos($e, "empty(\$_POST['same_name_ok'])");
$ok('approving an enrolment request asks too, before anything is made', $asks !== false && $asks < (int) strpos($e, 'beginTransaction()'));
$ok('and its form has the box to tick', str_contains($read('app/Views/enrollment-requests/index.php'), 'name="same_name_ok"'));

// json_encode() writes double quotes. Straight into onsubmit="..." they end the
// attribute, the script is cut short and the button never does its job.
$cut = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views', FilesystemIterator::SKIP_DOTS)) as $view) {
    if (preg_match('/\son[a-z]+="[^"]*<\?= *json_encode\(/', (string) file_get_contents((string) $view))) {
        $cut[] = basename((string) $view);
    }
}
$ok('no button has its script cut short by a quote' . ($cut === [] ? '' : ' -- ' . implode(', ', $cut)), $cut === []);

$a = $read('app/Controllers/AccountController.php');
$from = (int) strpos($a, 'public function requestCode()');
$body = substr($a, $from, (int) strpos($a, 'private function sendCode(') - $from);
$ok('forgot password has one answer for every ID', substr_count($body, "flash('success'") === 1 && !str_contains($body, '{where}'));
$ok('and still sends the code', str_contains($body, '$this->sendCode($target)'));

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
