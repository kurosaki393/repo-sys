<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;

/**
 * من يرى ومن يعدّل ومن يعتمد.
 * مدير الشعبة = مدير وحدة التقرير نفسها، مدير الإدارة = مدير الوحدة الأب.
 */
final class AccessPolicy
{
    public function __construct(private Db $db)
    {
    }

    /** الوحدات التي يديرها المستخدم: [unit_id => ['type' => section|department, 'name' => ...]] */
    public function managedUnits(int $userId): array
    {
        $rows = $this->db->all(
            'SELECT u.id, u.unit_type, u.name FROM org_unit_managers m
             JOIN org_units u ON u.id = m.org_unit_id
             WHERE m.user_id = ? AND u.is_active = 1 ORDER BY u.sort_order, u.name',
            [$userId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['id']] = ['type' => $r['unit_type'], 'name' => $r['name']];
        }
        return $out;
    }

    public function isSectionManager(array $user, array $report): bool
    {
        return isset($user['managed_units'][(int)$report['org_unit_id']]);
    }

    public function isDepartmentManager(array $user, array $report): bool
    {
        return $report['unit_parent_id'] !== null && isset($user['managed_units'][(int)$report['unit_parent_id']]);
    }

    public function canView(array $user, array $report): bool
    {
        return (int)$report['created_by'] === (int)$user['id']
            || $user['is_admin']
            || $this->isSectionManager($user, $report)
            || $this->isDepartmentManager($user, $report);
    }

    public function canEdit(array $user, array $report): bool
    {
        return (int)$report['created_by'] === (int)$user['id']
            && in_array($report['status'], ['draft', 'returned'], true);
    }

    /** المرحلة الأولى: الوارد من الموظف أو الراجع من الإدارة */
    public function canSectionReview(array $user, array $report): bool
    {
        return in_array($report['status'], ['submitted', 'returned_to_section'], true)
            && $this->isSectionManager($user, $report)
            && (int)$report['created_by'] !== (int)$user['id'];
    }

    /** سحب تقرير معتمد من الشعبة قبل إرساله في الدفعة */
    public function canSectionWithdraw(array $user, array $report): bool
    {
        return $report['status'] === 'section_approved' && $this->isSectionManager($user, $report);
    }

    /** المرحلة الثانية: شخص غير مرسل التقرير وغير من اعتمده في الشعبة */
    public function canDepartmentReview(array $user, array $report): bool
    {
        return $report['status'] === 'forwarded'
            && $this->isDepartmentManager($user, $report)
            && (int)$report['created_by'] !== (int)$user['id']
            && (int)$report['section_approved_by'] !== (int)$user['id'];
    }
}
