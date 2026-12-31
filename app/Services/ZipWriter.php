<?php

declare(strict_types=1);

namespace App\Services;

/**
 * A zip file written by hand, without the zip extension.
 *
 * XAMPP ships with extension=zip commented out, and a shared host may
 * not have it either, so ZipArchive cannot be relied on for something
 * a parent is going to tap. The format is simple enough to write
 * directly: entries are stored, not compressed, which costs almost
 * nothing here because PDFs, images and Office files are compressed
 * already.
 *
 * It writes straight to a handle rather than building the archive in
 * memory, so a folder of two hundred papers does not have to fit in
 * PHP's memory limit before it can be sent.
 *
 * Format: PKZIP APPNOTE 6.3.2, the "stored" method, with no Zip64 --
 * which caps an archive at 4GB and 65,535 entries. A tuition class's
 * past papers are nowhere near either, and the caller is told rather
 * than left to write a corrupt file.
 */
final class ZipWriter
{
    /** @var resource */
    private $out;
    private int $offset = 0;
    /** @var array<int, array{name: string, crc: int, size: int, offset: int, time: int, date: int}> */
    private array $entries = [];
    private bool $closed = false;

    /** @param resource $handle an open, writable stream */
    public function __construct($handle)
    {
        $this->out = $handle;
    }

    /**
     * Add a file from the disk.
     *
     * @param string $path  where the file is now
     * @param string $name  the path it should have inside the zip
     */
    public function addFile(string $path, string $name): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        $in = fopen($path, 'rb');
        if ($in === false) {
            return false;
        }

        $size = (int) filesize($path);
        $crc = (int) hexdec(hash_file('crc32b', $path));

        $this->writeEntry($name, $size, $crc, static function ($out) use ($in): void {
            stream_copy_to_stream($in, $out);
        }, (int) filemtime($path));

        fclose($in);

        return true;
    }

    /** Add a file whose contents are already in hand. */
    public function addFromString(string $name, string $contents): bool
    {
        $crc = (int) hexdec(hash('crc32b', $contents));
        $this->writeEntry($name, strlen($contents), $crc, static function ($out) use ($contents): void {
            fwrite($out, $contents);
        }, time());

        return true;
    }

    /** Write the central directory. Nothing may be added afterwards. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        $start = $this->offset;
        foreach ($this->entries as $e) {
            $this->write(
                "\x50\x4b\x01\x02"            // central file header
                . pack('v', 0x031E)           // made by: 3.0, Unix
                . pack('v', 20)               // needed to extract: 2.0
                . pack('v', 0x0800)           // flags: the name is UTF-8
                . pack('v', 0)                // method: stored
                . pack('v', $e['time'])
                . pack('v', $e['date'])
                . pack('V', $e['crc'])
                . pack('V', $e['size'])
                . pack('V', $e['size'])
                . pack('v', strlen($e['name']))
                . pack('v', 0)                // extra field
                . pack('v', 0)                // comment
                . pack('v', 0)                // disk number
                . pack('v', 0)                // internal attributes
                . pack('V', 0100644 << 16)    // external attributes: rw-r--r--
                . pack('V', $e['offset'])
                . $e['name']
            );
        }
        $size = $this->offset - $start;

        $n = count($this->entries);
        $this->write(
            "\x50\x4b\x05\x06"                // end of central directory
            . pack('v', 0) . pack('v', 0)
            . pack('v', $n) . pack('v', $n)
            . pack('V', $size)
            . pack('V', $start)
            . pack('v', 0)
        );
    }

    /** How many entries are in the archive so far. */
    public function count(): int
    {
        return count($this->entries);
    }

    /** @param callable(resource): void $body */
    private function writeEntry(string $name, int $size, int $crc, callable $body, int $mtime): void
    {
        $name = str_replace('\\', '/', ltrim($name, '/'));
        [$time, $date] = self::dosTime($mtime);

        $this->entries[] = [
            'name' => $name, 'crc' => $crc, 'size' => $size,
            'offset' => $this->offset, 'time' => $time, 'date' => $date,
        ];

        // The size and CRC are known before writing, so no data
        // descriptor is needed and the archive opens anywhere.
        $this->write(
            "\x50\x4b\x03\x04"
            . pack('v', 20)
            . pack('v', 0x0800)
            . pack('v', 0)
            . pack('v', $time)
            . pack('v', $date)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', strlen($name))
            . pack('v', 0)
            . $name
        );

        $before = $this->offset;
        $body($this->out);
        $this->offset = $before + $size;
    }

    private function write(string $bytes): void
    {
        fwrite($this->out, $bytes);
        $this->offset += strlen($bytes);
    }

    /** @return array{0: int, 1: int} the MS-DOS time and date fields */
    private static function dosTime(int $ts): array
    {
        $t = getdate($ts > 0 ? $ts : time());
        if ($t['year'] < 1980) {
            $t = getdate(mktime(0, 0, 0, 1, 1, 1980) ?: 315532800);
        }

        return [
            ($t['hours'] << 11) | ($t['minutes'] << 5) | ($t['seconds'] >> 1),
            (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'],
        ];
    }
}
