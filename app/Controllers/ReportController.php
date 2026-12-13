<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AccessPolicy;
use App\Services\AttachmentService;
use App\Services\LookupService;
use App\Services\ReportService;
use App\Services\WorkflowService;
use App\UserError;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Stream;
use Slim\Views\Twig;

/** التقرير: الإنشاء والتعديل والصور والبلاغات والإرسال والعرض */
final class ReportController extends Controller
{
    public function __construct(
        Twig $view,
        private ReportService $reports,
        private WorkflowService $workflow,
        private AttachmentService $photos,
        private LookupService $lookups,
        private AccessPolicy $access,
    ) {
        parent::__construct($view);
    }

    public function index(Request $req, Response $res): Response
    {
        $status = $req->getQueryParams()['status'] ?? null;
        $status = isset(WorkflowService::STATUS[$status]) ? $status : null;
        return $this->render($res, 'reports/list.twig', [
            'reports'  => $this->reports->mine((int)$this->user($req)['id'], $status),
            'status'   => $status,
            'statuses' => WorkflowService::STATUS,
        ]);
    }

    public function create(Request $req, Response $res): Response
    {
        $type = $req->getQueryParams()['type'] ?? 'maintenance';
        $report = ['report_type' => in_array($type, ReportService::TYPES, true) ? $type : 'maintenance', 'uuid' => ReportService::uuid()];
        $me = $this->user($req);
        $children = ['participants' => [['full_name' => $me['full_name'], 'staff_category' => $me['military_rank'] ? 'military' : 'engineer',
                                         'military_rank' => $me['military_rank']]], 'items' => [], 'tickets' => [], 'photos' => []];
        return $this->form($res, $report, $children);
    }

    public function store(Request $req, Response $res): Response
    {
        try {
            $id = $this->reports->save($this->user($req), null, $this->body($req));
            $this->flash('success', 'حُفظت المسودة. أضف الصور إن وجدت، ثم أرسل التقرير.');
            return $this->redirect($req, $res, "/reports/{$id}/edit");
        } catch (UserError $e) {
            $b = $this->body($req);
            return $this->form($res->withStatus(422), $b, $this->childrenFromInput($b), $e->getMessage());
        }
    }

    public function edit(Request $req, Response $res, array $args): Response
    {
        $r = $this->reports->findOrFail((int)$args['id']);
        if (!$this->access->canEdit($this->user($req), $r)) {
            return $this->redirect($req, $res, "/reports/{$r['id']}");
        }
        return $this->form($res, $r, $this->reports->children((int)$r['id']));
    }

    public function update(Request $req, Response $res, array $args): Response
    {
        $id = (int)$args['id'];
        try {
            $this->reports->save($this->user($req), $id, $this->body($req));
            $this->flash('success', 'تم الحفظ.');
            return $this->redirect($req, $res, "/reports/{$id}/edit");
        } catch (UserError $e) {
            $b = $this->body($req) + ['id' => $id];
            $children = $this->childrenFromInput($b);
            $children['photos'] = $this->reports->children($id)['photos'];
            return $this->form($res->withStatus(422), $b + $this->reports->findOrFail($id), $children, $e->getMessage());
        }
    }

    public function show(Request $req, Response $res, array $args): Response
    {
        $u = $this->user($req);
        $r = $this->reports->findOrFail((int)$args['id']);
        if (!$this->access->canView($u, $r)) {
            throw new HttpForbiddenException($req);
        }
        return $this->render($res, 'reports/show.twig', [
            'r'        => $r,
            'c'        => $this->reports->children((int)$r['id']),
            'verified' => $r['status'] === 'approved' ? $this->workflow->verify((int)$r['id']) : null,
            'can'      => [
                'edit'           => $this->access->canEdit($u, $r),
                'section_review' => $this->access->canSectionReview($u, $r),
                'section_withdraw' => $this->access->canSectionWithdraw($u, $r),
                'dept_review'    => $this->access->canDepartmentReview($u, $r),
                'reopen'         => $u['is_admin'] && $r['status'] === 'approved' && (int)$r['created_by'] !== (int)$u['id'],
            ],
            'categories' => ReportService::CATEGORIES,
            'conditions' => ReportService::CONDITIONS,
        ]);
    }

    public function delete(Request $req, Response $res, array $args): Response
    {
        return $this->attempt($req, $res, fn () => $this->reports->deleteDraft($this->user($req), (int)$args['id']),
            '/reports', "/reports/{$args['id']}", 'حُذفت المسودة.');
    }

