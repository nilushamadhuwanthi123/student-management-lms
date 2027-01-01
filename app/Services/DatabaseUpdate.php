<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Brings the database up to the code.
 *
 * On 1 January 2027 new code went live without its database changes. The
 * Events page answered 500, and ads and downloads could not be added. The
 * live database was also half way: some changes had been made by hand, so
 * the ordinary run would have stopped at the first column that was already
 * there and never reached the missing tables.
 *
 * So this looks at the database itself, not only at the list of what was
 * recorded:
 *   - a file whose tables and columns are all there already is recorded and
 *     not run again;
 *   - a file that is partly there has only its missing part added;
 *   - a file with nothing to look for (it only changes rows) is taken as
 *     done when a later file is known to be in.
 *
 * It never drops anything. Used by bin/migrate.php and by the System check
 * page, so there is one way of doing it.
 */
class DatabaseUpdate
{
    private PDO $db;
    private string $dir;

    public function __construct(?PDO $db = null, ?string $dir = null)
    {
        $this->db = $db ?? \Database::connect();
        $this->dir = $dir ?? BASE_PATH . '/database/migrations';
    }

    /**
     * Files not recorded as applied. One small query, so the admin layout
     * can ask on every page.
     *
     * @return list<string>
     */
    public function unrecorded(): array
    {
        $files = array_map('basename', glob($this->dir . '/*.sql') ?: []);
        sort($files, SORT_STRING);

        return array_values(array_diff($files, array_keys($this->recorded())));
    }

    /**
     * What each unrecorded file needs: "run" or "already there".
     *
     * @return array<string, string>
     */
    public function plan(): array
    {
        $todo = $this->unrecorded();
        if ($todo === []) {
            return [];
        }

        $state = [];
        foreach ($todo as $name) {
            $state[$name] = $this->stateOf($name);
        }

        // The latest file known to be in, recorded or found.
        $latest = '';
        foreach (array_keys($this->recorded()) as $name) {
            $latest = max($latest, $name);
        }
        foreach ($state as $name => $s) {
            if ($s === 'there') {
                $latest = max($latest, $name);
            }
        }

        $plan = [];
        foreach ($state as $name => $s) {
            $plan[$name] = match ($s) {
                'there'   => 'already there',
                'missing' => 'run',
                default   => strcmp($name, $latest) < 0 ? 'already there' : 'run',
            };
        }

        return $plan;
    }

    public function needed(): bool
    {
        return in_array('run', $this->plan(), true);
    }

