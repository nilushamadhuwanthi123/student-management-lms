<?php

declare(strict_types=1);

/**
 * CSRF Token Management
 *
 * Uses a per-session token with time-based expiry (not single-use),
 * so multi-tab usage works correctly.
 */

/** Token lifetime in seconds (default: 1 hour). */
define('CSRF_TOKEN_TTL', (int) env('CSRF_TOKEN_LIFETIME', '3600'));

/**
 * Generate a CSRF token and store it in the session with a timestamp.
 */
function generateCsrfToken(): string
{
    $token = bin2hex(random_bytes(32));
    $_SESSION['_csrf_token'] = $token;
    $_SESSION['_csrf_token_time'] = time();
    return $token;
}

/**
 * Get the current CSRF token, generating one if it doesn't exist or has expired.
 */
function getCsrfToken(): string
{
    $token = $_SESSION['_csrf_token'] ?? null;
    $tokenTime = $_SESSION['_csrf_token_time'] ?? 0;

    // Regenerate if missing or expired
    if ($token === null || (time() - $tokenTime) > CSRF_TOKEN_TTL) {
        return generateCsrfToken();
    }

    return $token;
}

/**
 * Validate a CSRF token from a POST request.
 */
function validateCsrfToken(?string $token): bool
{
    if ($token === null || empty($_SESSION['_csrf_token'])) {
        return false;
    }

    $tokenTime = $_SESSION['_csrf_token_time'] ?? 0;

    // Check if token has expired
    if ((time() - $tokenTime) > CSRF_TOKEN_TTL) {
        // Regenerate for next request
        generateCsrfToken();
        return false;
    }

    return hash_equals($_SESSION['_csrf_token'], $token);
}

/**
 * The page a refused form should go back to, or null if it is not safe.
 *
 * Only a same-host address is accepted. The Referer header is supplied
 * by the client, so trusting it as-is would turn this into an open
 * redirect: a forged form on another site could bounce someone off
 * this one to anywhere it liked.
 */
function csrfSafeReturnUrl(string $referer): ?string
{
    if ($referer === '') {
        return null;
    }

    $parts = parse_url($referer);
    $host = $parts['host'] ?? null;

    if ($host === null || !isset($_SERVER['HTTP_HOST'])) {
        return null;
    }

    $refererHost = strtolower($host . (isset($parts['port']) ? ':' . $parts['port'] : ''));

    if ($refererHost !== strtolower($_SERVER['HTTP_HOST'])) {
        return null;
    }

    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/**
 * Validate the CSRF token from the current POST request.
 * A stale browser form is sent back to a fresh copy of its page;
 * anything else that fails is refused with 403.
 */
function verifyCsrfToken(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // An upload bigger than post_max_size makes PHP throw the whole
        // request body away -- every field, the CSRF token included. The
        // token check then fails and blames a stale page, which sends the
        // person back to try the same too-large file again, forever. This
        // is that case, and it is worth naming: the form said 35MB and
        // the server allowed less.
        // Only a form body counts. A JSON or raw body leaves $_POST
        // empty too, and the scan terminal posts JSON -- treating that
        // as a failed upload would break it.
        $__ctype = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        $__isForm = str_contains($__ctype, 'multipart/form-data')
                 || str_contains($__ctype, 'application/x-www-form-urlencoded');

        if ($__isForm && empty($_POST) && empty($_FILES)
            && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
            && function_exists('session_flash')) {
            $sent = (int) $_SERVER['CONTENT_LENGTH'];
            $limit = upload_size_limit();
            session_flash('error', sprintf(
                'That file is too large to upload here. It is about %s, and this server accepts %s at most. Compress it or trim it, then try again.',
                format_bytes($sent),
                format_bytes($limit)
            ));
            // Without a Referer the form's own address is still the
            // right place to land: it is the page the person was on.
            $back = csrfSafeReturnUrl($_SERVER['HTTP_REFERER'] ?? '')
                 ?? ($_SERVER['REQUEST_URI'] ?? '/');
            header('Location: ' . $back, true, 303);
            exit;
        }

        $token = $_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;

        if (!validateCsrfToken($token)) {
            // An expired token on an ordinary form is nearly always a page
            // left open too long: the login page opened in a tab this
            // morning and submitted this evening. A bare 403 with no way
            // back strands the user, and pressing Back re-serves the same
            // stale form, so it fails again however many times they try.
            //
            // So a browser form is sent back to a fresh copy of the page it
            // came from, with the reason, and simply works on the next
            // submit. The protection is unchanged -- nothing in the stale
            // POST is acted on. Script calls (fetch with the header, or
            // asking for JSON) still get the 403, since a redirect would
            // be meaningless to them.
            $isScript = isset($_SERVER['HTTP_X_CSRF_TOKEN'])
                || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
                || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

            $back = csrfSafeReturnUrl($_SERVER['HTTP_REFERER'] ?? '');

            if (!$isScript && $back !== null && function_exists('session_flash')) {
                session_flash('error', 'That page had been open for a while, so it has been refreshed. Please try again.');
                header('Location: ' . $back, true, 303);
                exit;
            }

            http_response_code(403);
            exit('Invalid or expired CSRF token. Please refresh the page and try again.');
        }

        refuseFilesTheServerDropped();
    }
}


