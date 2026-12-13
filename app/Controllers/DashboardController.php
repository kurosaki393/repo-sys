<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Services\LookupService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class DashboardController extends Controller
{
    public function __construct(Twig $view, private Db $db, private LookupService $lookups)
    {
        parent::__construct($view);
    }

    public function index(Request $req, Response $res): Response
    {
        $u = $this->user($req);
        $mine = array_column($this->db->all(
            'SELECT status, COUNT(*) n FROM reports WHERE created_by = ? AND deleted_at IS NULL GROUP BY status', [$u['id']]
        ), 'n', 'status');

        $sectionIds = array_keys(array_filter($u['managed_units'], fn ($x) => $x['type'] === 'section'));
        $deptIds    = array_keys(array_filter($u['managed_units'], fn ($x) => $x['type'] === 'department'));
        $inbox = ['section' => 0, 'pending' => 0, 'department' => 0];
        if ($sectionIds) {
            $in = implode(',', array_map('intval', $sectionIds));
            $inbox['section'] = (int)$this->db->value("SELECT COUNT(*) FROM reports WHERE org_unit_id IN ($in) AND status IN ('submitted','returned_to_section')");
            $inbox['pending'] = (int)$this->db->value("SELECT COUNT(*) FROM reports WHERE org_unit_id IN ($in) AND status = 'section_approved'");
        }
        if ($deptIds) {
            $in = implode(',', array_map('intval', $deptIds));
            $inbox['department'] = (int)$this->db->value("SELECT COUNT(*) FROM reports r JOIN org_units u ON u.id = r.org_unit_id
                                                          WHERE u.parent_id IN ($in) AND r.status = 'forwarded'");
        }

        return $this->render($res, 'dashboard/index.twig', [
            'mine'  => $mine,
            'inbox' => $inbox,
            'stats' => ($deptIds || $u['is_admin']) ? $this->lookups->stats() : null,
        ]);
    }
}
