<?php

namespace App\Services;

use PDO;

/**
 * Photo albums for events that have already happened.
 *
 * Everything that touches the album tables goes through here, including
 * the files on disk: the service is the only place that knows photos
 * live under /uploads/event-albums, so deleting an album can remove its
 * files instead of leaving them behind forever.
 *
 * Nothing here decides who may call it. That is the controller's job,
 * and keeping it there means this class can be used by a test or a
 * command-line script without inventing a session.
 */
class EventAlbumService
{
    /** What kind of event an album records, and how it reads on the site. */
    public const TYPES = [
        'practical'    => 'Practical session',
        'workshop'     => 'Workshop',
        'prize_giving' => 'Prize giving',
        'counselling'  => 'Counselling session',
        'field_trip'   => 'Field trip',
        'seminar'      => 'Seminar',
        'other'        => 'Other',
    ];

    private const UPLOAD_DIR = '/uploads/event-albums';
    private const MAX_BYTES  = 5 * 1024 * 1024;
    private const MAX_PHOTOS = 60;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? \Database::connect();
    }

    /** @return array<int, array<string, mixed>> */
    public function all(?int $instituteId = null): array
    {
        $sql = 'SELECT a.*, i.name AS branch_name,
                       (SELECT COUNT(*) FROM event_album_photos p WHERE p.album_id = a.id) AS photo_count
                  FROM event_albums a
             LEFT JOIN institutes i ON i.id = a.institute_id';
        $params = [];
        if ($instituteId !== null) {
            $sql .= ' WHERE a.institute_id = :i';
            $params[':i'] = $instituteId;
        }
        $sql .= ' ORDER BY a.sort_order ASC, a.event_date DESC, a.id DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Published albums for the public Events page, newest first.
     *
     * An album with no photos is left out. It is not finished yet, and a
     * card that opens onto an empty page is worse than no card.
     *
     * @return array<int, array<string, mixed>>
     */
    public function published(int $limit = 48): array
    {
        $stmt = $this->db->prepare(
            'SELECT a.id, a.title, a.description, a.event_type, a.event_date,
                    i.name AS branch_name,
                    (SELECT COUNT(*) FROM event_album_photos p WHERE p.album_id = a.id) AS photo_count,
                    COALESCE(
                        (SELECT c.image_path FROM event_album_photos c WHERE c.id = a.cover_photo_id),
                        (SELECT f.image_path FROM event_album_photos f
                          WHERE f.album_id = a.id ORDER BY f.sort_order ASC, f.id ASC LIMIT 1)
                    ) AS cover_path
               FROM event_albums a
          LEFT JOIN institutes i ON i.id = a.institute_id
              WHERE a.is_published = 1
                AND EXISTS (SELECT 1 FROM event_album_photos p2 WHERE p2.album_id = a.id)
           ORDER BY a.event_date IS NULL, a.event_date DESC, a.id DESC
              LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT a.*, i.name AS branch_name
               FROM event_albums a
          LEFT JOIN institutes i ON i.id = a.institute_id
              WHERE a.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** One published album with its photos, for the public album page. */
    public function findPublished(int $id): ?array
    {
        $album = $this->find($id);
        if ($album === null || (int) ($album['is_published'] ?? 0) !== 1) {
            return null;
        }
        $album['photos'] = $this->photos($id);

        return $album['photos'] === [] ? null : $album;
    }

    /** @return array<int, array<string, mixed>> */
    public function photos(int $albumId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, image_path, caption, sort_order
               FROM event_album_photos
              WHERE album_id = :a
           ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([':a' => $albumId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @throws \InvalidArgumentException on bad input */
    public function create(array $in, ?int $userId): int
    {
        [$title, $desc, $type, $date, $branch, $order, $published] = $this->clean($in);

        $this->db->prepare(
            'INSERT INTO event_albums (title, description, event_type, event_date, institute_id,
                                       is_published, sort_order, created_by, created_at, updated_at)
             VALUES (:t, :d, :ty, :dt, :i, :p, :o, :by, NOW(), NOW())'
        )->execute([
            ':t' => $title, ':d' => $desc, ':ty' => $type, ':dt' => $date,
            ':i' => $branch, ':p' => $published, ':o' => $order, ':by' => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @throws \InvalidArgumentException on bad input or an unknown id */
    public function update(int $id, array $in): void
    {
        if ($this->find($id) === null) {
            throw new \InvalidArgumentException('That album no longer exists.');
        }
        [$title, $desc, $type, $date, $branch, $order, $published] = $this->clean($in);

        $this->db->prepare(
            'UPDATE event_albums
                SET title = :t, description = :d, event_type = :ty, event_date = :dt,
                    institute_id = :i, is_published = :p, sort_order = :o, updated_at = NOW()
              WHERE id = :id'
        )->execute([
            ':t' => $title, ':d' => $desc, ':ty' => $type, ':dt' => $date,
            ':i' => $branch, ':p' => $published, ':o' => $order, ':id' => $id,
        ]);
    }

    /**
     * @return array{0: string, 1: ?string, 2: string, 3: ?string, 4: ?int, 5: int, 6: int}
     * @throws \InvalidArgumentException
     */
    private function clean(array $in): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('A topic is required.');
        }

        $desc = trim((string) ($in['description'] ?? ''));
        $type = (string) ($in['event_type'] ?? 'other');
        if (!isset(self::TYPES[$type])) {
            $type = 'other';
        }

        $date = trim((string) ($in['event_date'] ?? ''));
        if ($date !== '' && \DateTime::createFromFormat('Y-m-d', $date) === false) {
            throw new \InvalidArgumentException('The date must be a real date.');
        }

        $branch = (int) ($in['institute_id'] ?? 0);

        return [
            mb_substr($title, 0, 160),
            $desc !== '' ? $desc : null,
            $type,
            $date !== '' ? $date : null,
            $branch > 0 ? $branch : null,
            (int) ($in['sort_order'] ?? 0),
            !empty($in['is_published']) ? 1 : 0,
        ];
    }

    /**
     * Add one uploaded photo to an album.
     *
     * @throws \InvalidArgumentException when the file is not an image this
     *                                   accepts, is too big, or the album is full
     */
    public function addPhoto(int $albumId, array $file, string $caption = ''): int
    {
        if ($this->find($albumId) === null) {
            throw new \InvalidArgumentException('That album no longer exists.');
        }

        $count = (int) $this->db->query(
            'SELECT COUNT(*) FROM event_album_photos WHERE album_id = ' . $albumId
        )->fetchColumn();
        if ($count >= self::MAX_PHOTOS) {
            throw new \InvalidArgumentException(
                'An album holds ' . self::MAX_PHOTOS . ' photos at most. Start a second album.'
            );
        }

        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        // The browser's word for what it sent is a hint, not evidence:
        // read the file itself where the server can.
        $mime = (string) ($file['type'] ?? '');
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $detected = finfo_file($finfo, (string) ($file['tmp_name'] ?? ''));
            finfo_close($finfo);
            if ($detected !== false) {
                $mime = $detected;
            }
        }
        if (!isset($allowed[$mime])) {
            throw new \InvalidArgumentException('Each photo must be a JPG, PNG or WEBP image.');
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Each photo must be 5MB or smaller.');
        }

        $dir = BASE_PATH . '/public' . self::UPLOAD_DIR;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \InvalidArgumentException('Could not create the folder for the photos.');
        }

        $name = 'album_' . $albumId . '_' . time() . '_' . bin2hex(random_bytes(4))
              . '.' . $allowed[$mime];
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
            throw new \InvalidArgumentException('Could not save one of the photos.');
        }

        $next = (int) $this->db->query(
            'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM event_album_photos WHERE album_id = ' . $albumId
        )->fetchColumn();

        $this->db->prepare(
            'INSERT INTO event_album_photos (album_id, image_path, caption, sort_order, created_at)
             VALUES (:a, :p, :c, :o, NOW())'
        )->execute([
            ':a' => $albumId,
            ':p' => self::UPLOAD_DIR . '/' . $name,
            ':c' => $caption !== '' ? mb_substr($caption, 0, 255) : null,
            ':o' => $next,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Remove one photo, and the file behind it. */
    public function deletePhoto(int $albumId, int $photoId): void
    {
        $stmt = $this->db->prepare(
            'SELECT image_path FROM event_album_photos WHERE id = :p AND album_id = :a'
        );
        $stmt->execute([':p' => $photoId, ':a' => $albumId]);
        $path = $stmt->fetchColumn();
        if ($path === false) {
            return;
        }

        $this->db->prepare('DELETE FROM event_album_photos WHERE id = :p')->execute([':p' => $photoId]);
        $this->db->prepare(
            'UPDATE event_albums SET cover_photo_id = NULL WHERE cover_photo_id = :p'
        )->execute([':p' => $photoId]);
        $this->removeFile((string) $path);
    }

    public function setCover(int $albumId, int $photoId): void
    {
        $this->db->prepare(
            'UPDATE event_albums SET cover_photo_id = :p, updated_at = NOW()
              WHERE id = :a AND EXISTS (SELECT 1 FROM event_album_photos x
                                         WHERE x.id = :p2 AND x.album_id = :a2)'
        )->execute([':p' => $photoId, ':a' => $albumId, ':p2' => $photoId, ':a2' => $albumId]);
    }

    /** Remove the album, its photo rows (by cascade) and the files. */
    public function delete(int $id): void
    {
        foreach ($this->photos($id) as $photo) {
            $this->removeFile((string) $photo['image_path']);
        }
        $this->db->prepare('DELETE FROM event_albums WHERE id = :id')->execute([':id' => $id]);
    }

    /**
     * Delete an uploaded file, but only one this service wrote.
     *
     * The path comes from the database, and a stored path is only ever
     * set here -- but a check costs nothing and means a stray value can
     * never turn into a deletion somewhere else on disk.
     */
    private function removeFile(string $storedPath): void
    {
        if (!str_starts_with($storedPath, self::UPLOAD_DIR . '/')) {
            return;
        }
        $full = BASE_PATH . '/public' . $storedPath;
        if (is_file($full)) {
            @unlink($full);
        }
    }
}
