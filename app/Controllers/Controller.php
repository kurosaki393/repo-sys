<?php
declare(strict_types=1);

namespace App\Controllers;

use App\UserError;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

/** دوال مشتركة صغيرة: العرض، التحويل، رسائل التنبيه */
abstract class Controller
{
    public function __construct(protected Twig $view)
    {
    }

    protected function render(Response $res, string $template, array $data = []): Response
    {
        return $this->view->render($res, $template, $data);
    }

    protected function redirect(Request $req, Response $res, string $path): Response
    {
        $base = RouteContext::fromRequest($req)->getBasePath();
        return $res->withHeader('Location', $base . $path)->withStatus(302);
    }

    protected function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    protected function user(Request $req): array
    {
        return $req->getAttribute('user');
    }

    protected function body(Request $req): array
    {
        return (array)($req->getParsedBody() ?? []);
    }

    /** ينفّذ إجراءً، ويحوّل رسالة الخطأ إلى تنبيه بدل صفحة خطأ */
    protected function attempt(Request $req, Response $res, callable $fn, string $okPath, string $failPath, ?string $okMessage = null): Response
    {
        try {
            $result = $fn();
            if ($okMessage) {
                $this->flash('success', $okMessage);
            }
            return $this->redirect($req, $res, str_replace('{result}', (string)$result, $okPath));
        } catch (UserError $e) {
            $this->flash('danger', $e->getMessage());
            return $this->redirect($req, $res, $failPath);
        }
    }
}
