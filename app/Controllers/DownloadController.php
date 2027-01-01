<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;

/**
 * Public "Downloads" page (past papers, notes and other documents the
 * teacher or super admin has shared), plus the manage screen behind it.
 *
 * Files are not stored on this server: each row is just a title and an
 * external link (typically a Google Drive share link), kept deliberately
 * light in the same spirit as SiteAdService.
 */
class DownloadController extends BaseController
{
    /** Public: the Downloads nav tab, open to anyone -- same audience as the rest of the public site. */
    public function index(): void
    {
        $service = new \App\Services\DownloadService($this->db);
        $this->view('public/downloads', [
            'pageTitle'       => t('Downloads') . ' | ' . t('Science classes'),
            'metaDescription' => 'Past papers, notes and other files shared by the teacher.',
            'activePage'      => 'downloads',
            'folders'         => $service->activeGrouped(),
        ], 'layouts/public');
    }

    /** Manage screen: the super admin, or the teacher who records the uploads. */
    public function manage(): void
    {
        $this->guard();
        $service = new \App\Services\DownloadService($this->db);
        $this->view('downloads/manage', [
            'pageTitle'  => 'Downloads',
            'activePage' => 'downloads',
            'items'      => $service->all(),
            'categories' => $service->categories(),
        ]);
    }

