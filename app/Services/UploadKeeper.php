<?php

declare(strict_types=1);

namespace App\Services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Keeps a second copy of every uploaded file, outside the site's folder.
 *
 * Uploads are not in git, and should not be: they are the client's photos
 * and the families' payment slips. But that means a deployment that swaps
 * the site's folder for a new one takes them all with it, and that is what
 * happened on 31 December 2026 -- the database still named the photos and
 * the files were gone.
 *
 * The copy sits beside the site's folder, where a new version of the site
 * does not reach. When the site finds itself in a folder it has never been
 * in, it brings the files back by itself.
 *
 *   .../student-management-lms/            the site, replaced at will
 *   .../student-management-lms-files/      this copy
 *
 * FILES_COPY_DIR in .env puts it somewhere else; "off" turns it off.
 */
class UploadKeeper
{
    /** Written inside each upload folder: "this is the folder I knew". */
    private const MARK = '.known';
    private const TREES = ['public' => '/public/uploads', 'private' => '/storage/uploads'];
    private const KEEP_DELETED_DAYS = 30;

    /** Every column that names an uploaded file. */
    private const NAMED_IN = [
        'hero_media' => ['file_path'], 'site_ads' => ['image_path'], 'site_downloads' => ['file_path'],
        'event_album_photos' => ['image_path'], 'institutes' => ['photo', 'video_url'], 'seminars' => ['cover_image_url'],
        'site_content' => ['content_value'], 'users' => ['profile_photo'], 'parents' => ['profile_photo'], 'students' => ['profile_photo'],
        'class_materials' => ['file_path'], 'payment_slips' => ['file_path'], 'enrollment_requests' => ['slip_path'],
        'past_papers' => ['paper_path', 'answers_path'], 'help_messages' => ['file_path'], 'assignment_submissions' => ['file_path'],
    ];

    /** @var (callable(): ?array<string, true>)|null */
    private $namedFiles;

    private string $site;
    private ?string $copy;
    /** @var resource|null */
    private $lock = null;

    /** @param (callable(): ?array<string, true>)|null $namedFiles for a test that has no database */
    public function __construct(?string $site = null, ?string $copy = null, ?callable $namedFiles = null)
    {
        $this->namedFiles = $namedFiles;
        $this->site = rtrim($site ?? BASE_PATH, '/\\');
        $copy ??= trim((string) env('FILES_COPY_DIR', ''));
        if ($copy === '') {
            $copy = $this->site . '-files';
        }
        $this->copy = $copy === 'off' ? null : rtrim($copy, '/\\');
    }

    public function folder(): ?string
    {
        return $this->copy;
    }

    /** Can the copy be kept here at all? */
    public function works(): bool
    {
        if ($this->copy === null) {
            return false;
        }

        return is_dir($this->copy) ? is_writable($this->copy) : is_writable(dirname($this->copy));
    }

    /**
     * Called on every request, so it looks at two small files and returns.
     * Only in a folder it does not know does it do any work.
     */
    public function arrive(): void
    {
        try {
            $new = false;
            foreach (self::TREES as $name => $path) {
                $new = $new || !is_file($this->site . $path . '/' . self::MARK);
            }
            if ($new && $this->works()) {
                $this->bringBack();
            }
        } catch (Throwable $e) {
            error_log('UploadKeeper: ' . $e->getMessage());
        }
    }