    public function confirmSubmit(Request $req, Response $res, array $args): Response
    {
        $r = $this->reports->findOrFail((int)$args['id']);
        if (!$this->access->canEdit($this->user($req), $r)) {
            return $this->redirect($req, $res, "/reports/{$r['id']}");
        }
        return $this->render($res, 'reports/confirm.twig', ['r' => $r, 'c' => $this->reports->children((int)$r['id']),
            'categories' => ReportService::CATEGORIES, 'conditions' => ReportService::CONDITIONS]);
    }

    public function submit(Request $req, Response $res, array $args): Response
    {
        $id = (int)$args['id'];
        if (empty($this->body($req)['confirm'])) {
            $this->flash('danger', 'ضع علامة على الإقرار قبل الإرسال.');
            return $this->redirect($req, $res, "/reports/{$id}/submit");
        }
        return $this->attempt($req, $res, fn () => $this->workflow->submit($this->user($req), $id),
            "/reports/{$id}", "/reports/{$id}/edit", 'أُرسل التقرير إلى مدير الشعبة.');
    }

    public function uploadPhoto(Request $req, Response $res, array $args): Response
    {
        $id = (int)$args['id'];
        $files = $req->getUploadedFiles()['photos'] ?? [];
        $files = is_array($files) ? $files : [$files];
        $caption = $this->body($req)['caption'] ?? null;
        try {
            if (!$files) {
                throw new UserError('اختر صورة.');
            }
            foreach ($files as $f) {
                $this->photos->upload($this->user($req), $id, $f, $caption);
            }
            $this->flash('success', count($files) > 1 ? 'رُفعت الصور.' : 'رُفعت الصورة.');
        } catch (UserError $e) {
            $this->flash('danger', $e->getMessage());
        }
        return $this->redirect($req, $res, "/reports/{$id}/edit#photos");
    }

    public function deletePhoto(Request $req, Response $res, array $args): Response
    {
        try {
            $rid = $this->photos->delete($this->user($req), (int)$args['id']);
            return $this->redirect($req, $res, "/reports/{$rid}/edit#photos");
        } catch (UserError $e) {
            $this->flash('danger', $e->getMessage());
            return $this->redirect($req, $res, '/reports');
        }
    }

    public function photo(Request $req, Response $res, array $args): Response
    {
        [$path, $mime] = $this->photos->fileFor($this->user($req), (int)$args['id']);
        if (!is_file($path)) {
            return $res->withStatus(404);
        }
        return $res->withHeader('Content-Type', $mime)
            ->withHeader('Cache-Control', 'private, max-age=86400')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody(new Stream(fopen($path, 'rb')));
    }

    public function ticketSearch(Request $req, Response $res): Response
    {
        $q = (string)($req->getQueryParams()['q'] ?? '');
        $res->getBody()->write(json_encode(mb_strlen($q) >= 2 ? $this->reports->searchTickets($q) : [], JSON_UNESCAPED_UNICODE));
        return $res->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    // ---------------------------------------------------------------

    private function form(Response $res, array $report, array $children, ?string $error = null): Response
    {
        return $this->render($res, 'reports/form.twig', [
            'r'          => $report,
            'c'          => $children,
            'lists'      => $this->lookups->formLists($report),
            'types'      => WorkflowService::TYPES,
            'categories' => ReportService::CATEGORIES,
            'conditions' => ReportService::CONDITIONS,
            'error'      => $error,
        ]);
    }

    /** يعيد بناء صفوف الفريق والبنود من النموذج عند خطأ، كي لا يضيع ما كتبه المستخدم */
    private function childrenFromInput(array $b): array
    {
        $p = [];
        foreach ((array)($b['p_name'] ?? []) as $i => $n) {
            $p[] = ['full_name' => $n, 'staff_category' => $b['p_category'][$i] ?? 'other', 'military_rank' => $b['p_rank'][$i] ?? ''];
        }
        $items = [];
        foreach ((array)($b['i_name'] ?? []) as $i => $n) {
            $items[] = ['item_name' => $n, 'brand_model' => $b['i_model'][$i] ?? '', 'serial_no' => $b['i_serial'][$i] ?? '',
                        'asset_tag' => $b['i_asset'][$i] ?? '', 'quantity' => $b['i_qty'][$i] ?? 1,
                        'item_condition' => $b['i_condition'][$i] ?? 'unknown', 'notes' => $b['i_notes'][$i] ?? ''];
        }
        $tickets = array_map(fn ($t) => ['ticket_no' => $t], preg_split('/[\s,،;]+/u', (string)($b['tickets'] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
        return ['participants' => $p, 'items' => $items, 'tickets' => $tickets, 'photos' => []];
    }
}
