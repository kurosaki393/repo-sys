<?php
declare(strict_types=1);

/**
 * يرسل دفعات الشعب إلى مدير الإدارة في الموعد الموحّد (من شاشة الإعدادات).
 * يُشغَّل كل ساعة من "جدولة المهام" في ويندوز:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\projects\reports-system\scripts\send-batches.php
 * تشغيله أكثر من مرة في نفس اليوم آمن: لا يكرر الدفعة.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$app = require __DIR__ . '/../app/bootstrap.php';
$c = $app->getContainer();
$settings = $c->get(App\Services\LookupService::class)->settings();
$sent = $c->get(App\Services\WorkflowService::class)->sendDueBatches($settings);
echo date('Y-m-d H:i') . ' — ' . ($sent ? 'أُرسلت الدفعات: ' . implode(', ', $sent) : 'لا شيء للإرسال الآن') . "\n";
