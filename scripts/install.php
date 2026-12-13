<?php
declare(strict_types=1);

/**
 * التثبيت الأول (بعد استيراد database/schema.sql):
 *   C:\xampp\php\php.exe scripts\install.php
 *   C:\xampp\php\php.exe scripts\install.php --demo    (يضيف بيانات تجريبية للتجربة)
 * ينشئ الإدارة وشعبها وحساب مدير النظام الأول (يُطلب منه تغيير كلمة المرور عند أول دخول).
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$app = require __DIR__ . '/../app/bootstrap.php';
/** @var App\Db $db */
$db = $app->getContainer()->get(App\Db::class);

function ask(string $q, string $default = ''): string
{
    echo $q . ($default !== '' ? " [{$default}]" : '') . ': ';
    $a = trim((string)fgets(STDIN));
    return $a === '' ? $default : $a;
}

if ($db->value('SELECT COUNT(*) FROM users')) {
    exit("يوجد مستخدمون مسبقاً، التثبيت تم من قبل.\n");
}

$demo = in_array('--demo', $argv, true);
$deptName = $demo ? 'إدارة التشغيل والصيانة' : ask('اسم الإدارة', 'إدارة التشغيل والصيانة');
$sections = $demo ? 'شعبة الشبكات،شعبة الأجهزة' : ask('أسماء الشعب مفصولة بفاصلة', 'شعبة الشبكات،شعبة الأجهزة');
$username = $demo ? 'admin' : ask('اسم مستخدم مدير النظام', 'admin');
$password = $demo ? 'Admin@1234' : ask('كلمة المرور الأولى (8 أحرف، حرف ورقم)', 'Admin@1234');
App\Services\AuthService::checkStrength($password);

$db->transaction(function () use ($db, $deptName, $sections, $username, $password, $demo) {
    $dept = $db->insert("INSERT INTO org_units (unit_type, name) VALUES ('department', ?)", [$deptName]);
    $secIds = [];
    foreach (preg_split('/[,،]/u', $sections, -1, PREG_SPLIT_NO_EMPTY) as $i => $s) {
        $secIds[] = $db->insert("INSERT INTO org_units (parent_id, unit_type, name, sort_order) VALUES (?, 'section', ?, ?)", [$dept, trim($s), $i]);
    }
    $db->run('INSERT INTO users (full_name, username, password_hash, is_admin, must_change_password) VALUES (?, ?, ?, 1, 1)',
        ['مدير النظام', $username, password_hash($password, PASSWORD_DEFAULT)]);

    if ($demo) {
        $pw = password_hash('Pass@1234', PASSWORD_DEFAULT);
        $add = fn ($name, $user, $rank, $unit) => $db->insert(
            'INSERT INTO users (full_name, username, password_hash, military_rank, org_unit_id, must_change_password) VALUES (?, ?, ?, ?, ?, 0)',
            [$name, $user, $pw, $rank, $unit]);
        $deptMgr = $add('مدير الإدارة (تجريبي)', 'dept', null, $dept);
        $secMgr  = $add('مدير شعبة الشبكات (تجريبي)', 'sec1', null, $secIds[0]);
        $add('رقيب فني (تجريبي)', 'tech1', 'رقيب', $secIds[0]);
        $add('مهندس (تجريبي)', 'eng1', null, $secIds[0]);
        $db->run('INSERT INTO org_unit_managers (org_unit_id, user_id) VALUES (?, ?), (?, ?)', [$dept, $deptMgr, $secIds[0], $secMgr]);
        $db->run("INSERT INTO beneficiary_departments (name) VALUES ('شرطة المنطقة'), ('الدفاع المدني')");
        $db->run("INSERT INTO beneficiary_sections (department_id, name) SELECT id, 'قسم الاتصالات' FROM beneficiary_departments WHERE name = 'شرطة المنطقة'");
        $db->run("UPDATE users SET must_change_password = 0 WHERE username = ?", [$username]);
    }
});

echo "تم التثبيت.\n";
echo "ادخل باسم المستخدم: {$username}\n";
if ($demo) {
    echo "حسابات تجريبية (كلمة المرور Pass@1234): tech1, eng1 (موظفون)، sec1 (مدير الشعبة)، dept (مدير الإدارة)\n";
}
