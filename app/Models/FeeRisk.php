<?php
/**
 * FeeRisk Model — Tracks fee-risk / deactivation state per student+class
 *
 * DB column reference (fee_risk_status table):
 *   id, student_id, class_id,
 *   risk_state ENUM('safe','grace','high_risk','deactivated','temporary_access'),
 *   grace_start_date DATE, deactivation_date DATE,
 *   temp_access_until DATE, temp_granted_by INT,
 *   updated_at TIMESTAMP
 *
 *   NO: months_overdue, warning_sent_at, escalated_at, deactivated_at, created_at
 *
 * deactivation_settings table: key-value format (setting_key / setting_value)
 */

require_once __DIR__ . '/BaseModel.php';

class FeeRisk extends BaseModel
{
    protected string $table = 'fee_risk_status';
    protected string $primaryKey = 'id';
    protected array $fillable = [
        'student_id', 'class_id', 'risk_state',
        'grace_start_date', 'deactivation_date',
        'temp_access_until', 'temp_granted_by',
        'updated_at',
    ];

    // ─── Finders ─────────────────────────────────────────────────────

    public function getByStudent(int $studentId): array
    {
        $sql = "SELECT fr.*, c.class_name
                FROM {$this->table} fr
                INNER JOIN classes c ON fr.class_id = c.id
                WHERE fr.student_id = :sid
                ORDER BY c.class_name ASC";
        return $this->query($sql, [':sid' => $studentId])->fetchAll();
    }

    public function getByStudentAndClass(int $studentId, int $classId): ?array
    {
        $sql = "SELECT * FROM {$this->table}
                WHERE student_id = :sid AND class_id = :cid
                LIMIT 1";
        $row = $this->query($sql, [':sid' => $studentId, ':cid' => $classId])->fetch();
        return $row ?: null;
    }

    // ─── State management ────────────────────────────────────────────

    /**
     * Update or insert the risk state for a student+class.
     *
     * @param  int    $studentId
     * @param  int    $classId
     * @param  string $riskState  'safe', 'grace', 'high_risk', 'deactivated', 'temporary_access'
     * @param  array  $extraData  Additional columns (grace_start_date, deactivation_date, etc.)
     */
    public function updateState(int $studentId, int $classId, string $riskState, array $extraData = []): bool
    {
        $existing = $this->getByStudentAndClass($studentId, $classId);

        $data = array_merge($extraData, [
            'student_id' => $studentId,
            'class_id'   => $classId,
            'risk_state' => $riskState,
        ]);

        // Set date columns based on state transition
        $today = date('Y-m-d');
        if ($riskState === 'grace' && empty($data['grace_start_date'])) {
            $data['grace_start_date'] = $today;
        }
        if ($riskState === 'deactivated' && empty($data['deactivation_date'])) {
            $data['deactivation_date'] = $today;
        }
        // Clear dates when returning to safe
        if ($riskState === 'safe') {
            $data['grace_start_date']  = null;
            $data['deactivation_date'] = null;
            $data['temp_access_until'] = null;
            $data['temp_granted_by']   = null;
        }

        if ($existing) {
            $data['updated_at'] = date('Y-m-d H:i:s');
            return $this->update($existing['id'], $data);
        } else {
            $data['updated_at'] = date('Y-m-d H:i:s');
            return $this->create($data) > 0;
        }
    }

    // ─── Queries ─────────────────────────────────────────────────────

    /**
     * Get all students in a given risk state, optionally filtered by class.
     */
    public function getStudentsInState(string $riskState, ?int $classId = null): array
    {
        $params = [':state' => $riskState];
        $classFilter = '';
        if ($classId !== null) {
            $classFilter = 'AND fr.class_id = :cid';
            $params[':cid'] = $classId;
        }

        $sql = "SELECT fr.*, s.student_id_display,
                       s.full_name, s.phone1, s.email,
                       c.class_name
                FROM {$this->table} fr
                INNER JOIN students s ON fr.student_id = s.id
                INNER JOIN classes c ON fr.class_id = c.id
                WHERE fr.risk_state = :state {$classFilter}
                ORDER BY s.full_name ASC";
        return $this->query($sql, $params)->fetchAll();
    }

    // ─── Temporary access ────────────────────────────────────────────

    /**
     * Grant temporary access to a deactivated student.
     *
     * @param  int    $studentId
     * @param  int    $classId
     * @param  string $until       Date until which access is granted (Y-m-d)
     * @param  int    $grantedBy   User ID who granted the access
     */
    public function grantTemporaryAccess(int $studentId, int $classId, string $until, int $grantedBy): bool
    {
        return $this->updateState($studentId, $classId, 'temporary_access', [
            'temp_access_until' => $until,
            'temp_granted_by'   => $grantedBy,
        ]);
    }

    // ─── Who owes how much ───────────────────────────────────────────

