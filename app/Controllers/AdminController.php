<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\LookupService;
use App\Services\WorkflowService;
use App\UserError;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/** لوحة الأدمن: المستخدمون، القوائم، الإعدادات، استيراد البلاغات، إعادة الفتح، سجل التدقيق */
final class AdminController extends Controller
{
    public function __construct(
        Twig $view,
        private Db $db,
        private LookupService $lookups,
        private WorkflowService $workflow,
        private AuditService $audit,
    ) {
        parent::__construct($view);
    }

    // ---------------- المستخدمون ----------------

    public function users(Request $req, Response $res): Response
    {
        $users = $this->db->all(
            "SELECT u.*, ou.name AS unit_name,
                    (SELECT GROUP_CONCAT(x.name SEPARATOR '، ') FROM org_unit_managers m JOIN org_units x ON x.id = m.org_unit_id
                     WHERE m.user_id = u.id) AS manages
             FROM users u LEFT JOIN org_units ou ON ou.id = u.org_unit_id ORDER BY u.is_active DESC, u.full_name"
        );
        return $this->render($res, 'admin/users.twig', ['users' => $users]);
    }

    public function userForm(Request $req, Response $res, array $args): Response
    {
        $u = isset($args['id']) ? $this->db->one('SELECT * FROM users WHERE id = ?', [(int)$args['id']]) : ['is_active' => 1];
        $managed = isset($args['id'])
            ? array_column($this->db->all('SELECT org_unit_id FROM org_unit_managers WHERE user_id = ?', [(int)$args['id']]), 'org_unit_id')
            : [];
        return $this->render($res, 'admin/user_form.twig', ['u' => $u, 'managed' => array_map('intval', $managed),
            'units' => $this->lookups->allUnits(), 'sections' => $this->lookups->sections()]);
    }

