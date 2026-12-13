<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;

/** سجل التدقيق: الدخول، وكل تعديل في لوحة الأدمن */
final class AuditService
{
    public function __construct(private Db $db)
    {
    }

    public function log(?int $userId, string $action, ?string $entity = null, ?int $entityId = null,
                        array $details = [], ?string $username = null): void
    {
        $this->db->run(
            'INSERT INTO audit_log (user_id, username, action, entity, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $username, $action, $entity, $entityId,
             $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
             $_SERVER['REMOTE_ADDR'] ?? null]
        );
    }

    public function latest(int $limit = 200): array
    {
        return $this->db->all(
            'SELECT a.*, u.full_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
             ORDER BY a.id DESC LIMIT ' . (int)$limit
        );
    }
}