    /**
     * Copy back whatever the site has lost, then mark the folder as known.
     *
     * @return int files restored
     */
    public function bringBack(): int
    {
        if (!$this->works() || !$this->lock()) {
            return 0;
        }

        try {
            return $this->restore();
        } finally {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    private function restore(): int
    {
        $n = 0;
        foreach (self::TREES as $name => $path) {
            $live = $this->site . $path;
            if (!is_dir($live) && !@mkdir($live, 0775, true) && !is_dir($live)) {
                continue;
            }
            foreach ($this->files($this->copy . '/' . $name) as $rel) {
                if (!is_file($live . '/' . $rel) && $this->put($this->copy . '/' . $name . '/' . $rel, $live . '/' . $rel)) {
                    $n++;
                }
            }
            @file_put_contents($live . '/' . self::MARK, date('c') . "\n");
        }
        if ($n > 0) {
            error_log("UploadKeeper: brought back {$n} uploaded files that were missing.");
        }
        $this->copyNew();

        return $n;
    }

    /**
     * Copy whatever is new, after an upload.
     *
     * A file that has gone from the site was either deleted by the office or
     * lost. The database knows which: a deleted photo's row is gone too. So a
     * file that is still named there is brought back, and one that is not
     * leaves the copy as well, after thirty days.
     *
     * @return int files copied
     */
    public function copyNew(): int
    {
        if (!$this->works()) {
            return 0;
        }

        $n = 0;
        foreach (self::TREES as $name => $path) {
            $live = $this->site . $path;
            $there = $this->copy . '/' . $name;
            $mine = $this->files($live);
            $kept = $this->files($there);

            foreach (array_diff($mine, $kept) as $rel) {
                $n += $this->put($live . '/' . $rel, $there . '/' . $rel) ? 1 : 0;
            }

            $gone = array_diff($kept, $mine);
            if ($gone === []) {
                continue;
            }
            $named = $this->named();
            if ($named === null) {
                continue;   // the database did not answer: change nothing
            }
            $back = 0;
            foreach ($gone as $i => $rel) {
                if (isset($named[basename($rel)])) {
                    $back += $this->put($there . '/' . $rel, $live . '/' . $rel) ? 1 : 0;
                    unset($gone[$i]);
                }
            }
            if ($back > 0) {
                error_log("UploadKeeper: {$back} files were missing and were brought back.");
            }
            foreach ($gone as $rel) {
                $bin = $this->copy . '/deleted/' . $name . '/' . $rel;
                if ($this->put($there . '/' . $rel, $bin)) {
                    @touch($bin);
                    @unlink($there . '/' . $rel);
                }
            }
        }
        foreach ($this->files($this->copy . '/deleted') as $rel) {
            $f = $this->copy . '/deleted/' . $rel;
            if (filemtime($f) < time() - self::KEEP_DELETED_DAYS * 86400) {
                @unlink($f);
            }
        }

        return $n;
    }

    /**
     * A photo was asked for and is not there. Is it in the copy, and does
     * the site still use it? One the office deleted does not come back by
     * its old address.
     */
    public function missed(string $address): bool
    {
        $rel = ltrim(substr($address, strlen('/uploads/')), '/');
        if ($this->copy === null || $rel === '' || str_contains($rel, '..') || str_contains($rel, "\0")
            || !is_file($this->copy . '/public/' . $rel) || !isset(($this->named() ?? [])[basename($rel)])) {
            return false;
        }
        $this->copyNew();

        return is_file($this->site . '/public/uploads/' . $rel);
    }

    /** @return array<string, true>|null file names the database uses, or null if it cannot be asked */
    private function named(): ?array
    {
        if ($this->namedFiles !== null) {
            return ($this->namedFiles)();
        }

        try {
            $db = \Database::connect();
        } catch (Throwable) {
            return null;
        }
        $out = [];
        foreach (self::NAMED_IN as $table => $columns) {
            foreach ($columns as $column) {
                try {
                    foreach ($db->query("SELECT {$column} FROM {$table} WHERE {$column} IS NOT NULL AND {$column} <> ''")->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                        if (strlen((string) $v) < 600) { $out[basename((string) $v)] = true; }
                    }
                } catch (\PDOException $e) {
                    // A table or column this database does not have yet names
                    // no files. Anything else, and the answer is not complete.
                    if (!in_array((string) $e->getCode(), ['42S02', '42S22'], true)) { return null; }
                }
            }
        }

        return $out;
    }

    /** One at a time: twenty visitors arriving together start one copy. */
    private function lock(): bool
    {
        if (!is_dir($this->copy) && !@mkdir($this->copy, 0775, true) && !is_dir($this->copy)) {
            return false;
        }
        // The copy may be inside a folder the web server shows.
        if (!is_file($this->copy . '/.htaccess')) {
            @file_put_contents($this->copy . '/.htaccess', "Require all denied\n");
            @file_put_contents($this->copy . '/index.html', '');
            @file_put_contents($this->copy . '/READ-ME.txt',
                "Copies of the files uploaded to the site. The site brings them back from here\n"
                . "if its own folder is replaced. Do not delete this folder when deploying.\n");
        }
        $h = @fopen($this->copy . '/.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $this->lock = $h;

        return true;
    }

    private function put(string $from, string $to): bool
    {
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        // Under another name first: half a photo is worse than none.
        $tmp = $to . '.part';
        if (!@copy($from, $tmp) || !@rename($tmp, $to)) {
            @unlink($tmp);

            return false;
        }
        @chmod($to, 0644);

        return true;
    }

    /** @return list<string> relative paths, without dot files and the placeholder pages */
    private function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $start = strlen(strtr($dir, '\\', '/')) + 1;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            $name = $f->getFilename();
            if (!$f->isFile() || $f->isLink() || $name[0] === '.' || str_ends_with($name, '.part')) {
                continue;
            }
            $out[] = substr(strtr($f->getPathname(), '\\', '/'), $start);
        }

        return $out;
    }
}
