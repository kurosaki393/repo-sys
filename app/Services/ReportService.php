<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\UserError;

/**
 * حفظ التقرير بكل أجزائه (الفريق، بنود الحصر، البلاغات) وبصمة المحتوى.
 * قاعدة مهمة: أي تعديل على جزء تابع يمر عبر refreshHash() التي تحدّث reports في نفس الـ transaction،
 * فإن كان التقرير معتمداً يرفضها الـ Trigger في القاعدة.
 */
final class ReportService
{
    public const TYPES = ['maintenance', 'inventory', 'site_visit'];
    public const CATEGORIES = ['military' => 'عسكري', 'technician' => 'فني', 'engineer' => 'مهندس', 'other' => 'أخرى'];
    public const CONDITIONS = ['working' => 'يعمل', 'faulty' => 'معطّل', 'scrap' => 'تالف', 'unknown' => 'غير محدد'];

    public function __construct(private Db $db, private AccessPolicy $access)
    {
    }

    // ---------------- القراءة ----------------

    public function find(int $id): ?array
    {
        return $this->db->one(
            'SELECT r.*, ou.name AS unit_name, ou.parent_id AS unit_parent_id,
                    cu.full_name AS creator_name, cu.military_rank AS creator_rank,
                    bd.name AS beneficiary_department, bs.name AS beneficiary_section, c.name AS city,
                    ft.name AS fault_type, vr.name AS visit_result,
                    sa.full_name AS section_approver, rv.full_name AS reviewer
             FROM reports r
             JOIN org_units ou ON ou.id = r.org_unit_id
             JOIN users cu ON cu.id = r.created_by
             JOIN beneficiary_departments bd ON bd.id = r.beneficiary_department_id
             LEFT JOIN beneficiary_sections bs ON bs.id = r.beneficiary_section_id
             JOIN cities c ON c.id = r.city_id
             LEFT JOIN fault_types ft ON ft.id = r.fault_type_id
             LEFT JOIN visit_results vr ON vr.id = r.visit_result_id
             LEFT JOIN users sa ON sa.id = r.section_approved_by
             LEFT JOIN users rv ON rv.id = r.reviewed_by
             WHERE r.id = ? AND r.deleted_at IS NULL',
            [$id]
        );
    }

    public function findOrFail(int $id): array
    {
        return $this->find($id) ?? throw new UserError('التقرير غير موجود.');
    }