    /**
     * Do it. Stops at the first file that fails; that file is not recorded,
     * and running again carries on from it.
     *
     * @return array{done: list<string>, there: list<string>, failed: ?string, error: ?string}
     */
    public function apply(?callable $say = null): array
    {
        $say ??= static function (string $line): void {};
        $result = ['done' => [], 'there' => [], 'failed' => null, 'error' => null];

        // Two people pressing the button, or the button and the command.
        $lock = $this->db->query("SELECT GET_LOCK('lms_database_update', 20)")->fetchColumn();
        if ((int) $lock !== 1) {
            return ['failed' => '-', 'error' => 'Another update is running.'] + $result;
        }

        try {
            $this->makeRecordTable();
            foreach ($this->plan() as $name => $what) {
                if ($what === 'run') {
                    try {
                        $n = 0;
                        foreach (self::split((string) file_get_contents($this->dir . '/' . $name)) as $sql) {
                            $sql = $this->onlyWhatIsMissing($sql);
                            if ($sql !== null) {
                                $this->db->exec($sql);
                                $n++;
                            }
                        }
                    } catch (Throwable $e) {
                        $result['failed'] = $name;
                        $result['error'] = $e->getMessage();
                        $say("Applying $name ... FAILED\n  " . $e->getMessage());
                        break;
                    }
                    $result['done'][] = $name;
                    $say("Applying $name ... ok ($n statements)");
                } else {
                    $result['there'][] = $name;
                    $say("Already in the database: $name");
                }
                $this->record($name);
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('lms_database_update')");
        }

        return $result;
    }

    public function record(string $name): void
    {
        $this->makeRecordTable();
        $this->db->prepare('INSERT IGNORE INTO schema_migrations (filename, checksum) VALUES (:f, :c)')
            ->execute([':f' => $name, ':c' => hash_file('sha256', $this->dir . '/' . $name)]);
    }

    /** @return array<string, string> file name => checksum */
    public function recorded(): array
    {
        try {
            return $this->db->query('SELECT filename, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        } catch (Throwable) {
            return [];   // the table is made by the first update
        }
    }

    private function makeRecordTable(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                filename VARCHAR(190) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** "there", "missing", or "unknown" when the file adds no table or column. */
    private function stateOf(string $name): string
    {
        $looked = false;
        foreach (self::split((string) file_get_contents($this->dir . '/' . $name)) as $sql) {
            if (preg_match('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $sql, $m)) {
                $looked = true;
                if (!$this->hasTable($m[1])) {
                    return 'missing';
                }
                continue;
            }
            [$table, $parts] = $this->alterParts($sql);
            foreach ($parts as $part) {
                if (preg_match('/^ADD\s+COLUMN\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $part, $m)) {
                    $looked = true;
                    if (!$this->hasColumn($table, $m[1])) {
                        return 'missing';
                    }
                }
            }
        }

        return $looked ? 'there' : 'unknown';
    }

    /**
     * The same statement without what the database already has, or null when
     * nothing of it is left.
     *
     * "IF NOT EXISTS" is taken out of ALTER lines as well: MariaDB knows it
     * there and MySQL, which many hosts run, calls it a syntax error.
     */
    private function onlyWhatIsMissing(string $sql): ?string
    {
        [$table, $parts] = $this->alterParts($sql);
        if ($table === '') {
            return $sql;
        }

        $keep = [];
        foreach ($parts as $part) {
            if (preg_match('/^ADD\s+COLUMN\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $part, $m) && $this->hasColumn($table, $m[1])) {
                continue;
            }
            if (preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $part, $m) && $this->hasIndex($table, $m[1])) {
                continue;
            }
            if (preg_match('/^ADD\s+CONSTRAINT\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?/i', $part, $m) && $this->hasConstraint($table, $m[1])) {
                continue;
            }
            $keep[] = (string) preg_replace('/^(ADD\s+(?:COLUMN|UNIQUE\s+INDEX|UNIQUE\s+KEY|INDEX|KEY|CONSTRAINT)\s+)IF NOT EXISTS\s+/i', '$1', $part);
        }

        return $keep === [] ? null : 'ALTER TABLE `' . $table . '` ' . implode(', ', $keep);
    }

    /**
     * ALTER TABLE x a, b, c  =>  ['x', ['a', 'b', 'c']]. Anything else gives
     * an empty table name.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function alterParts(string $sql): array
    {
        if (!preg_match('/^ALTER TABLE\s+`?(\w+)`?\s+(.*)$/is', $sql, $m)) {
            return ['', []];
        }

        $parts = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        foreach (mb_str_split($m[2]) as $ch) {
            if ($quote !== null) {
                $quote = $ch === $quote ? null : $quote;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = trim($buf);
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        $parts[] = trim($buf);

        return [$m[1], array_values(array_filter($parts, static fn (string $p): bool => $p !== ''))];
    }

    private function hasTable(string $table): bool
    {
        return $this->there('TABLES', 'table_name = :a', [':a' => $table]);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->there('COLUMNS', 'table_name = :a AND column_name = :b', [':a' => $table, ':b' => $column]);
    }

    private function hasIndex(string $table, string $index): bool
    {
        return $this->there('STATISTICS', 'table_name = :a AND index_name = :b', [':a' => $table, ':b' => $index]);
    }

    private function hasConstraint(string $table, string $name): bool
    {
        return $this->there('TABLE_CONSTRAINTS', 'table_name = :a AND constraint_name = :b', [':a' => $table, ':b' => $name]);
    }

    private function there(string $list, string $where, array $values): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM information_schema.{$list} WHERE table_schema = DATABASE() AND {$where} LIMIT 1");
        $q->execute($values);

        return $q->fetchColumn() !== false;
    }

    /**
     * Split a SQL file on semicolons that are not inside quotes or comments.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($quote !== null) {
                $buf .= $ch;
                if ($ch === '\\' && $quote !== '`') {
                    $buf .= $next;
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if (($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) || $ch === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                $buf .= "\n";
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                $buf .= ' ';
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            }
            if ($ch === ';') {
                if (trim($buf) !== '') { $out[] = trim($buf); }
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') { $out[] = trim($buf); }

        return $out;
    }
}
