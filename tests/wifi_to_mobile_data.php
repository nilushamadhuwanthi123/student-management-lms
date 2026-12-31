<?php

declare(strict_types=1);

/**
 * A phone that moves from Wi-Fi to mobile data stays signed in.
 *
 * Every session was tied to the network address it began on. A phone gets
 * a new one whenever it changes network, so a student was signed out in the
 * middle of a timed quiz, "for security reasons". Students and parents are
 * now tied to their browser only. Office accounts keep both, because one of
 * those opens every family's details.
 *
 * Two addresses of this same computer (127.0.0.1 and 127.0.0.2) stand in
 * for the two networks. Signs in by forging a session; changes no record.
 *
 * Run:  php tests/wifi_to_mobile_data.php
 */

require __DIR__ . '/_crawl_boot.php';

$db = crawl_db();
$BASE = preg_replace('#//localhost#', '//127.0.0.1', crawl_base_url());
$pass = 0;
$fail = 0;
$ok = static function (string $what, bool $good, string $detail = '') use (&$pass, &$fail): void {
    if ($good) { $pass++; } else { $fail++; }
    printf("  %s  %s%s\n", $good ? 'ok    ' : 'FAILED', $what, $good || $detail === '' ? '' : '   -- ' . $detail);
};

const PHONE = 'QA phone';
$dir = rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR;
$made = [];

$session = static function (string $type, array $u, string $print) use ($dir, &$made): string {
    $sid = 'wm' . bin2hex(random_bytes(9));
    $enc = '';
    foreach ([
        'user_id' => (int) $u['id'], 'user_name' => $u['name'], 'user_role' => $u['role'], 'user_status' => 'active',
        'user_type' => $type, 'credential_version' => (int) $u['cv'], 'last_activity' => time(), 'lang' => 'en',
        'session_fingerprint' => $print,
    ] as $k => $v) { $enc .= $k . '|' . serialize($v); }
    file_put_contents($dir . 'sess_' . $sid, $enc);
    $made[] = $sid;

    return $sid;
};
/** Is the page given, coming from this address with this browser? */
$stays = static function (string $path, string $sid, string $from, string $agent = PHONE) use ($BASE): bool {
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_INTERFACE => $from,
        CURLOPT_USERAGENT => $agent, CURLOPT_COOKIE => 'STUDENT_MGMT_SESSID=' . $sid . '; lms_lang=en',
    ]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $code === 200 || ($code === 302 && preg_match('#^Location: .*/login\s*$#mi', $raw) !== 1);
};

echo "A phone that changes network\n" . str_repeat('=', 60) . "\n";

$who = [
    'student' => ['/my/home', "SELECT id, full_name name, 'student' role, COALESCE(credential_version,1) cv FROM students WHERE status = 'active' ORDER BY id LIMIT 1"],
    'parent'  => ['/family', "SELECT id, parent_name name, 'parent' role, COALESCE(credential_version,1) cv FROM parents WHERE status = 'active' ORDER BY id LIMIT 1"],
    'user'    => ['/dashboard', "SELECT id, full_name name, role, COALESCE(credential_version,1) cv FROM users WHERE status = 'active' AND role = 'super_admin' ORDER BY id LIMIT 1"],
];
$old = hash('sha256', '127.0.0.1' . PHONE);

try {
    foreach (['student', 'parent'] as $type) {
        $u = $db->query($who[$type][1])->fetch(PDO::FETCH_ASSOC);
        if ($u === false) { echo "  (no active {$type} here to try)\n"; continue; }
        $sid = $session($type, $u, hash('sha256', 'device|' . PHONE));
        $ok("{$type}: signed in on Wi-Fi", $stays($who[$type][0], $sid, '127.0.0.1'));
        $ok("{$type}: still signed in on mobile data", $stays($who[$type][0], $sid, '127.0.0.2'));
        $ok("{$type}: a different browser with the same session is refused", !$stays($who[$type][0], $sid, '127.0.0.1', 'Somebody else'));

        $sid = $session($type, $u, $old);
        $ok("{$type}: signed in before this change, not signed out by it", $stays($who[$type][0], $sid, '127.0.0.1'));
        $ok("{$type}: and free to move after that", $stays($who[$type][0], $sid, '127.0.0.2'));
    }

    $u = $db->query($who['user'][1])->fetch(PDO::FETCH_ASSOC);
    $sid = $session('user', $u, $old);
    $ok('office: works where it signed in', $stays('/dashboard', $sid, '127.0.0.1'));
    $ok('office: the same session from another address is still refused', !$stays('/dashboard', $sid, '127.0.0.2'));
} finally {
    foreach ($made as $sid) { @unlink($dir . 'sess_' . $sid); }
}

printf("\n  %d checks, %d wrong\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