    /** The three numbers from Settings > Deactivation, and whether it may act by itself. */
    public function limits(): array
    {
        $set = [];
        foreach ($this->query("SELECT setting_key, setting_value FROM deactivation_settings")->fetchAll() as $row) {
            $set[$row['setting_key']] = $row['setting_value'];
        }

        return [
            'grace' => max(1, (int) ($set['grace_period_months'] ?? 1)),
            'high'  => max(1, (int) ($set['high_risk_months'] ?? 2)),
            'auto'  => max(1, (int) ($set['auto_deactivation_months'] ?? 3)),
            'on'    => ($set['auto_deactivation_on'] ?? '0') === '1',
        ];
    }

    /**
     * Where every student who owes something stands now.
     *
     * Only a month that was billed, is late (see PaymentDueService) and is
     * still not paid counts. Counting "no payment found" instead made a child
     * who joined this week look three months behind.
     *
     * @return list<array<string, mixed>> student_id, class_id, full_name, student_id_display, class_name, months, balance, state
     */
    public function standing(?int $studentId = null): array
    {
        $limits = $this->limits();
        $cutoff = (int) date('j') >= (new \App\Services\PaymentDueService())->dueDay()
            ? date('Y-m-01')
            : date('Y-m-01', strtotime('first day of last month'));

        $rows = $this->query(
            "SELECT p.student_id, p.class_id, s.full_name, s.student_id_display, c.class_name,
                    COUNT(DISTINCT p.month_year) AS months, SUM(p.amount_due - p.amount_paid) AS balance
               FROM payments p
         INNER JOIN students s ON s.id = p.student_id AND s.status = 'active'
         INNER JOIN classes c ON c.id = p.class_id
         INNER JOIN enrollments e ON e.student_id = p.student_id AND e.class_id = p.class_id
                                 AND e.enrollment_status = 'active' AND COALESCE(e.scholarship_type, '') <> 'free_card'
              WHERE p.payment_status IN ('pending', 'overdue') AND p.month_year <= :cutoff
                AND p.amount_due > p.amount_paid" . ($studentId !== null ? ' AND p.student_id = ' . $studentId : '') . "
           GROUP BY p.student_id, p.class_id, s.full_name, s.student_id_display, c.class_name
           ORDER BY months DESC, s.full_name ASC",
            [':cutoff' => $cutoff]
        )->fetchAll();

        foreach ($rows as &$r) {
            $m = (int) $r['months'];
            $r['state'] = $m >= $limits['auto'] ? 'deactivated' : ($m >= $limits['high'] ? 'high_risk' : ($m >= $limits['grace'] ? 'grace' : 'safe'));
        }

        return $rows;
    }

    /**
     * Write today's standing down, for one student or for all.
     *
     * A student is only switched off when Settings says the system may do it
     * by itself, and only at the moment the limit is reached: one the office
     * has switched back on is not switched off again the next night.
     *
     * @return array{grace: int, high_risk: int, deactivations: int}
     */
    public function checkAndUpdateRiskStates(?int $studentId = null): array
    {
        $counters = ['grace' => 0, 'high_risk' => 0, 'deactivations' => 0];
        $mayAct = $studentId === null && $this->limits()['on'];
        $now = [];
        foreach ($this->standing($studentId) as $r) {
            $now[$r['student_id'] . ':' . $r['class_id']] = $r['state'];
        }

        $known = [];
        foreach ($this->query("SELECT fr.student_id, fr.class_id, fr.risk_state, fr.temp_access_until, s.status
                                 FROM {$this->table} fr INNER JOIN students s ON s.id = fr.student_id"
                . ($studentId !== null ? " WHERE fr.student_id = {$studentId}" : ''))->fetchAll() as $row) {
            $known[$row['student_id'] . ':' . $row['class_id']] = $row;
            // Nothing is counted for a child who is switched off, which is
            // not the same as owing nothing. Written down as safe, they were
            // switched off again the night after the office let them back in.
            if ($row['risk_state'] === 'deactivated' && $row['status'] !== 'active') {
                continue;
            }
            $now[$row['student_id'] . ':' . $row['class_id']] ??= 'safe';
        }

        foreach ($now as $key => $state) {
            [$sid, $cid] = array_map('intval', explode(':', $key));
            $was = $known[$key]['risk_state'] ?? 'safe';
            if ($was === 'temporary_access' && (string) ($known[$key]['temp_access_until'] ?? '') >= date('Y-m-d')) {
                continue;
            }
            // "deactivated" is written down only when it has been done.
            $write = $state === 'deactivated' && !$mayAct && $was !== 'deactivated' ? 'high_risk' : $state;
            if ($write === $was) {
                continue;
            }
            $this->updateState($sid, $cid, $write);
            if ($write === 'grace' || $write === 'high_risk') {
                $counters[$write]++;
            } elseif ($write === 'deactivated') {
                $done = $this->query("UPDATE students SET status = 'deactivated', updated_at = NOW() WHERE id = :id AND status = 'active'", [':id' => $sid]);
                $counters['deactivations'] += $done->rowCount();
            }
        }

        return $counters;
    }
}
