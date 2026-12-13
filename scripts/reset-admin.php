<?php
declare(strict_types=1);

/**
 * يعيد تعيين حساب مدير النظام مباشرة عبر نفس اتصال النظام (نفس .env ونفس القاعدة).
 *   C:\xampp\php\php.exe C:\xampp\htdocs\projects\reports-system\scripts\reset-admin.php USERNAME PASSWORD
 * إن لم يوجد مدير نظام ينشئه.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
[$_, $user, $pass] = $argv + [null, null, null];
if (!$user || !$pass) {
    exit("الاستخدام: php scripts/reset-admin.php USERNAME PASSWORD\n");
}
$app = require __DIR__ . '/../app/bootstrap.php';
/** @var App\Db $db */
$db = $app->getContainer()->get(App\Db::class);

echo 'القاعدة: ' . $db->value('SELECT DATABASE()') . "\n";
$hash = password_hash($pass, PASSWORD_DEFAULT);
$id = $db->value('SELECT id FROM users WHERE username = ?', [$user])
   ?? $db->value('SELECT id FROM users WHERE is_admin = 1 ORDER BY id LIMIT 1');

if ($id) {
    $db->run('UPDATE users SET username = ?, password_hash = ?, is_admin = 1, is_active = 1, must_change_password = 0,
              failed_logins = 0, locked_until = NULL WHERE id = ?', [$user, $hash, $id]);
    echo "عُدّل الحساب رقم {$id}.\n";
} else {
    $id = $db->insert("INSERT INTO users (full_name, username, password_hash, is_admin, must_change_password) VALUES ('مدير النظام', ?, ?, 1, 0)", [$user, $hash]);
    echo "لم يوجد مدير نظام، فأُنشئ الحساب رقم {$id}.\n";
}
$row = $db->one('SELECT username, is_admin, is_active, password_hash FROM users WHERE id = ?', [$id]);
echo 'التحقق: ' . (password_verify($pass, $row['password_hash']) ? 'كلمة المرور صحيحة ✓' : 'فشل ✗') . "\n";
echo "ادخل الآن باسم المستخدم: {$row['username']}\n";
