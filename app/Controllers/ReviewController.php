<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Services\WorkflowService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Views\Twig;

/** مدير الشعبة (المرحلة الأولى والدفعات) ومدير الإدارة (الاعتماد النهائي) */
final class ReviewController extends Controller
{
    public function __construct(Twig $view, private Db $db, private WorkflowService $workflow)
    {
        parent::__construct($view);
    }

    public function inbox(Request $req, Response $res): Response
    {
        $u = $this->user($req);
        $sections = array_filter($u['managed_units'], fn ($x) => $x['type'] === 'section');
        $depts    = array_filter($u['managed_units'], fn ($x) => $x['type'] === 'department');
        $list = 'SELECT r.id, r.report_no, r.report_type, r.status, r.submitted_at, r.review_note, r.org_unit_id,
                        cu.full_name AS creator, bd.name AS beneficiary
                 FROM reports r JOIN users cu ON cu.id = r.created_by
                 JOIN beneficiary_departments bd ON bd.id = r.beneficiary_department_id ';

        $data = ['sections' => [], 'batches' => []];
        foreach ($sections as $id => $s) {
            $data['sections'][$id] = [
                'name'     => $s['name'],
                'incoming' => $this->db->all($list . "WHERE r.org_unit_id = ? AND r.status IN ('submitted','returned_to_section')
                                                      ORDER BY r.status = 'returned_to_section' DESC, r.submitted_at", [$id]),
                'pending'  => $this->db->all($list . "WHERE r.org_unit_id = ? AND r.status = 'section_approved' ORDER BY r.section_approved_at", [$id]),
            ];
        }
        if ($depts) {
            $in = implode(',', array_map('intval', array_keys($depts)));
            $data['batches'] = $this->db->all(
                "SELECT * FROM (
                   SELECT b.*, ou.name AS unit_name, su.full_name AS sender,
                          (SELECT COUNT(*) FROM reports r WHERE r.batch_id = b.id AND r.status = 'forwarded') AS waiting
                   FROM report_batches b JOIN org_units ou ON ou.id = b.org_unit_id
                   LEFT JOIN users su ON su.id = b.sent_by
                   WHERE ou.parent_id IN ($in)
                 ) x ORDER BY (waiting > 0) DESC, sent_at DESC LIMIT 100"
            );
        }
        $data['settings'] = array_column($this->db->all('SELECT * FROM settings'), 'setting_value', 'setting_key');
        return $this->render($res, 'review/inbox.twig', $data);
    }

    public function batch(Request $req, Response $res, array $args): Response
    {
        $u = $this->user($req);
        $b = $this->db->one('SELECT b.*, ou.name AS unit_name, ou.parent_id, su.full_name AS sender FROM report_batches b
                             JOIN org_units ou ON ou.id = b.org_unit_id LEFT JOIN users su ON su.id = b.sent_by WHERE b.id = ?', [(int)$args['id']]);
        if (!$b || !(isset($u['managed_units'][(int)$b['parent_id']]) || isset($u['managed_units'][(int)$b['org_unit_id']]))) {
            throw new HttpForbiddenException($req);
        }
        // كل تقارير الدفعة كما أُرسلت (من سجل الحالة) مع حالتها الآن
        $reports = $this->db->all(
            "SELECT r.id, r.report_no, r.report_type, r.status, r.batch_id, cu.full_name AS creator, bd.name AS beneficiary, r.arrived_at
             FROM report_status_log l JOIN reports r ON r.id = l.report_id
             JOIN users cu ON cu.id = r.created_by JOIN beneficiary_departments bd ON bd.id = r.beneficiary_department_id
             WHERE l.batch_id = ? AND l.action = 'forward' ORDER BY r.report_seq",
            [$b['id']]
        );
        return $this->render($res, 'review/batch.twig', ['b' => $b, 'reports' => $reports,
            'is_dept' => isset($u['managed_units'][(int)$b['parent_id']])]);
    }

    public function sectionApprove(Request $req, Response $res, array $args): Response
    {
        return $this->attempt($req, $res, fn () => $this->workflow->sectionApprove($this->user($req), (int)$args['id']),
            '/review', "/reports/{$args['id']}", 'اعتُمد التقرير وسيُرسل مع الدفعة القادمة.');
    }

    public function returnToEmployee(Request $req, Response $res, array $args): Response
    {
        return $this->attempt($req, $res, fn () => $this->workflow->returnToEmployee($this->user($req), (int)$args['id'], (string)($this->body($req)['note'] ?? '')),
            '/review', "/reports/{$args['id']}", 'أُعيد التقرير إلى الموظف.');
    }

    public function approve(Request $req, Response $res, array $args): Response
    {
        $back = $this->backToBatch((int)$args['id']);
        return $this->attempt($req, $res, fn () => $this->workflow->approve($this->user($req), (int)$args['id']),
            $back, "/reports/{$args['id']}", 'اعتُمد التقرير نهائياً.');
    }

    public function returnToSection(Request $req, Response $res, array $args): Response
    {
        $back = $this->backToBatch((int)$args['id']);
        return $this->attempt($req, $res, fn () => $this->workflow->returnToSection($this->user($req), (int)$args['id'], (string)($this->body($req)['note'] ?? '')),
            $back, "/reports/{$args['id']}", 'أُعيد التقرير إلى مدير الشعبة.');
    }

    public function cancel(Request $req, Response $res, array $args): Response
    {
        return $this->attempt($req, $res, fn () => $this->workflow->cancel($this->user($req), (int)$args['id'], (string)($this->body($req)['note'] ?? '')),
            "/reports/{$args['id']}", "/reports/{$args['id']}", 'أُلغي التقرير.');
    }

    public function sendBatch(Request $req, Response $res, array $args): Response
    {
        $u = $this->user($req);
        $unit = (int)$args['unit'];
        if (($u['managed_units'][$unit]['type'] ?? null) !== 'section') {
            throw new HttpForbiddenException($req);
        }
        $batchId = $this->workflow->sendBatch($unit, 'manual', (int)$u['id']);
        $this->flash($batchId ? 'success' : 'warning', $batchId ? 'أُرسلت الدفعة إلى مدير الإدارة.' : 'لا توجد تقارير معتمدة تنتظر الإرسال.');
        return $this->redirect($req, $res, '/review');
    }

    public function approveAll(Request $req, Response $res, array $args): Response
    {
        $n = $this->workflow->approveAll($this->user($req), (int)$args['id']);
        $this->flash('success', "اعتُمد {$n} تقرير.");
        return $this->redirect($req, $res, "/review/batches/{$args['id']}");
    }

    private function backToBatch(int $reportId): string
    {
        $b = $this->db->value('SELECT batch_id FROM reports WHERE id = ?', [$reportId]);
        return $b ? "/review/batches/{$b}" : '/review';
    }
}
