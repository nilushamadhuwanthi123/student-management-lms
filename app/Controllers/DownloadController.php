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
                    $problems[] = t('{name} could not be added.', ['name' => (string) ($file['name'] ?? '?')]);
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
     * It is served through here rather than linked straight into the
     * uploads folder so that a file belonging to a deactivated item
     * stops being reachable the moment it is switched off, and so the
     * person gets the name they uploaded rather than dl_20261231_x.pdf.
     */
    public function file(string $id): void
    {
        $service = new \App\Services\DownloadService($this->db);
        $item = $service->find((int) $id);

        if ($item === null || empty($item['file_path']) || (int) $item['is_active'] !== 1) {
            http_response_code(404);
            echo t('That file is not available.');
            return;
        }

        $root = realpath(dirname(__DIR__, 2) . '/public/uploads/downloads');
        $full = realpath(dirname(__DIR__, 2) . '/public' . $item['file_path']);

        if ($root === false || $full === false || !str_starts_with($full, $root) || !is_file($full)) {
            http_response_code(404);
            echo t('That file is not available.');
            return;
        }

        $name = (string) ($item['original_name'] ?: basename($full));

        header('Content-Type: ' . ($item['mime'] ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($full));
        header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=600');
        readfile($full);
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
}
