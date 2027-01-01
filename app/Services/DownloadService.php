<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Past papers and other documents for the public Downloads page.
 *
 * An item is one of two things, never both: a link somewhere else
 * (typically Google Drive), or a file kept on this server. Links came
 * first and are kept, because a folder of two hundred past papers
 * belongs on Drive, not in this application's backups. Uploads were
 * added when the client asked to put the files up directly, several
 * at a time, rather than sharing each one from Drive by hand.
 *
 * Folders come from the category: "Grade 11/Science/1st Term" is
 * three levels deep, typed with a "/" between them, to any depth.
 */
final class DownloadService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? \Database::connect();
    }

    /** Every row, for the manage screen. */
    public function all(): array
    {
        return $this->db->query(
            'SELECT * FROM site_downloads ORDER BY sort_order ASC, id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM site_downloads WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Active items, for the public Downloads page. */
    public function active(): array
    {
        return $this->db->query(
            'SELECT * FROM site_downloads WHERE is_active = 1 ORDER BY sort_order ASC, id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Active items grouped into (possibly nested) folders by category,
     * for the public Downloads page. A category of "Grade 11/Science/1st
     * Term" becomes three levels deep -- typed with a "/" between each
     * level, no schema change needed. A plain category with no "/" is
     * just one folder, same as before.
     *
     * Each folder keeps its own items' sort_order; folders themselves
     * are ordered by the lowest sort_order among everything inside them
     * (items and sub-folders alike), so moving a category's files up
     * also moves the folder up. Anything with no category lands in one
     * folder at the end, labelled by the caller (never left out).
     *
     * @return array<int, array{category: ?string, items: array<int, array<string, mixed>>, children: array}>
     */
    public function activeGrouped(): array
    {
        return $this->buildFolderTree($this->active());
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function buildFolderTree(array $rows): array
    {
        $nodes = [];
        $uncategorised = [];

        foreach ($rows as $row) {
            $raw = trim((string) ($row['category'] ?? ''));
            $parts = $raw !== ''
                ? array_values(array_filter(array_map('trim', explode('/', $raw)), static fn ($p) => $p !== ''))
                : [];

            if (empty($parts)) {
                $uncategorised[] = $row;
                continue;
            }

            $head = $parts[0];
            $rest = array_slice($parts, 1);

            if (!isset($nodes[$head])) {
                $nodes[$head] = ['name' => $head, 'order' => (int) $row['sort_order'], 'leaves' => [], 'childRows' => []];
            } else {
                $nodes[$head]['order'] = min($nodes[$head]['order'], (int) $row['sort_order']);
            }

            if (empty($rest)) {
                $nodes[$head]['leaves'][] = $row;
            } else {
                $row['category'] = implode('/', $rest);
                $nodes[$head]['childRows'][] = $row;
            }
        }

        uasort($nodes, static function (array $a, array $b): int {
            return $a['order'] <=> $b['order'] ?: strcasecmp($a['name'], $b['name']);
        });

        $out = [];
        foreach ($nodes as $node) {
            $out[] = [
                'category' => $node['name'],
                'items'    => $node['leaves'],
                'children' => $node['childRows'] !== [] ? $this->buildFolderTree($node['childRows']) : [],
            ];
        }
        if ($uncategorised !== []) {
            $out[] = ['category' => null, 'items' => $uncategorised, 'children' => []];
        }
        return $out;
    }

    /** Existing category names, for the manage screen's autocomplete -- keeps spelling consistent instead of splitting one folder into near-duplicates. */
    public function categories(): array
    {
        return $this->db->query(
            "SELECT DISTINCT category FROM site_downloads WHERE category IS NOT NULL AND category <> '' ORDER BY category ASC"
        )->fetchAll(PDO::FETCH_COLUMN);
    }


    /** Where uploaded files live, under public/ so the web server can read them. */
    private const UPLOAD_DIR = '/uploads/downloads/';

    /** What a teacher may put up, by what the bytes actually are. */
    private const ALLOWED = [
        'application/pdf'  => 'pdf',
        'image/jpeg'       => 'jpg',
        'image/png'        => 'png',
        'image/webp'       => 'webp',
        'image/gif'        => 'gif',
        'text/plain'       => 'txt',
        'application/zip'  => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
        'application/vnd.ms-excel'  => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    private const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * Put one uploaded file up as a download.
     *
     * The type is decided by reading the bytes, not by trusting the
     * name the browser sent: a .pdf that is really a .php must not be
     * written into a folder the web server will serve.
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     * @throws \InvalidArgumentException with a reason a person can act on
     */
    public function createFromUpload(array $file, array $in, int $userId): int
    {
        $name = (string) ($file['name'] ?? '');
        $tmp  = (string) ($file['tmp_name'] ?? '');
        $err  = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new \InvalidArgumentException(t('{name} is larger than this server accepts.', ['name' => $name]));
        }
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
            throw new \InvalidArgumentException(t('{name} did not arrive in one piece. Try it again.', ['name' => $name]));
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            throw new \InvalidArgumentException(t('{name} is empty.', ['name' => $name]));
        }
        if ($size > self::MAX_BYTES) {
            throw new \InvalidArgumentException(t('{name} is bigger than 20MB. Put a file that size on Drive and add it as a link.', ['name' => $name]));
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        if (!isset(self::ALLOWED[$mime])) {
            throw new \InvalidArgumentException(t('{name} is a kind of file that cannot go up here ({mime}).', ['name' => $name, 'mime' => $mime]));
        }
        $ext = self::ALLOWED[$mime];

        $dir = dirname(__DIR__, 2) . '/public' . self::UPLOAD_DIR;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \InvalidArgumentException(t('The downloads folder on the server cannot be written to.'));
        }

        $stored = 'dl_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . $stored)) {
            throw new \InvalidArgumentException(t('{name} could not be saved on the server.', ['name' => $name]));
        }
        @chmod($dir . $stored, 0644);

        // A title the office did not type: the file's own name, with
        // the extension off, is what a person would have written.
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            $title = trim(preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename($name)) ?? '');
            $title = str_replace(['_', '-'], ' ', $title);
        }
        if ($title === '') { $title = $stored; }

        $category = trim((string) ($in['category'] ?? ''));

        $this->db->prepare(
            'INSERT INTO site_downloads
                 (title, category, drive_url, file_path, original_name, file_size, mime,
                  is_active, sort_order, created_by, created_at, updated_at)
             VALUES (:title, :cat, NULL, :path, :orig, :size, :mime, :active, :sort, :by, NOW(), NOW())'
        )->execute([
            ':title'  => mb_substr($title, 0, 190),
            ':cat'    => $category !== '' ? mb_substr($category, 0, 255) : null,
            ':path'   => self::UPLOAD_DIR . $stored,
            ':orig'   => mb_substr(basename($name), 0, 255),
            ':size'   => $size,
            ':mime'   => $mime,
            ':active' => !empty($in['is_active']) ? 1 : 0,
            ':sort'   => (int) ($in['sort_order'] ?? 0),
            ':by'     => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Where this item points: its own file on this server, or the
     * link someone pasted. One of the two is always set.
     */
    public static function href(array $item): string
    {
        if (!empty($item['file_path'])) {
            return BASE_URL . '/downloads/' . (int) $item['id'] . '/file';
        }

        return (string) ($item['drive_url'] ?? '');
    }

    /** "2.4 MB", for the person deciding whether to tap it on mobile data. */
    public static function readableSize(?int $bytes): string
    {
        if ($bytes === null || $bytes <= 0) { return ''; }
        if ($bytes >= 1048576) { return round($bytes / 1048576, 1) . ' MB'; }

        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /** The extension, upper case, for the little tag beside the name. */
    public static function kindOf(array $item): string
    {
        if (empty($item['file_path'])) { return 'LINK'; }
        $ext = strtoupper((string) pathinfo((string) $item['file_path'], PATHINFO_EXTENSION));

        return $ext !== '' ? $ext : 'FILE';
    }

    /**
     * Take an item's file off the disk, if it has one.
     *
     * Only ever a file inside the downloads folder: a path that
     * climbed out of it would be a row someone had tampered with, and
     * is left alone.
     */
    private function removeFile(?string $path): void
    {
        if ($path === null || !str_starts_with($path, self::UPLOAD_DIR)) { return; }
        $full = dirname(__DIR__, 2) . '/public' . $path;
        $real = realpath($full);
        $root = realpath(dirname(__DIR__, 2) . '/public' . self::UPLOAD_DIR);
        if ($real !== false && $root !== false && str_starts_with($real, $root) && is_file($real)) {
            @unlink($real);
        }
    }

    /** @throws \InvalidArgumentException on bad input */
    public function create(array $in, int $userId): int
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('A title is required.');
        }
        $url = self::validLink((string) ($in['drive_url'] ?? ''));
        $category = trim((string) ($in['category'] ?? ''));

        $this->db->prepare(
            'INSERT INTO site_downloads (title, category, drive_url, is_active, sort_order, created_by, created_at, updated_at)
             VALUES (:title, :cat, :url, :active, :sort, :by, NOW(), NOW())'
        )->execute([
            ':title'  => mb_substr($title, 0, 190),
            ':cat'    => $category !== '' ? mb_substr($category, 0, 255) : null,
            ':url'    => $url,
            ':active' => !empty($in['is_active']) ? 1 : 0,
            ':sort'   => (int) ($in['sort_order'] ?? 0),
            ':by'     => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @throws \InvalidArgumentException on bad input or an unknown id */
    public function update(int $id, array $in): void
    {
        if ($this->find($id) === null) {
            throw new \InvalidArgumentException('That item no longer exists.');
        }
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('A title is required.');
        }
        $category = trim((string) ($in['category'] ?? ''));
        $existing = $this->find($id);
        $isFile = !empty($existing['file_path']);

        // An uploaded item has no link to check: its title, folder,
        // order and whether it shows are all that can be edited. The
        // file itself is replaced by deleting the item and putting the
        // new one up, which is also what keeps the disk tidy.
        $url = $isFile ? null : self::validLink((string) ($in['drive_url'] ?? ''));

        $this->db->prepare(
            'UPDATE site_downloads SET title = :title, category = :cat, drive_url = :url, is_active = :active,
                    sort_order = :sort, updated_at = NOW()
              WHERE id = :id'
        )->execute([
            ':title'  => mb_substr($title, 0, 190),
            ':cat'    => $category !== '' ? mb_substr($category, 0, 255) : null,
            ':url'    => $url,
            ':active' => !empty($in['is_active']) ? 1 : 0,
            ':sort'   => (int) ($in['sort_order'] ?? 0),
            ':id'     => $id,
        ]);
    }

    /** "Grade 11 / Science/" and "Grade 11/Science" are the same folder. */
    public static function folderPath(string $path): string
    {
        return implode('/', array_values(array_filter(array_map('trim', explode('/', $path)), static fn (string $p): bool => $p !== '')));
    }

    /**
     * Rename a folder, or put it somewhere else, with everything in it.
     *
     * A folder is only the path its items carry, so the path is changed on
     * each of them. Nothing is deleted. $to may be a folder that is already
     * there: the two become one. An empty $to takes the folder away and
     * leaves what was in it at the top.
     *
     * @return int how many items moved
     * @throws \InvalidArgumentException when it cannot be done
     */
    public function moveFolder(string $from, string $to): int
    {
        $from = self::folderPath($from);
        $to = self::folderPath($to);
        if ($from === '') {
            throw new \InvalidArgumentException('That folder is no longer there.');
        }
        if (str_starts_with($to . '/', $from . '/') && $to !== $from) {
            throw new \InvalidArgumentException('A folder cannot go inside itself.');
        }

        $moves = [];
        foreach ($this->db->query("SELECT id, category FROM site_downloads WHERE category IS NOT NULL AND category <> ''")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $path = self::folderPath((string) $row['category']);
            if ($path !== $from && !str_starts_with($path, $from . '/')) {
                continue;
            }
            $new = self::folderPath($to . '/' . substr($path, strlen($from)));
            if (mb_strlen($new) > 255) {
                throw new \InvalidArgumentException('That folder name is too long.');
            }
            $moves[(int) $row['id']] = $new;
        }
        if ($moves === []) {
            throw new \InvalidArgumentException('That folder is no longer there.');
        }

        $this->db->beginTransaction();
        try {
            $set = $this->db->prepare('UPDATE site_downloads SET category = :c, updated_at = NOW() WHERE id = :id');
            foreach ($moves as $id => $path) {
                $set->execute([':c' => $path !== '' ? $path : null, ':id' => $id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return count($moves);
    }

    public function toggle(int $id): void
    {
        $this->db->prepare('UPDATE site_downloads SET is_active = 1 - is_active, updated_at = NOW() WHERE id = :id')
            ->execute([':id' => $id]);
    }

    public function delete(int $id): void
    {
        $row = $this->find($id);
        $this->db->prepare('DELETE FROM site_downloads WHERE id = :id')->execute([':id' => $id]);

        // The row is gone; the file it pointed at should not be left
        // behind on the disk to be found by whoever knows the name.
        if ($row !== null) {
            $this->removeFile($row['file_path'] ?? null);
        }
    }

    /** Only a full http(s) link -- a Google Drive share link, typically. */
    private static function validLink(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('The link must be a full http:// or https:// address (e.g. a Google Drive share link).');
        }
        return mb_substr($url, 0, 500);
    }
}
