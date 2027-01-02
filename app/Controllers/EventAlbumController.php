<?php

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\BranchScope;
use App\Services\EventAlbumService;
use PDO;

/**
 * Photo albums of events that have already happened.
 *
 * The teacher who ran the session is the person with the photos, so
 * teachers manage albums as well as admins. Everything that writes
 * verifies the CSRF token and is logged, like every other write in the
 * system.
 */
class EventAlbumController extends BaseController
{
    private const MANAGERS = [
        AuthMiddleware::ROLE_SUPER_ADMIN,
        AuthMiddleware::ROLE_ADMIN,
        AuthMiddleware::ROLE_COORDINATOR,
        AuthMiddleware::ROLE_TEACHER,
    ];

    private EventAlbumService $albums;

    public function __construct()
    {
        parent::__construct();
        $this->albums = new EventAlbumService($this->db);
    }

    private function guard(): void
    {
        AuthMiddleware::requireAuth();
        AuthMiddleware::requireRole(self::MANAGERS);
    }

    public function index(): void
    {
        $this->guard();
        $scope = BranchScope::current();

        $albums = $this->albums->all();
        if (!$scope->isGlobal()) {
            // A coordinator sees their own branches' albums, plus any that
            // belong to no branch -- those are the school's own, and hiding
            // them would make the page look empty for no reason.
            $mine = $scope->instituteIds() ?? [];
            $albums = array_values(array_filter($albums, static function (array $a) use ($mine): bool {
                $id = $a['institute_id'] ?? null;
                return $id === null || in_array((int) $id, array_map('intval', $mine), true);
            }));
        }

        $this->view('event-albums/index', [
            'title'  => 'Event albums',
            'albums' => $albums,
            'types'  => EventAlbumService::TYPES,
        ]);
    }

    public function create(): void
    {
        $this->guard();
        $this->view('event-albums/create', [
            'title'      => 'New event album',
            'types'      => EventAlbumService::TYPES,
            'institutes' => $this->institutes(),
        ]);
    }

    public function store(): void
    {
        $this->guard();
        verifyCsrfToken();

        try {
            $id = $this->albums->create($_POST, (int) session_get('user_id') ?: null);
            $added = $this->absorbPhotos($id);
            $this->logAudit('create_event_album', 'event_album', $id);
            $this->flash('success', t('Album created with {n} photos.', ['n' => $added]));
            $this->redirect(BASE_URL . '/event-albums/' . $id . '/edit');
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect(BASE_URL . '/event-albums/create');
        } catch (\Throwable $e) {
            error_log('Event album create error: ' . $e->getMessage());
            $this->flash('error', t('Could not create the album.'));
            $this->redirect(BASE_URL . '/event-albums/create');
        }
    }

    public function edit(string $id): void
    {
        $this->guard();
        $album = $this->albums->find((int) $id);
        if ($album === null) {
            $this->flash('error', t('That album no longer exists.'));
            $this->redirect(BASE_URL . '/event-albums');

            return;
        }

        $this->view('event-albums/edit', [
            'title'      => 'Edit album',
            'album'      => $album,
            'photos'     => $this->albums->photos((int) $id),
            'types'      => EventAlbumService::TYPES,
            'institutes' => $this->withCurrent($this->institutes(), 'institutes', [$album['institute_id'] ?? 0]),
        ]);
    }

    public function update(string $id): void
    {
        $this->guard();
        verifyCsrfToken();

        try {
            $this->albums->update((int) $id, $_POST);
            $added = $this->absorbPhotos((int) $id);
            $this->logAudit('update_event_album', 'event_album', (int) $id);
            $this->flash('success', $added > 0
                ? t('Album saved, {n} photos added.', ['n' => $added])
                : t('Album saved.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Event album update error: ' . $e->getMessage());
            $this->flash('error', t('Could not save the album.'));
        }
        $this->redirect(BASE_URL . '/event-albums/' . (int) $id . '/edit');
    }

    public function deletePhoto(string $id, string $photoId): void
    {
        $this->guard();
        verifyCsrfToken();

        $this->albums->deletePhoto((int) $id, (int) $photoId);
        $this->logAudit('delete_event_album_photo', 'event_album', (int) $id);
        $this->flash('success', t('Photo removed.'));
        $this->redirect(BASE_URL . '/event-albums/' . (int) $id . '/edit');
    }

    public function setCover(string $id, string $photoId): void
    {
        $this->guard();
        verifyCsrfToken();

        $this->albums->setCover((int) $id, (int) $photoId);
        $this->flash('success', t('Cover photo set.'));
        $this->redirect(BASE_URL . '/event-albums/' . (int) $id . '/edit');
    }

    public function delete(string $id): void
    {
        $this->guard();
        AuthMiddleware::requireRole([
            AuthMiddleware::ROLE_SUPER_ADMIN,
            AuthMiddleware::ROLE_ADMIN,
        ]);
        verifyCsrfToken();

        $this->albums->delete((int) $id);
        $this->logAudit('delete_event_album', 'event_album', (int) $id);
        $this->flash('success', t('Album deleted.'));
        $this->redirect(BASE_URL . '/event-albums');
    }

    /**
     * Save whatever photos came with this request.
     *
     * One bad file does not lose the rest: each is tried on its own, and
     * the reasons for the ones that failed are flashed together. A
     * teacher uploading twenty photos from a phone should not have the
     * whole batch rejected because one was a HEIC.
     */
    private function absorbPhotos(int $albumId): int
    {
        $files = $_FILES['photos'] ?? null;
        if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])) {
            return 0;
        }

        $captions = $_POST['photo_captions'] ?? [];
        $added = 0;
        $problems = [];

        foreach (array_keys($files['name']) as $i) {
            if ((int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                continue;
            }
            $one = [
                'name'     => $files['name'][$i],
                'type'     => $files['type'][$i] ?? '',
                'tmp_name' => $files['tmp_name'][$i],
                'error'    => $files['error'][$i],
                'size'     => $files['size'][$i] ?? 0,
            ];
            try {
                $this->albums->addPhoto($albumId, $one, (string) ($captions[$i] ?? ''));
                $added++;
            } catch (\InvalidArgumentException $e) {
                $problems[] = $files['name'][$i] . ': ' . $e->getMessage();
            }
        }

        if ($problems !== []) {
            $this->flash('warning', implode(' ', array_slice($problems, 0, 4)));
        }

        return $added;
    }

    /** Same shape as every other controller's: one row per change, never fatal. */
    private function logAudit(string $action, string $entityType, int $entityId, array $details = []): void
    {
        try {
            $auditLog = new \AuditLog();
            $user = $this->getCurrentUser();
            $auditLog->log(
                (int) ($user['id'] ?? 0),
                'user',
                $user['role'] ?? 'unknown',
                $action,
                $entityType,
                $entityId,
                $details
            );
        } catch (\Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function institutes(): array
    {
        $scope = BranchScope::current();
        $sql = 'SELECT id, name FROM institutes WHERE status = \'active\''
             . $scope->instituteSql('id') . ' ORDER BY name';

        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