    /**
     * Add downloads: one link, or any number of uploaded files.
     *
     * The client's ask was "let me put up a lot of files at once", so
     * a whole folder's worth can be chosen in one go. Each file
     * becomes its own item, titled from its own name, in the folder
     * typed above them. One bad file among twenty does not throw the
     * other nineteen away -- each is tried on its own and the ones
     * that failed are named.
     */
    public function store(): void
    {
        $this->guard();
        verifyCsrfToken();

        $service = new \App\Services\DownloadService($this->db);
        $userId = (int) session_get('user_id');

        $shared = [
            'category'   => $_POST['category'] ?? '',
            'is_active'  => $_POST['is_active'] ?? '',
            'sort_order' => $_POST['sort_order'] ?? 0,
        ];

        $files = $this->uploadedFiles();

        if ($files !== []) {
            $added = 0;
            $problems = [];
            foreach ($files as $i => $file) {
                try {
                    // One file keeps the title the office typed; with
                    // several, each takes its own file name, because
                    // twenty items all called the same thing is not a
                    // folder anyone can read.
                    $in = $shared;
                    if (count($files) === 1) {
                        $in['title'] = $_POST['title'] ?? '';
                    }
                    $in['sort_order'] = (int) $shared['sort_order'] + $i;

                    $id = $service->createFromUpload($file, $in, $userId);
                    $this->logAudit('create_download', 'site_download', $id);
                    $added++;
                } catch (\InvalidArgumentException $e) {
                    $problems[] = $e->getMessage();
                } catch (\Throwable $e) {
                    error_log('Download upload error: ' . $e->getMessage());
                    $problems[] = $e instanceof \PDOException && in_array((string) $e->getCode(), ['42S02', '42S22'], true)
                        ? t('The site was updated but its database was not. Open Settings, System check, and press "Update the database". Then try again.')
                        : t('{name} could not be added.', ['name' => (string) ($file['name'] ?? '?')]);
                }
            }

            if ($added > 0) {
                $this->flash('success', $added === 1
                    ? t('One file added.')
                    : t('{n} files added.', ['n' => $added]));
            }
            if ($problems !== []) {
                $this->flash('error', implode(' ', array_slice($problems, 0, 5)));
            }

            $this->redirect(BASE_URL . '/downloads/manage');
        }

        try {
            $id = $service->create([
                'title'      => $_POST['title'] ?? '',
                'category'   => $_POST['category'] ?? '',
                'drive_url'  => $_POST['drive_url'] ?? '',
                'is_active'  => $_POST['is_active'] ?? '',
                'sort_order' => $_POST['sort_order'] ?? 0,
            ], $userId);
            $this->logAudit('create_download', 'site_download', $id);
            $this->flash('success', t('Download added.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Download create error: ' . $e->getMessage());
            $this->flash('error', t('Could not add the download.'));
        }

        $this->redirect(BASE_URL . '/downloads/manage');
    }

    /**
     * POST /downloads/folder -- rename a folder, put it inside another one,
     * or take it away and keep what was in it.
     */
    public function folder(): void
    {
        $this->guard();
        verifyCsrfToken();

        $from = is_string($_POST['from'] ?? null) ? $_POST['from'] : '';
        $parent = is_string($_POST['parent'] ?? null) ? $_POST['parent'] : '';
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $takeAway = ($_POST['what'] ?? '') === 'take_away';

        try {
            if ($takeAway) {
                // What was in it goes to the folder it was in.
                $path = \App\Services\DownloadService::folderPath($from);
                $to = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
            } elseif ($name === '') {
                throw new \InvalidArgumentException('Give the folder a name.');
            } else {
                $to = $parent . '/' . $name;
            }
            $n = (new \App\Services\DownloadService($this->db))->moveFolder($from, $to);
            $this->logAudit('move_download_folder', 'site_download', 0);
            $this->flash('success', $takeAway
                ? t('The folder is gone. Its {n} items were kept.', ['n' => $n])
                : t('Folder saved. {n} items moved with it.', ['n' => $n]));
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', t($e->getMessage()));
        } catch (\Throwable $e) {
            error_log('Download folder error: ' . $e->getMessage());
            $this->flash('error', t('The folder could not be changed. Nothing was moved.'));
        }

        $this->redirect(BASE_URL . '/downloads/manage');
    }

    /**
     * The files that actually arrived, one entry each.
     *
     * PHP hands a multiple file input over as parallel arrays rather
     * than a list of files, and includes an empty slot when the
     * person chose nothing at all. Both are tidied up here so the
     * caller sees only real files.
     *
     * @return array<int, array{name: string, tmp_name: string, size: int, error: int}>
     */
    private function uploadedFiles(): array
    {
        $f = $_FILES['files'] ?? null;
        if ($f === null || !isset($f['name'])) {
            return [];
        }

        $names = is_array($f['name']) ? $f['name'] : [$f['name']];
        $out = [];
        foreach ($names as $i => $name) {
            $error = is_array($f['error']) ? (int) $f['error'][$i] : (int) $f['error'];
            if ($error === UPLOAD_ERR_NO_FILE || (string) $name === '') {
                continue;
            }
            $out[] = [
                'name'     => (string) $name,
                'tmp_name' => (string) (is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name']),
                'size'     => (int) (is_array($f['size']) ? $f['size'][$i] : $f['size']),
                'error'    => $error,
            ];
        }

        return $out;
    }

    /**
     * Hand over an uploaded file.
     *
     * By default it opens: a past paper should appear in the browser
     * so the student can read it and decide, and save it only if they
     * want it. Asking for ?download=1 sends it as an attachment
     * instead, which is what the save button beside it does.
     *
     * It is served through here rather than linked straight into the
     * uploads folder so that a file belonging to a deactivated item
     * stops being reachable the moment it is switched off, and so the
     * person gets the name they uploaded rather than dl_20261231_x.pdf.
     */
    public function file(string $id): void
    {
        $service = new \App\Services\DownloadService($this->db);
        $item = $service->find((int) $id);

        // Switched off, it is hidden from visitors -- but whoever looks
        // after the downloads still has to be able to open it, or there is
        // no way to check a file before showing it to everyone.
        $looksAfter = session_get('user_type') === 'user'
            && in_array(session_get('user_role'), ['super_admin', 'teacher'], true);

        if ($item === null || empty($item['file_path']) || ((int) $item['is_active'] !== 1 && !$looksAfter)) {
            http_response_code(404);
            echo t('That file is not available.');
            return;
        }

        $full = $this->safePath((string) $item['file_path']);
        if ($full === null) {
            http_response_code(404);
            echo t('That file is not available.');
            return;
        }

        $name = (string) ($item['original_name'] ?: basename($full));
        $mime = (string) ($item['mime'] ?: 'application/octet-stream');

        // Only ask the browser to keep it when the person asked. And
        // only a kind the browser can actually show is shown: a .docx
        // left inline just downloads anyway, with a worse name.
        $wantsSave = ($_GET['download'] ?? '') !== '';
        $canShow = in_array($mime, [
            'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'text/plain',
        ], true);
        $how = ($wantsSave || !$canShow) ? 'attachment' : 'inline';

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($full));
        header('Content-Disposition: ' . $how . '; filename="' . rawurlencode($name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=600');
        readfile($full);
    }

    /**
     * Everything in one folder, as a single zip.
     *
     * A parent who wants the whole of Grade 11 should not have to tap
     * twenty files one at a time. The folder is named by its category
     * path, and everything inside it -- its sub-folders included --
     * goes in, keeping the folder names inside the zip so the files
     * arrive sorted rather than as a heap.
     *
     * Links cannot be put in a zip, so the ones in the folder are
     * written into a small text file alongside instead of being lost
     * without a word.
     */
    public function folderZip(): void
    {
        $path = trim((string) ($_GET['path'] ?? ''));
        if ($path === '' || mb_strlen($path) > 255) {
            http_response_code(404);
            echo t('That folder is not available.');
            return;
        }

        // The folder itself and everything nested under it.
        $stmt = $this->db->prepare(
            "SELECT * FROM site_downloads
              WHERE is_active = 1 AND (category = :exact OR category LIKE :under)
              ORDER BY category ASC, sort_order ASC, id ASC"
        );
        $stmt->execute([':exact' => $path, ':under' => $path . '/%']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $files = array_values(array_filter($rows, static fn ($r) => !empty($r['file_path'])));
        $links = array_values(array_filter($rows, static fn ($r) => empty($r['file_path'])));

        if ($files === [] && $links === []) {
            http_response_code(404);
            echo t('That folder is empty.');
            return;
        }

        // Written to a temporary file first, so Content-Length can be
        // sent: a browser showing "unknown size" on a 60MB download is
        // a browser the parent gives up on.
        $tmp = tempnam(sys_get_temp_dir(), 'dlzip');
        $handle = $tmp !== false ? fopen($tmp, 'w+b') : false;
        if ($tmp === false || $handle === false) {
            http_response_code(500);
            echo t('The zip could not be made. Try the files one at a time.');
            return;
        }

        $zip = new \App\Services\ZipWriter($handle);
        $used = [];

        foreach ($files as $r) {
            $full = $this->safePath((string) $r['file_path']);
            if ($full === null) { continue; }

            // Keep the shape of the folders inside the zip, with the
            // folder the person asked for as the top level.
            $inner = trim(substr((string) $r['category'], strlen($path)), '/');
            $leaf = self::safeName((string) ($r['original_name'] ?: basename($full)));
            $entry = ($inner !== '' ? $inner . '/' : '') . $leaf;

            // Two papers with the same file name must not overwrite
            // each other inside the zip.
            $n = 1;
            $base = $entry;
            while (isset($used[strtolower($entry)])) {
                $dot = strrpos($base, '.');
                $n++;
                $entry = $dot === false
                    ? $base . ' (' . $n . ')'
                    : substr($base, 0, $dot) . ' (' . $n . ')' . substr($base, $dot);
            }
            $used[strtolower($entry)] = true;

            $zip->addFile($full, $entry);
        }

        if ($links !== []) {
            $text = t('These are kept somewhere else, so they are links rather than files:') . "\r\n\r\n";
            foreach ($links as $l) {
                $text .= $l['title'] . "\r\n" . $l['drive_url'] . "\r\n\r\n";
            }
            $zip->addFromString('links.txt', $text);
        }

        $added = $zip->count();
        $zip->close();
        fclose($handle);

        if ($added === 0) {
            @unlink($tmp);
            http_response_code(404);
            echo t('That folder is empty.');
            return;
        }

        $name = self::safeName(str_replace('/', ' - ', $path)) . '.zip';

        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($tmp));
        header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0');
        readfile($tmp);
        @unlink($tmp);
    }

    public function update(string $id): void
    {
        $this->guard();
        verifyCsrfToken();

        $service = new \App\Services\DownloadService($this->db);

        try {
            $service->update((int) $id, [
                'title'      => $_POST['title'] ?? '',
                'category'   => $_POST['category'] ?? '',
                'drive_url'  => $_POST['drive_url'] ?? '',
                'is_active'  => $_POST['is_active'] ?? '',
                'sort_order' => $_POST['sort_order'] ?? 0,
            ]);
            $this->logAudit('update_download', 'site_download', (int) $id);
            $this->flash('success', t('Download updated.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Download update error: ' . $e->getMessage());
            $this->flash('error', t('Could not update the download.'));
        }

        $this->redirect(BASE_URL . '/downloads/manage');
    }

    public function toggle(string $id): void
    {
        $this->guard();
        verifyCsrfToken();

        (new \App\Services\DownloadService($this->db))->toggle((int) $id);
        $this->logAudit('toggle_download', 'site_download', (int) $id);
        $this->redirect(BASE_URL . '/downloads/manage');
    }

    public function delete(string $id): void
    {
        $this->guard();
        verifyCsrfToken();

        (new \App\Services\DownloadService($this->db))->delete((int) $id);
        $this->logAudit('delete_download', 'site_download', (int) $id);
        $this->flash('success', t('Download deleted.'));
        $this->redirect(BASE_URL . '/downloads/manage');
    }

    /** Only the super admin, or a teacher recording their own uploads. */
    private function guard(): void
    {
        AuthMiddleware::requireAuth();
        $role = (string) session_get('user_role');
        if (!in_array($role, [AuthMiddleware::ROLE_SUPER_ADMIN, AuthMiddleware::ROLE_TEACHER], true)) {
            $this->flash('error', t('You do not have permission to access this page.'));
            $this->redirect(BASE_URL . '/dashboard');
        }
    }

    private function logAudit(string $action, string $entityType, int $entityId): void
    {
        try {
            $user = $this->getCurrentUser();
            (new \AuditLog())->log(
                (int) ($user['id'] ?? 0),
                'user',
                $user['role'] ?? 'unknown',
                $action,
                $entityType,
                $entityId,
                []
            );
        } catch (\Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }

    /**
     * The real path of a stored file, or null if it is not one.
     *
     * A row whose path had been tampered with to climb out of the
     * uploads folder would otherwise hand over anything on the disk.
     */
    private function safePath(string $stored): ?string
    {
        $root = realpath(dirname(__DIR__, 2) . '/public/uploads/downloads');
        $full = realpath(dirname(__DIR__, 2) . '/public' . $stored);

        if ($root === false || $full === false || !str_starts_with($full, $root) || !is_file($full)) {
            return null;
        }

        return $full;
    }

    /** A name safe to write into a zip and onto someone's disk. */
    private static function safeName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\/\\\\:*?"<>|]+/u', ' ', $name) ?? $name;
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        return $name !== '' ? mb_substr($name, 0, 120) : 'file';
    }
}