    public function children(int $id): array
    {
        return [
            'participants' => $this->db->all('SELECT * FROM report_participants WHERE report_id = ? ORDER BY line_no', [$id]),
            'items'        => $this->db->all('SELECT * FROM report_items WHERE report_id = ? ORDER BY line_no', [$id]),
            'tickets'      => $this->db->all('SELECT t.* FROM report_tickets rt JOIN tickets t ON t.id = rt.ticket_id
                                              WHERE rt.report_id = ? ORDER BY t.ticket_no', [$id]),
            'photos'       => $this->db->all('SELECT * FROM report_attachments WHERE report_id = ? AND deleted_at IS NULL
                                              ORDER BY id', [$id]),
            'log'          => $this->db->all('SELECT l.*, u.full_name FROM report_status_log l LEFT JOIN users u ON u.id = l.user_id
                                              WHERE l.report_id = ? ORDER BY l.id', [$id]),
            'approvals'    => $this->db->all('SELECT a.id, a.level, a.approved_at, a.content_hash, u.full_name
                                              FROM report_approvals a JOIN users u ON u.id = a.approved_by
                                              WHERE a.report_id = ? ORDER BY a.id', [$id]),
        ];
    }

    /** تقارير المرسل */
    public function mine(int $userId, ?string $status = null): array
    {
        $sql = 'SELECT r.id, r.report_no, r.report_type, r.status, r.arrived_at, r.updated_at, bd.name AS beneficiary_department
                FROM reports r JOIN beneficiary_departments bd ON bd.id = r.beneficiary_department_id
                WHERE r.created_by = ? AND r.deleted_at IS NULL';
        $params = [$userId];
        if ($status) {
            $sql .= ' AND r.status = ?';
            $params[] = $status;
        }
        return $this->db->all($sql . ' ORDER BY r.updated_at DESC LIMIT 300', $params);
    }

    // ---------------- الحفظ ----------------

    /** إنشاء ($id = null) أو تعديل مسودة/تقرير مُعاد. يعيد رقم التقرير الداخلي */
    public function save(array $user, ?int $id, array $in): int
    {
        $f = $this->normalize($in);

        if ($id) {
            $report = $this->findOrFail($id);
            if (!$this->access->canEdit($user, $report)) {
                throw new UserError('لا يمكن تعديل هذا التقرير الآن.');
            }
        } else {
            $unit = $this->db->one('SELECT id, unit_type FROM org_units WHERE id = ?', [$user['org_unit_id']]);
            if (!$unit || $unit['unit_type'] !== 'section') {
                throw new UserError('حسابك غير مرتبط بشعبة. اطلب من مدير النظام ربطه بشعبتك.');
            }
            $f['org_unit_id'] = (int)$unit['id'];
        }

        $participants = $this->normalizeParticipants($in);
        $items = $f['report_type'] === 'inventory' ? $this->normalizeItems($in) : [];
        $tickets = $this->parseTickets((string)($in['tickets'] ?? ''));

        return $this->db->transaction(function () use ($user, $id, $f, $in, $participants, $items, $tickets) {
            $cols = ['report_type', 'beneficiary_department_id', 'beneficiary_section_id', 'city_id', 'location_details',
                     'description', 'fault_type_id', 'fault_type_other', 'visit_result_id', 'action_taken',
                     'arrived_at', 'finished_at', 'beneficiary_rep_name', 'beneficiary_rep_rank'];

            if (!$id) {
                $uuid = preg_match('/^[0-9a-f-]{36}$/', (string)($in['uuid'] ?? '')) ? $in['uuid'] : self::uuid();
                // الضغط المزدوج على "حفظ" لا يكرر التقرير [R-17]
                $existing = $this->db->value('SELECT id FROM reports WHERE uuid = ?', [$uuid]);
                if ($existing) {
                    return (int)$existing;
                }
                $all = ['uuid' => $uuid, 'created_by' => $user['id'], 'org_unit_id' => $f['org_unit_id']]
                     + array_intersect_key($f, array_flip($cols));
                $id = $this->db->insert(
                    'INSERT INTO reports (' . implode(', ', array_keys($all)) . ') VALUES ('
                    . implode(', ', array_fill(0, count($all), '?')) . ')',
                    array_values($all)
                );
            } else {
                $set = implode(', ', array_map(fn ($c) => "{$c} = ?", $cols));
                $n = $this->db->exec(
                    "UPDATE reports SET {$set}, version = version + 1
                     WHERE id = ? AND version = ? AND created_by = ? AND status IN ('draft','returned')",
                    [...array_map(fn ($c) => $f[$c], $cols), $id, (int)($in['version'] ?? 0), $user['id']]
                );
                if ($n !== 1) {
                    throw new UserError('التقرير تغيّر من شاشة أخرى. أعد فتحه وحاول مرة أخرى.');
                }
            }

            $this->db->run('DELETE FROM report_participants WHERE report_id = ?', [$id]);
            foreach ($participants as $i => $p) {
                $this->db->run(
                    'INSERT INTO report_participants (report_id, line_no, full_name, staff_category, military_rank) VALUES (?, ?, ?, ?, ?)',
                    [$id, $i + 1, $p['full_name'], $p['staff_category'], $p['military_rank']]
                );
            }

            $this->db->run('DELETE FROM report_items WHERE report_id = ?', [$id]);
            foreach ($items as $i => $it) {
                $this->db->run(
                    'INSERT INTO report_items (report_id, line_no, item_name, brand_model, serial_no, asset_tag, quantity, item_condition, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $i + 1, $it['item_name'], $it['brand_model'], $it['serial_no'], $it['asset_tag'],
                     $it['quantity'], $it['item_condition'], $it['notes']]
                );
            }

            $this->db->run('DELETE FROM report_tickets WHERE report_id = ?', [$id]);
            foreach ($tickets as $no) {
                $tid = $this->ticketId($no, (int)$user['id'], $f);
                $this->db->run('INSERT IGNORE INTO report_tickets (report_id, ticket_id) VALUES (?, ?)', [$id, $tid]);
            }

            $this->refreshHash($id);
            return $id;
        });
    }

    public function deleteDraft(array $user, int $id): void
    {
        $n = $this->db->exec(
            "UPDATE reports SET deleted_at = NOW() WHERE id = ? AND created_by = ? AND status = 'draft' AND deleted_at IS NULL",
            [$id, $user['id']]
        );
        if ($n !== 1) {
            throw new UserError('يمكن حذف المسودة فقط.');
        }
    }

    // ---------------- البصمة واللقطة ----------------

    /**
     * بصمة المحتوى: sha256 لـ JSON مرتب من حقول التقرير والفريق والبنود والبلاغات وبصمات الصور.
     * لا تدخل فيها الحالة ولا التواريخ الإدارية.
     */
    public function hash(int $id): string
    {
        $r = $this->db->one('SELECT * FROM reports WHERE id = ?', [$id]);
        $data = [
            'report' => array_intersect_key($r, array_flip([
                'uuid', 'report_type', 'created_by', 'org_unit_id', 'beneficiary_department_id', 'beneficiary_section_id',
                'city_id', 'location_details', 'description', 'fault_type_id', 'fault_type_other', 'visit_result_id',
                'action_taken', 'arrived_at', 'finished_at', 'beneficiary_rep_name', 'beneficiary_rep_rank',
            ])),
            'participants' => $this->db->all('SELECT line_no, full_name, staff_category, military_rank
                                              FROM report_participants WHERE report_id = ? ORDER BY line_no', [$id]),
            'items' => $this->db->all('SELECT line_no, item_name, brand_model, serial_no, asset_tag, quantity, item_condition, notes
                                       FROM report_items WHERE report_id = ? ORDER BY line_no', [$id]),
            'tickets' => $this->db->all('SELECT t.ticket_no FROM report_tickets rt JOIN tickets t ON t.id = rt.ticket_id
                                         WHERE rt.report_id = ? ORDER BY t.ticket_no', [$id]),
            'photos' => $this->db->all('SELECT sha256 FROM report_attachments WHERE report_id = ? AND deleted_at IS NULL
                                        ORDER BY sha256', [$id]),
        ];
        array_walk_recursive($data, function (&$v) {
            $v = $v === null ? null : (string)$v;      // نفس النتيجة مهما كان نوع القيمة من PDO
        });
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** يحدّث البصمة ويلمس التقرير (version + 1)؛ يفشل في القاعدة إن كان معتمداً */
    public function refreshHash(int $id): void
    {
        $this->db->run('UPDATE reports SET content_hash = ?, version = version + 1 WHERE id = ?', [$this->hash($id), $id]);
    }

    /** لقطة كاملة بالأسماء (للنسخ عند الإرسال وللاعتماد) */
    public function snapshot(int $id): array
    {
        $r = $this->findOrFail($id);
        $c = $this->children($id);
        unset($c['log'], $c['approvals']);
        return ['report' => $r, 'content_hash' => $r['content_hash']] + $c;
    }

    // ---------------- البلاغات ----------------

    public function searchTickets(string $q): array
    {
        return $this->db->all(
            "SELECT ticket_no, subject, status FROM tickets WHERE ticket_no LIKE ? ORDER BY created_at DESC LIMIT 10",
            [str_replace(['%', '_'], ['\%', '\_'], trim($q)) . '%']
        );
    }

    /** يقبل أرقاماً مفصولة بفاصلة أو مسافة أو سطر جديد */
    public function parseTickets(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,،;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $no) {
            if (mb_strlen($no) > 30) {
                throw new UserError("رقم البلاغ طويل جداً: {$no}");
            }
            $out[$no] = $no;
        }
        return array_values($out);
    }

    private function ticketId(string $no, int $userId, array $f): int
    {
        $id = $this->db->value('SELECT id FROM tickets WHERE ticket_no = ?', [$no]);
        if ($id) {
            return (int)$id;
        }
        $this->db->run(
            "INSERT IGNORE INTO tickets (ticket_no, source, beneficiary_department_id, city_id, created_by) VALUES (?, 'manual', ?, ?, ?)",
            [$no, $f['beneficiary_department_id'], $f['city_id'], $userId]
        );
        return (int)$this->db->value('SELECT id FROM tickets WHERE ticket_no = ?', [$no]);
    }

    // ---------------- تنظيف المدخلات ----------------

    private function normalize(array $in): array
    {
        $type = (string)($in['report_type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw new UserError('اختر نوع التقرير.');
        }
        $f = [
            'report_type'               => $type,
            'beneficiary_department_id' => self::intOrNull($in['beneficiary_department_id'] ?? null),
            'beneficiary_section_id'    => self::intOrNull($in['beneficiary_section_id'] ?? null),
            'city_id'                   => self::intOrNull($in['city_id'] ?? null),
            'location_details'          => self::text($in['location_details'] ?? null, 255),
            'description'               => self::text($in['description'] ?? null, 20000),
            'fault_type_id'             => null,
            'fault_type_other'          => null,
            'visit_result_id'           => null,
            'action_taken'              => self::text($in['action_taken'] ?? null, 20000),
            'arrived_at'                => self::dt($in['arrived_at'] ?? null),
            'finished_at'               => self::dt($in['finished_at'] ?? null),
            'beneficiary_rep_name'      => self::text($in['beneficiary_rep_name'] ?? null, 150),
            'beneficiary_rep_rank'      => self::text($in['beneficiary_rep_rank'] ?? null, 50),
        ];
        if (!$f['beneficiary_department_id'] || !$f['city_id'] || $f['description'] === null) {
            throw new UserError('الجهة المستفيدة والمدينة والوصف مطلوبة لحفظ المسودة.');
        }
        if ($f['beneficiary_section_id']) {
            $ok = $this->db->value('SELECT 1 FROM beneficiary_sections WHERE id = ? AND department_id = ?',
                [$f['beneficiary_section_id'], $f['beneficiary_department_id']]);
            if (!$ok) {
                throw new UserError('القسم المختار لا يتبع الجهة المستفيدة.');
            }
        }
        if ($type === 'maintenance') {
            $ft = (string)($in['fault_type_id'] ?? '');
            if ($ft === 'other') {
                $f['fault_type_other'] = self::text($in['fault_type_other'] ?? null, 150);
                if ($f['fault_type_other'] === null) {
                    throw new UserError('اكتب نوع العطل عند اختيار "أخرى".');
                }
            } else {
                $f['fault_type_id'] = self::intOrNull($ft);
            }
            $f['visit_result_id'] = self::intOrNull($in['visit_result_id'] ?? null);
        }
        if ($f['arrived_at'] && $f['finished_at'] && $f['finished_at'] < $f['arrived_at']) {
            throw new UserError('وقت الانتهاء قبل وقت الوصول.');
        }
        return $f;
    }

    private function normalizeParticipants(array $in): array
    {
        $out = [];
        $names = (array)($in['p_name'] ?? []);
        foreach ($names as $i => $name) {
            $name = self::text($name, 150);
            if ($name === null) {
                continue;
            }
            $cat = (string)($in['p_category'][$i] ?? 'other');
            $cat = isset(self::CATEGORIES[$cat]) ? $cat : 'other';
            $rank = self::text($in['p_rank'][$i] ?? null, 50);
            if ($cat === 'military' && $rank === null) {
                throw new UserError("اكتب رتبة العسكري: {$name}");
            }
            $out[] = ['full_name' => $name, 'staff_category' => $cat, 'military_rank' => $rank];
        }
        return $out;
    }

    private function normalizeItems(array $in): array
    {
        $out = [];
        foreach ((array)($in['i_name'] ?? []) as $i => $name) {
            $name = self::text($name, 150);
            if ($name === null) {
                continue;
            }
            $cond = (string)($in['i_condition'][$i] ?? 'unknown');
            $out[] = [
                'item_name'      => $name,
                'brand_model'    => self::text($in['i_model'][$i] ?? null, 150),
                'serial_no'      => self::text($in['i_serial'][$i] ?? null, 100),
                'asset_tag'      => self::text($in['i_asset'][$i] ?? null, 50),
                'quantity'       => max(1, (int)($in['i_qty'][$i] ?? 1)),
                'item_condition' => isset(self::CONDITIONS[$cond]) ? $cond : 'unknown',
                'notes'          => self::text($in['i_notes'][$i] ?? null, 255),
            ];
        }
        return $out;
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function intOrNull(mixed $v): ?int
    {
        return ($v === null || $v === '' || !is_numeric($v)) ? null : (int)$v;
    }

    private static function text(mixed $v, int $max): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        }
        return mb_substr($v, 0, $max);
    }

    private static function dt(mixed $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        }
        $d = \DateTime::createFromFormat('Y-m-d\TH:i', $v) ?: \DateTime::createFromFormat('Y-m-d H:i:s', $v);
        if (!$d) {
            throw new UserError('صيغة التاريخ أو الوقت غير صحيحة.');
        }
        return $d->format('Y-m-d H:i:00');
    }
}
