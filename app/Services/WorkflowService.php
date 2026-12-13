<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\UserError;

/**
 * دورة التقرير:
 *   draft → submitted → section_approved → forwarded (في دفعة) → approved
 *   مدير الشعبة يعيد للموظف (returned)، ومدير الإدارة يعيد للشعبة (returned_to_section)،
 *   والأدمن وحده يعيد فتح المعتمد (approved → returned).
 * القاعدة نفسها ترفض أي انتقال آخر (Trigger)، وهنا نتحقق من الصلاحية ونكتب السجلات.
 */
final class WorkflowService
{
    public const STATUS = [
        'draft'               => 'مسودة',
        'submitted'           => 'عند مدير الشعبة',
        'section_approved'    => 'معتمد من الشعبة، ينتظر الإرسال',
        'forwarded'           => 'عند مدير الإدارة',
        'returned_to_section' => 'أعادته الإدارة للشعبة',
        'returned'            => 'مُعاد للتعديل',
        'approved'            => 'معتمد نهائياً',
        'cancelled'           => 'ملغى',
    ];
    public const TYPES = ['maintenance' => 'تقرير صيانة', 'inventory' => 'حصر', 'site_visit' => 'محضر شخوص'];

    public function __construct(private Db $db, private ReportService $reports, private AccessPolicy $access)
    {
    }

    public static function statusLabel(?string $s): string
    {
        return self::STATUS[$s] ?? (string)$s;
    }

    public static function typeLabel(?string $t): string
    {
        return self::TYPES[$t] ?? (string)$t;
    }

    // ---------------- الموظف ----------------

