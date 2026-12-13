<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\UserError;

/** الدخول وكلمات المرور [R-13] */
final class AuthService
{
    public function __construct(private Db $db, private AuditService $audit)
    {
    }

    public function attempt(string $username, string $password): void
    {
        $max  = 5;
        $lock = 15;
        $u = $this->db->one('SELECT * FROM users WHERE username = ?', [trim($username)]);

        if ($u && $u['locked_until'] && strtotime($u['locked_until']) > time()) {
            throw new UserError('الحساب مقفل مؤقتاً بسبب محاولات خاطئة. حاول بعد ' . $lock . ' دقيقة.');
        }
        if (!$u || !$u['is_active'] || !password_verify($password, $u['password_hash'])) {
            if ($u) {
                $this->db->run(
                    'UPDATE users SET failed_logins = failed_logins + 1,
                       locked_until = IF(failed_logins + 1 >= ?, NOW() + INTERVAL ? MINUTE, locked_until)
                     WHERE id = ?',
                    [$max, $lock, $u['id']]
                );
            }
            $this->audit->log($u['id'] ?? null, 'login_failed', 'user', $u['id'] ?? null, [], $username);
            throw new UserError('اسم المستخدم أو كلمة المرور غير صحيحة.');
        }

        $this->db->run('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?', [$u['id']]);
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$u['id'];
        $this->audit->log((int)$u['id'], 'login', 'user', (int)$u['id']);
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public function changePassword(array $user, string $current, string $new, string $confirm): void
    {
        $hash = $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
        if (!password_verify($current, (string)$hash)) {
            throw new UserError('كلمة المرور الحالية غير صحيحة.');
        }
        self::checkStrength($new);
        if ($new !== $confirm) {
            throw new UserError('تأكيد كلمة المرور غير مطابق.');
        }
        $this->db->run(
            'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), $user['id']]
        );
        $this->audit->log((int)$user['id'], 'password_changed', 'user', (int)$user['id']);
    }

    public static function checkStrength(string $p): void
    {
        if (mb_strlen($p) < 8 || !preg_match('/\d/', $p) || !preg_match('/\p{L}/u', $p)) {
            throw new UserError('كلمة المرور يجب أن تكون 8 أحرف على الأقل وفيها حرف ورقم.');
        }
    }
}
