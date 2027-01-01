<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Everything that has to happen at a time rather than at a click: notices
 * set for later, calendar reminders, seminar alerts, and the daily look at
 * who owes how much.
 *
 * bin/run_jobs.php does it from the server's own timer. Many servers never
 * have that timer set up, and then a notice set for 6 o'clock was simply
 * never sent, with nothing anywhere to say so. So the site also does it
 * itself: after answering a visitor, if the last run is over ten minutes
 * old. Each job remembers what it has sent, so both together send nothing
 * twice.
 */
class TimedJobs
{
    public const EVERY_SECONDS = 600;
    private const LAST_RUN = 'jobs_last_run';
    private const LAST_TIMER = 'jobs_last_timer_run';
    private const LAST_FEES = 'jobs_last_fee_check';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? \Database::connect();
    }

    /** @return array<string, callable(): string> */
    private function jobs(): array
    {
        return [
            'notices'   => static fn (): string => (new NoticeService())->announceDue() . ' notice alerts',
            'reminders' => static fn (): string => ((new ReminderService())->dispatchDue()['sent'] ?? 0) . ' reminders',
            'seminars'  => static fn (): string => (new SeminarService())->announceDue() . ' seminar alerts',
            'fees'      => fn (): string => $this->feesOnceADay(),
        ];
    }

    /**
     * Run every job. One failing does not stop the others.
     *
     * @param callable(string $name, string $result, bool $failed): void|null $tell
     * @return int how many failed
     */
    public function runAll(bool $fromTimer, ?callable $tell = null): int
    {
        $this->write(self::LAST_RUN, date('Y-m-d H:i:s'));
        if ($fromTimer) {
            $this->write(self::LAST_TIMER, date('Y-m-d H:i:s'));
        }

        $failed = 0;
        foreach ($this->jobs() as $name => $job) {
            try {
                $result = $job();
                $bad = false;
            } catch (Throwable $e) {
                $result = $e->getMessage();
                $bad = true;
                $failed++;
                error_log("Timed job {$name} failed: {$result}");
            }
            if ($tell !== null) {
                $tell($name, $result, $bad);
            }
        }

        return $failed;
    }

    /** From a web page, after the visitor has the answer. */
    public function runIfDue(): bool
    {
        $last = $this->read(self::LAST_RUN);
        if ($last !== null && strtotime($last) > time() - self::EVERY_SECONDS && strtotime($last) <= time() + 60) {
            return false;
        }

        // Two visitors at the same moment: the one whose write goes through runs it.
        if ($last === null) {
            $claim = $this->db->prepare('INSERT IGNORE INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())');
            $claim->execute([':k' => self::LAST_RUN, ':v' => date('Y-m-d H:i:s')]);
        } else {
            $claim = $this->db->prepare('UPDATE system_settings SET setting_value = :v, updated_at = NOW() WHERE setting_key = :k AND setting_value = :was');
            $claim->execute([':v' => date('Y-m-d H:i:s'), ':k' => self::LAST_RUN, ':was' => $last]);
        }
        if ($claim->rowCount() !== 1) {
            return false;
        }

        $this->runAll(false);

        return true;
    }

    /** @return array{last: ?string, timer: ?string} */
    public function lastRuns(): array
    {
        return ['last' => $this->read(self::LAST_RUN), 'timer' => $this->read(self::LAST_TIMER)];
    }

    private function feesOnceADay(): string
    {
        if (str_starts_with((string) $this->read(self::LAST_FEES), date('Y-m-d'))) {
            return 'already done today';
        }
        $this->write(self::LAST_FEES, date('Y-m-d H:i:s'));
        $c = (new \FeeRisk())->checkAndUpdateRiskStates();

        return "{$c['grace']} grace, {$c['high_risk']} high risk, {$c['deactivations']} deactivated";
    }

    private function read(string $key): ?string
    {
        $q = $this->db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k LIMIT 1');
        $q->execute([':k' => $key]);
        $v = $q->fetchColumn();

        return $v === false ? null : (string) $v;
    }

    private function write(string $key, string $value): void
    {
        $this->db->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())
             ON DUPLICATE KEY UPDATE setting_value = :v2, updated_at = NOW()'
        )->execute([':k' => $key, ':v' => $value, ':v2' => $value]);
    }
}