    public function saveUser(Request $req, Response $res): Response
    {
        $b = $this->body($req);
        $me = $this->user($req);
        $id = !empty($b['id']) ? (int)$b['id'] : null;
        try {
            $data = [
                'full_name'     => trim((string)($b['full_name'] ?? '')),
                'employee_no'   => trim((string)($b['employee_no'] ?? '')) ?: null,
                'military_rank' => trim((string)($b['military_rank'] ?? '')) ?: null,
                'job_title'     => trim((string)($b['job_title'] ?? '')) ?: null,
                'phone'         => trim((string)($b['phone'] ?? '')) ?: null,
                'org_unit_id'   => !empty($b['org_unit_id']) ? (int)$b['org_unit_id'] : null,
                'username'      => trim((string)($b['username'] ?? '')),
                'is_admin'      => empty($b['is_admin']) ? 0 : 1,
                'is_active'     => empty($b['is_active']) ? 0 : 1,
            ];
            if ($data['full_name'] === '' || !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $data['username'])) {
                throw new UserError('الاسم مطلوب، واسم المستخدم 3 أحرف إنجليزية أو أرقام على الأقل.');
            }
            if ($id === (int)$me['id'] && (!$data['is_admin'] || !$data['is_active'])) {
                throw new UserError('لا يمكنك إلغاء صلاحيتك أو تعطيل حسابك.');
            }
            $password = (string)($b['password'] ?? '');
            if (!$id && $password === '') {
                throw new UserError('كلمة المرور الأولى مطلوب للمستخدم الجديد.');
            }
            if ($password !== '') {
                AuthService::checkStrength($password);
            }
            $units = array_map('intval', (array)($b['managed'] ?? []));

            $id = $this->db->transaction(function () use ($id, $data, $password, $units) {
                if ($id) {
                    $set = implode(', ', array_map(fn ($c) => "{$c} = ?", array_keys($data)));
                    $this->db->run("UPDATE users SET {$set} WHERE id = ?", [...array_values($data), $id]);
                } else {
                    $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                    $id = $this->db->insert('INSERT INTO users (' . implode(', ', array_keys($data)) . ') VALUES ('
                        . implode(', ', array_fill(0, count($data), '?')) . ')', array_values($data));
                    $password = '';
                }
                if ($password !== '') {      // إعادة تعيين: يغيّرها المستخدم عند أول دخول
                    $this->db->run('UPDATE users SET password_hash = ?, must_change_password = 1, failed_logins = 0, locked_until = NULL WHERE id = ?',
                        [password_hash($password, PASSWORD_DEFAULT), $id]);
                }
                $this->db->run('DELETE FROM org_unit_managers WHERE user_id = ?', [$id]);
                foreach ($units as $unit) {
                    $this->db->run('INSERT INTO org_unit_managers (org_unit_id, user_id) VALUES (?, ?)', [$unit, $id]);
                }
                return $id;
            });
            $this->audit->log((int)$me['id'], 'user_saved', 'user', $id, ['username' => $data['username'], 'manages' => $units]);
            $this->flash('success', 'حُفظ المستخدم.');
            return $this->redirect($req, $res, '/admin/users');
        } catch (UserError $e) {
            $this->flash('danger', $e->getMessage());
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $this->flash('danger', 'اسم المستخدم أو الرقم الوظيفي مستخدم مسبقاً.');
        }
        return $this->redirect($req, $res, $id ? "/admin/users/{$id}" : '/admin/users/new');
    }

    // ---------------- القوائم (شاشة واحدة لكل القوائم) ----------------

    public function lookups(Request $req, Response $res, array $args): Response
    {
        $name = $args['name'];
        if (!isset(LookupService::LISTS[$name])) {
            throw new UserError('قائمة غير معروفة.');
        }
        $editId = (int)($req->getQueryParams()['edit'] ?? 0);
        $items = $this->lookups->listItems($name);
        $edit = $editId ? (array_values(array_filter($items, fn ($i) => (int)$i['id'] === $editId))[0] ?? null) : null;
        return $this->render($res, 'admin/lookups.twig', [
            'name' => $name, 'cfg' => LookupService::LISTS[$name], 'lists' => LookupService::LISTS,
            'items' => $items, 'parents' => $this->lookups->parentOptions($name), 'edit' => $edit,
        ]);
    }

    public function saveLookup(Request $req, Response $res, array $args): Response
    {
        $name = $args['name'];
        $b = $this->body($req);
        return $this->attempt($req, $res, function () use ($name, $b, $req) {
            $id = $this->lookups->save($name, $b);
            $this->audit->log((int)$this->user($req)['id'], 'lookup_saved', $name, $id, ['name' => $b['name'] ?? '', 'active' => !empty($b['is_active'])]);
        }, "/admin/lookups/{$name}", "/admin/lookups/{$name}", 'تم الحفظ.');
    }

    // ---------------- الإعدادات ----------------

    public function settings(Request $req, Response $res): Response
    {
        return $this->render($res, 'admin/settings.twig', ['s' => $this->lookups->settings()]);
    }

    public function saveSettings(Request $req, Response $res): Response
    {
        $b = $this->body($req);
        return $this->attempt($req, $res, function () use ($b, $req) {
            $uid = (int)$this->user($req)['id'];
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($b['batch_time'] ?? ''))) {
                throw new UserError('الوقت غير صحيح.');
            }
            try {
                foreach (['batch_frequency', 'batch_weekday', 'batch_time'] as $k) {
                    $this->lookups->saveSetting($k, (string)$b[$k], $uid);
                }
            } catch (\PDOException) {
                throw new UserError('قيمة غير صحيحة.');
            }
            $this->audit->log($uid, 'settings_saved', 'settings', null, array_intersect_key($b, array_flip(['batch_frequency', 'batch_weekday', 'batch_time'])));
        }, '/admin/settings', '/admin/settings', 'حُفظت الإعدادات.');
    }

    // ---------------- استيراد البلاغات (CSV) ----------------

    public function importForm(Request $req, Response $res): Response
    {
        return $this->render($res, 'admin/tickets_import.twig');
    }

    /** ملف CSV: العمود الأول رقم البلاغ، الثاني الموضوع (اختياري)، الثالث تاريخ فتحه YYYY-MM-DD (اختياري) */
    public function import(Request $req, Response $res): Response
    {
        $file = $req->getUploadedFiles()['file'] ?? null;
        try {
            if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
                throw new UserError('اختر ملف CSV.');
            }
            $h = fopen('php://memory', 'r+');
            fwrite($h, (string)$file->getStream());
            rewind($h);
            $added = $skipped = 0;
            $uid = (int)$this->user($req)['id'];
            $line = 0;
            while (($row = fgetcsv($h)) !== false) {
                $line++;
                $no = trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)($row[0] ?? '')));
                if ($no === '' || ($line === 1 && !preg_match('/\d/', $no))) {
                    continue;                                   // سطر فارغ أو سطر العناوين
                }
                $opened = !empty($row[2]) && strtotime($row[2]) ? date('Y-m-d H:i:s', strtotime($row[2])) : null;
                $n = $this->db->exec(
                    "INSERT IGNORE INTO tickets (ticket_no, source, subject, opened_at, created_by) VALUES (?, 'import', ?, ?, ?)",
                    [mb_substr($no, 0, 30), isset($row[1]) && trim($row[1]) !== '' ? mb_substr(trim($row[1]), 0, 255) : null, $opened, $uid]
                );
                $n ? $added++ : $skipped++;
            }
            $this->audit->log($uid, 'tickets_imported', 'tickets', null, ['added' => $added, 'skipped' => $skipped]);
            $this->flash('success', "أُضيف {$added} بلاغ، وتُجوهل {$skipped} موجود مسبقاً.");
        } catch (UserError $e) {
            $this->flash('danger', $e->getMessage());
        }
        return $this->redirect($req, $res, '/admin/tickets/import');
    }

    // ---------------- إعادة الفتح وسجل التدقيق ----------------

    public function reopen(Request $req, Response $res, array $args): Response
    {
        $id = (int)$args['id'];
        $note = (string)($this->body($req)['note'] ?? '');
        return $this->attempt($req, $res, function () use ($id, $note, $req) {
            $this->workflow->reopen($this->user($req), $id, $note);
            $this->audit->log((int)$this->user($req)['id'], 'report_reopened', 'report', $id, ['note' => $note]);
        }, "/reports/{$id}", "/reports/{$id}", 'أُعيد فتح التقرير وأُلغي اعتماده، وعاد إلى مرسله.');
    }

    public function audit(Request $req, Response $res): Response
    {
        return $this->render($res, 'admin/audit.twig', ['rows' => $this->audit->latest()]);
    }
}
