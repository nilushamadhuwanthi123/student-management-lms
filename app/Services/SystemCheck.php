<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/** What the System check page shows: files the database names but the server has lost, and the upload limits. */
class SystemCheck
{
    /** table, column, what the office calls it, name column, where to put it right */
    private const PUBLIC_FILES = [
        ['hero_media', 'file_path', 'Homepage background', 'NULL', '/settings/hero-media'],
        ['site_ads', 'image_path', 'Website ad', 'title', '/settings/ads'],
        ['site_downloads', 'file_path', 'Download', 'title', '/downloads/manage'],
        ['institutes', 'photo', 'Branch photo', 'name', '/institutes/{id}/edit'],
        ['institutes', 'video_url', 'Branch video', 'name', '/institutes/{id}/edit'],
        ['event_album_photos', 'image_path', 'Album photo', 'caption', '/event-albums'],
        ['seminars', 'cover_image_url', 'Seminar cover', 'title', '/seminars/{id}/edit'],
        ['users', 'profile_photo', 'Profile photo', 'full_name', '/users/{id}/edit'],
    ];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? \Database::connect();
    }

    /** @return list<array{what: string, name: string, path: string, fix: string}> */
    public function missingFiles(): array
    {
        $out = [];
        foreach (self::PUBLIC_FILES as [$table, $column, $what, $name, $fix]) {
            foreach ($this->rows("SELECT id, {$column} AS path, {$name} AS name FROM {$table} WHERE {$column} LIKE '/uploads/%'") as $r) {
                if (!self::isThere((string) $r['path'])) {
                    $out[] = ['what' => $what, 'name' => (string) $r['name'], 'path' => (string) $r['path'], 'fix' => str_replace('{id}', (string) $r['id'], $fix)];
                }
            }
        }
        foreach ($this->rows("SELECT content_key AS name, content_value AS path FROM site_content WHERE content_value LIKE '/uploads/%'") as $r) {
            if (!self::isThere((string) $r['path'])) {
                $out[] = ['what' => 'Website picture', 'name' => str_replace('_', ' ', (string) $r['name']), 'path' => (string) $r['path'], 'fix' => '/settings/site-content'];
            }
        }

        return $out;
    }

    /** Is this "/uploads/..." file on the server? Links to other sites count as there. */
    public static function isThere(?string $path): bool
    {
        $path = (string) $path;

        return !str_starts_with($path, '/uploads/') || (!str_contains($path, '..') && is_file(BASE_PATH . '/public' . $path));
    }

    /** @return list<array<string, mixed>> a table that is not there yet has no files to miss */
    private function rows(string $sql): array
    {
        try {
            return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
    }
}
