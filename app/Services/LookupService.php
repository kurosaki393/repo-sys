<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\UserError;

/** القوائم المنسدلة، وإعدادات النظام، والإحصاءات */
final class LookupService
{
    /**
     * إعداد كل قائمة في لوحة الأدمن (شاشة واحدة لكل القوائم).
     * parent: القائمة الأب إن وجدت. extra: حقول إضافية (اسم => نوع).
     */
    public const LISTS = [
        'org_units'               => ['title' => 'الإدارة والشعب', 'parent' => ['org_units', 'parent_id', 'الإدارة'], 'extra' => []],
        'regions'                 => ['title' => 'المناطق', 'parent' => null, 'extra' => []],
        'cities'                  => ['title' => 'المدن', 'parent' => ['regions', 'region_id', 'المنطقة'], 'extra' => []],
        'beneficiary_departments' => ['title' => 'الجهات المستفيدة', 'parent' => null, 'extra' => []],
        'beneficiary_sections'    => ['title' => 'أقسام الجهات', 'parent' => ['beneficiary_departments', 'department_id', 'الجهة'], 'extra' => []],
        'fault_types'             => ['title' => 'أنواع الأعطال', 'parent' => null, 'extra' => []],
        'visit_results'           => ['title' => 'نتائج الزيارة', 'parent' => null, 'extra' => ['is_no_fault' => 'لا يوجد عطل']],
    ];

    public function __construct(private Db $db)
    {
    }

    /** العناصر الفعّالة + العنصر المختار حالياً حتى لو عُطّل [R-12] */
    public function options(string $table, ?int $selected = null, ?string $where = null): array
    {
        $this->assertList($table);
        $sql = "SELECT * FROM {$table} WHERE (is_active = 1" . ($where ? " AND {$where}" : '') . ')'
             . ($selected ? ' OR id = ' . (int)$selected : '')
             . ' ORDER BY sort_order, name';
        return $this->db->all($sql);
    }

    /** كل ما يحتاجه نموذج التقرير */
    public function formLists(array $report = []): array
    {
        return [
            'beneficiary_departments' => $this->options('beneficiary_departments', $this->int($report['beneficiary_department_id'] ?? null)),
            'beneficiary_sections'    => $this->options('beneficiary_sections', $this->int($report['beneficiary_section_id'] ?? null)),
            'cities'                  => $this->options('cities', $this->int($report['city_id'] ?? null)),
            'fault_types'             => $this->options('fault_types', $this->int($report['fault_type_id'] ?? null)),
            'visit_results'           => $this->options('visit_results', $this->int($report['visit_result_id'] ?? null)),
        ];
    }

    public function sections(): array
    {
        return $this->db->all(
            "SELECT s.*, d.name AS department_name FROM org_units s JOIN org_units d ON d.id = s.parent_id
             WHERE s.unit_type = 'section' ORDER BY d.sort_order, s.sort_order, s.name"
        );
    }

    public function allUnits(): array
    {
        return $this->db->all(
            "SELECT u.*, p.name AS parent_name FROM org_units u LEFT JOIN org_units p ON p.id = u.parent_id
             ORDER BY COALESCE(p.sort_order, u.sort_order), COALESCE(u.parent_id, u.id), u.parent_id IS NOT NULL, u.sort_order, u.name"
        );
    }

    /** للوحة الأدمن: كل العناصر مع اسم الأب */
    public function listItems(string $table): array
    {
        $cfg = $this->assertList($table);
        if ($table === 'org_units') {
            return $this->allUnits();
        }
        if ($cfg['parent']) {
            [$pt, $fk] = $cfg['parent'];
            return $this->db->all("SELECT t.*, p.name AS parent_name FROM {$table} t JOIN {$pt} p ON p.id = t.{$fk}
                                   ORDER BY p.sort_order, p.name, t.sort_order, t.name");
        }
        return $this->db->all("SELECT * FROM {$table} ORDER BY sort_order, name");
    }

    public function parentOptions(string $table): array
    {
        $cfg = $this->assertList($table);
        if (!$cfg['parent']) {
            return [];
        }
        if ($table === 'org_units') {
            return $this->db->all("SELECT id, name FROM org_units WHERE unit_type = 'department' ORDER BY sort_order, name");
        }
        return $this->db->all("SELECT id, name FROM {$cfg['parent'][0]} ORDER BY sort_order, name");
    }

    /** إضافة أو تعديل عنصر. لا حذف: التعطيل بـ is_active [R-12] */
    public function save(string $table, array $in): int
    {
        $cfg = $this->assertList($table);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new UserError('الاسم مطلوب.');
        }
        $data = [
            'name'       => $name,
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active'  => empty($in['is_active']) ? 0 : 1,
        ];
        if ($cfg['parent']) {
            $fk = $cfg['parent'][1];
            $data[$fk] = $this->int($in[$fk] ?? null);
            if ($table !== 'org_units' && !$data[$fk]) {
                throw new UserError('اختر ' . $cfg['parent'][2] . '.');
            }
        }
        if ($table === 'org_units') {
            $data['unit_type'] = $data['parent_id'] ? 'section' : 'department';
        }
        foreach ($cfg['extra'] as $col => $label) {
            $data[$col] = empty($in[$col]) ? 0 : 1;
        }

        $id = $this->int($in['id'] ?? null);
        try {
            if ($id) {
                $set = implode(', ', array_map(fn ($c) => "{$c} = ?", array_keys($data)));
                $this->db->run("UPDATE {$table} SET {$set} WHERE id = ?", [...array_values($data), $id]);
                return $id;
            }
            $cols = implode(', ', array_keys($data));
            $qs = implode(', ', array_fill(0, count($data), '?'));
            return $this->db->insert("INSERT INTO {$table} ({$cols}) VALUES ({$qs})", array_values($data));
        } catch (\PDOException $e) {
            if ($e->errorInfo[1] ?? null) {
                if ((int)$e->errorInfo[1] === 1062) {
                    throw new UserError('الاسم موجود مسبقاً.');
                }
                if ((int)$e->errorInfo[1] === 4025) {
                    throw new UserError('قيمة غير صالحة (الشعبة يجب أن تتبع إدارة).');
                }
            }
            throw $e;
        }
    }

    // ---------------- الإعدادات ----------------

    public function settings(): array
    {
        $rows = $this->db->all('SELECT setting_key, setting_value FROM settings');
        return array_column($rows, 'setting_value', 'setting_key');
    }

    public function saveSetting(string $key, string $value, int $userId): void
    {
        $this->db->run(
            'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
            [$key, $value, $userId]
        );
    }

    // ---------------- الإحصاءات (المعتمد فقط) ----------------

    public function stats(): array
    {
        return [
            'by_department' => $this->db->all('SELECT * FROM v_monthly_by_department ORDER BY month DESC, reports DESC LIMIT 50'),
            'by_unit'       => $this->db->all('SELECT * FROM v_monthly_by_unit ORDER BY month DESC, reports DESC LIMIT 50'),
            'other_faults'  => $this->db->all('SELECT * FROM v_other_faults ORDER BY times DESC LIMIT 20'),
        ];
    }

    private function assertList(string $table): array
    {
        if (!isset(self::LISTS[$table])) {
            throw new UserError('قائمة غير معروفة.');
        }
        return self::LISTS[$table];
    }

    private function int(mixed $v): ?int
    {
        return ($v === null || $v === '') ? null : (int)$v;
    }
}