/**
 * The largest upload this server will actually accept.
 *
 * Three numbers decide it and the smallest wins: upload_max_filesize,
 * post_max_size (which must hold the file plus every other field), and
 * whatever the application itself allows. A form that promises more
 * than this produces an upload that fails with no useful message.
 */
function upload_size_limit(): int
{
    $toBytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '' || $v === '-1' || $v === '0') {
            return PHP_INT_MAX;   // unlimited
        }
        $unit = strtolower(substr($v, -1));
        $n = (int) $v;

        return match ($unit) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    };

    return min(
        $toBytes((string) ini_get('upload_max_filesize')),
        $toBytes((string) ini_get('post_max_size'))
    );
}

/** A size a person can read: 35MB, not 36700160. */
function format_bytes(int $bytes): string
{
    if ($bytes >= 1024 * 1024 * 1024) {
        return round($bytes / (1024 * 1024 * 1024), 1) . 'GB';
    }
    if ($bytes >= 1024 * 1024) {
        return round($bytes / (1024 * 1024)) . 'MB';
    }

    return max(1, (int) round($bytes / 1024)) . 'KB';
}

/**
 * Return a hidden input field with the CSRF token.
 */
function csrfField(): string
{
    $token = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="_csrf_token" value="' . $token . '">';
}

/**
 * Return a meta tag with the CSRF token (for AJAX requests).
 */
function csrfMeta(): string
{
    $token = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<meta name="csrf-token" content="' . $token . '">';
}

/**
 * A file over upload_max_filesize is dropped by PHP while the rest of the
 * form arrives. Most forms here treat the picture as optional, so they
 * saved the words, said "updated" and never mentioned that the picture was
 * gone. Said here, once, for every form, before anything is saved.
 *
 * The downloads page takes many files at once and names the one that was
 * too large itself, so the others are not turned away with it.
 */
function refuseFilesTheServerDropped(): void
{
    foreach ($_FILES as $field => $file) {
        if ($field === 'files' || !function_exists('session_flash')) {
            continue;
        }
        foreach ((array) ($file['error'] ?? []) as $i => $error) {
            if ((int) $error !== UPLOAD_ERR_INI_SIZE) {
                continue;
            }
            $name = (string) (is_array($file['name']) ? ($file['name'][$i] ?? '') : $file['name']);
            session_flash('error', t('{name} is larger than this server accepts ({limit}). Nothing was saved. Make the file smaller and try again.', [
                'name'  => $name,
                'limit' => format_bytes(upload_size_limit()),
            ]));
            $back = csrfSafeReturnUrl($_SERVER['HTTP_REFERER'] ?? '') ?? ($_SERVER['REQUEST_URI'] ?? '/');
            header('Location: ' . $back, true, 303);
            exit;
        }
    }
}