    /** الإرسال = إقرار المرسل بحسابه بهذا المحتوى بالذات (بديل التوقيع) */
    public function submit(array $user, int $id): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$this->access->canEdit($user, $r)) {
            throw new UserError('لا يمكن إرسال هذا التقرير الآن.');
        }
        $this->checkComplete($r);

        $this->db->transaction(function () use ($user, $r, $id) {
            $hash = $this->reports->hash($id);
            if ($hash !== $r['content_hash']) {
                $this->reports->refreshHash($id);
            }
            if ($r['report_seq'] === null) {
                $year = (int)date('Y');                       // بتوقيت الرياض [R-15]
                $this->db->run(
                    "INSERT INTO number_sequences (seq_name, year, last_no) VALUES ('report', ?, LAST_INSERT_ID(1))
                     ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)",
                    [$year]
                );
                $seq = (int)$this->db->value('SELECT LAST_INSERT_ID()');
                $n = $this->db->exec(
                    "UPDATE reports SET report_year = ?, report_seq = ?, status = 'submitted', submitted_hash = content_hash,
                            submitted_at = NOW(), first_submitted_at = NOW(), version = version + 1
                     WHERE id = ? AND status = 'draft'",
                    [$year, $seq, $id]
                );
            } else {
                $n = $this->db->exec(
                    "UPDATE reports SET status = 'submitted', submitted_hash = content_hash, submitted_at = NOW(), version = version + 1
                     WHERE id = ? AND status = 'returned'",
                    [$id]
                );
            }
            $this->mustOne($n);

            $snap = $this->reports->snapshot($id);
            $rev = (int)$this->db->value('SELECT COALESCE(MAX(revision_no), 0) + 1 FROM report_revisions WHERE report_id = ?', [$id]);
            $this->db->run(
                'INSERT INTO report_revisions (report_id, revision_no, content_hash, snapshot, ip_address, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $rev, $hash, json_encode($snap, JSON_UNESCAPED_UNICODE), $_SERVER['REMOTE_ADDR'] ?? null, $user['id']]
            );
            $this->log($id, 'submit', $r['status'], 'submitted', (int)$user['id'], $hash);
        });
    }

    private function checkComplete(array $r): void
    {
        $missing = [];
        if (!$r['arrived_at'] || !$r['finished_at']) {
            $missing[] = 'وقت الوصول والانتهاء';
        }
        if ($r['report_type'] === 'maintenance') {
            if (!$r['fault_type_id'] && !$r['fault_type_other']) {
                $missing[] = 'نوع العطل';
            }
            if (!$r['visit_result_id']) {
                $missing[] = 'نتيجة الزيارة';
            }
        }
        if (!$this->db->value('SELECT 1 FROM report_participants WHERE report_id = ? LIMIT 1', [$r['id']])) {
            $missing[] = 'فريق الزيارة';
        }
        if ($r['report_type'] === 'inventory' && !$this->db->value('SELECT 1 FROM report_items WHERE report_id = ? LIMIT 1', [$r['id']])) {
            $missing[] = 'بنود الحصر';
        }
        if ($missing) {
            throw new UserError('أكمل قبل الإرسال: ' . implode('، ', $missing) . '.');
        }
    }

    // ---------------- مدير الشعبة ----------------

    public function sectionApprove(array $user, int $id): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$this->access->canSectionReview($user, $r)) {
            throw new UserError('ليست لديك صلاحية اعتماد هذا التقرير.');
        }
        $this->db->transaction(function () use ($user, $r, $id) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'section_approved', section_approved_by = ?, section_approved_at = NOW(),
                        reviewed_by = ?, reviewed_at = NOW(), version = version + 1
                 WHERE id = ? AND status = ? AND version = ?",
                [$user['id'], $user['id'], $id, $r['status'], $r['version']]
            ));
            $this->approvalRow($id, 'section', (int)$user['id']);
            $this->log($id, 'section_approve', $r['status'], 'section_approved', (int)$user['id'], $r['content_hash']);
        });
    }

    /** مدير الشعبة يعيد للموظف (من الوارد، أو قبل الإرسال، أو بعد رجوعه من الإدارة) */
    public function returnToEmployee(array $user, int $id, string $note): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$this->access->canSectionReview($user, $r) && !$this->access->canSectionWithdraw($user, $r)) {
            throw new UserError('ليست لديك صلاحية إعادة هذا التقرير.');
        }
        $note = $this->requireNote($note);
        $this->db->transaction(function () use ($user, $r, $id, $note) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'returned', section_approved_by = NULL, section_approved_at = NULL,
                        reviewed_by = ?, reviewed_at = NOW(), review_note = ?, version = version + 1
                 WHERE id = ? AND status = ? AND version = ?",
                [$user['id'], $note, $id, $r['status'], $r['version']]
            ));
            $this->log($id, 'return', $r['status'], 'returned', (int)$user['id'], $r['content_hash'], $note);
        });
    }

    /** إرسال كل ما اعتمدته الشعبة في دفعة واحدة. $userId = null للإرسال التلقائي */
    public function sendBatch(int $unitId, string $trigger, ?int $userId, ?string $from = null, ?string $to = null): ?int
    {
        return $this->db->transaction(function () use ($unitId, $trigger, $userId, $from, $to) {
            $ids = array_column($this->db->all(
                "SELECT id FROM reports WHERE org_unit_id = ? AND status = 'section_approved' AND deleted_at IS NULL FOR UPDATE",
                [$unitId]
            ), 'id');
            if (!$ids) {
                return null;
            }
            $batchId = $this->db->insert(
                'INSERT INTO report_batches (org_unit_id, trigger_type, period_from, period_to, sent_by, reports_count)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$unitId, $trigger, $from, $to, $userId, count($ids)]
            );
            foreach ($ids as $id) {
                $hash = $this->db->value('SELECT content_hash FROM reports WHERE id = ?', [$id]);
                $this->mustOne($this->db->exec(
                    "UPDATE reports SET status = 'forwarded', batch_id = ?, version = version + 1
                     WHERE id = ? AND status = 'section_approved'",
                    [$batchId, $id]
                ));
                $this->log((int)$id, 'forward', 'section_approved', 'forwarded', $userId, $hash, null, $batchId);
            }
            return $batchId;
        });
    }

    /**
     * يُستدعى من scripts/send-batches.php (cron كل ساعة).
     * الموعد موحّد لكل الشعب: batch_frequency (weekly | monthly | manual)، batch_weekday، batch_time.
     */
    public function sendDueBatches(array $settings, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $freq = $settings['batch_frequency'] ?? 'manual';
        if ($freq === 'manual' || $now->format('H:i') < ($settings['batch_time'] ?? '14:00')) {
            return [];
        }
        if ($freq === 'weekly') {
            if (strtolower($now->format('D')) !== ($settings['batch_weekday'] ?? 'thu')) {
                return [];
            }
            $from = $now->modify('-6 days')->format('Y-m-d');
        } else {                                                   // monthly: آخر يوم في الشهر
            if ($now->format('Y-m-d') !== $now->format('Y-m-t')) {
                return [];
            }
            $from = $now->format('Y-m-01');
        }
        $to = $now->format('Y-m-d');

        $sent = [];
        foreach ($this->db->all("SELECT id FROM org_units WHERE unit_type = 'section' AND is_active = 1") as $u) {
            $done = $this->db->value(
                'SELECT 1 FROM report_batches WHERE org_unit_id = ? AND trigger_type = ? AND period_to = ?',
                [$u['id'], $freq, $to]
            );
            if (!$done && ($b = $this->sendBatch((int)$u['id'], $freq, null, $from, $to))) {
                $sent[] = $b;
            }
        }
        return $sent;
    }

    // ---------------- مدير الإدارة ----------------

    public function approve(array $user, int $id): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$this->access->canDepartmentReview($user, $r)) {
            throw new UserError('ليست لديك صلاحية الاعتماد النهائي لهذا التقرير.');
        }
        $this->db->transaction(function () use ($user, $r, $id) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = NULL, version = version + 1
                 WHERE id = ? AND status = 'forwarded' AND version = ?",
                [$user['id'], $id, $r['version']]
            ));
            $this->approvalRow($id, 'department', (int)$user['id']);
            $this->log($id, 'approve', 'forwarded', 'approved', (int)$user['id'], $r['content_hash'], null, (int)$r['batch_id']);
        });
    }

    /** اعتماد كل تقارير الدفعة التي يحق له اعتمادها */
    public function approveAll(array $user, int $batchId): int
    {
        $count = 0;
        foreach ($this->db->all("SELECT id FROM reports WHERE batch_id = ? AND status = 'forwarded'", [$batchId]) as $row) {
            $r = $this->reports->findOrFail((int)$row['id']);
            if ($this->access->canDepartmentReview($user, $r)) {
                $this->approve($user, (int)$row['id']);
                $count++;
            }
        }
        return $count;
    }

    /** مدير الإدارة يعيد التقرير لمدير الشعبة (لا للموظف) */
    public function returnToSection(array $user, int $id, string $note): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$this->access->canDepartmentReview($user, $r)) {
            throw new UserError('ليست لديك صلاحية إعادة هذا التقرير.');
        }
        $note = $this->requireNote($note);
        $this->db->transaction(function () use ($user, $r, $id, $note) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'returned_to_section', section_approved_by = NULL, section_approved_at = NULL,
                        reviewed_by = ?, reviewed_at = NOW(), review_note = ?, version = version + 1
                 WHERE id = ? AND status = 'forwarded' AND version = ?",
                [$user['id'], $note, $id, $r['version']]
            ));
            $this->log($id, 'return_to_section', 'forwarded', 'returned_to_section', (int)$user['id'], $r['content_hash'], $note, (int)$r['batch_id']);
        });
    }

    /** الإلغاء: مدير الشعبة في مرحلته، أو مدير الإدارة في مرحلته */
    public function cancel(array $user, int $id, string $note): void
    {
        $r = $this->reports->findOrFail($id);
        $ok = $this->access->canSectionReview($user, $r) || $this->access->canSectionWithdraw($user, $r)
           || $this->access->canDepartmentReview($user, $r);
        if (!$ok) {
            throw new UserError('ليست لديك صلاحية إلغاء هذا التقرير.');
        }
        $note = $this->requireNote($note);
        $this->db->transaction(function () use ($user, $r, $id, $note) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'cancelled', reviewed_by = ?, reviewed_at = NOW(), review_note = ?, version = version + 1
                 WHERE id = ? AND status = ? AND version = ?",
                [$user['id'], $note, $id, $r['status'], $r['version']]
            ));
            $this->log($id, 'cancel', $r['status'], 'cancelled', (int)$user['id'], $r['content_hash'], $note);
        });
    }

    // ---------------- الأدمن ----------------

    /** إعادة فتح تقرير معتمد: يلغي الاعتماد (يبقى في السجل) ويعود للموظف ليعدّل ويرسل من جديد */
    public function reopen(array $admin, int $id, string $note): void
    {
        $r = $this->reports->findOrFail($id);
        if (!$admin['is_admin'] || $r['status'] !== 'approved') {
            throw new UserError('إعادة الفتح للتقرير المعتمد فقط، ومن مدير النظام.');
        }
        if ((int)$r['created_by'] === (int)$admin['id']) {
            throw new UserError('لا يمكنك إعادة فتح تقرير أنت مرسله.');
        }
        $note = $this->requireNote($note);
        $this->db->transaction(function () use ($admin, $r, $id, $note) {
            $this->mustOne($this->db->exec(
                "UPDATE reports SET status = 'returned', section_approved_by = NULL, section_approved_at = NULL,
                        reviewed_by = ?, reviewed_at = NOW(), review_note = ?, version = version + 1
                 WHERE id = ? AND status = 'approved'",
                [$admin['id'], 'إعادة فتح من مدير النظام: ' . $note, $id]
            ));
            $this->log($id, 'reopen', 'approved', 'returned', (int)$admin['id'], $r['content_hash'], $note);
        });
    }

    // ---------------- مساعدات ----------------

    /** يتحقق أن بيانات التقرير المعتمد لم تتغير منذ الاعتماد */
    public function verify(int $id): ?bool
    {
        $a = $this->db->one("SELECT content_hash FROM report_approvals WHERE report_id = ? AND level = 'department' ORDER BY id DESC LIMIT 1", [$id]);
        return $a ? hash_equals($a['content_hash'], $this->reports->hash($id)) : null;
    }

    private function approvalRow(int $id, string $level, int $userId): void
    {
        $snap = json_encode($this->reports->snapshot($id), JSON_UNESCAPED_UNICODE);
        $this->db->run(
            'INSERT INTO report_approvals (report_id, report_version, level, approved_by, content_hash, snapshot, snapshot_sha256)
             SELECT id, version, ?, ?, content_hash, ?, ? FROM reports WHERE id = ?',
            [$level, $userId, $snap, hash('sha256', $snap), $id]
        );
    }

    private function log(int $id, string $action, string $from, string $to, ?int $userId, ?string $hash,
                         ?string $note = null, ?int $batchId = null): void
    {
        $this->db->run(
            'INSERT INTO report_status_log (report_id, action, from_status, to_status, user_id, content_hash, note, batch_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $action, $from, $to, $userId, $hash, $note, $batchId ?: null]
        );
    }

    private function requireNote(string $note): string
    {
        $note = trim($note);
        if ($note === '') {
            throw new UserError('اكتب السبب أو الملاحظة.');
        }
        return mb_substr($note, 0, 2000);
    }

    private function mustOne(int $n): void
    {
        if ($n !== 1) {
            throw new UserError('التقرير تغيّر قبل قليل. أعد تحميل الصفحة وحاول مرة أخرى.');
        }
    }
}
