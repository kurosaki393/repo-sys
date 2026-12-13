<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\UserError;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class AuthController extends Controller
{
    public function __construct(Twig $view, private AuthService $auth)
    {
        parent::__construct($view);
    }

    public function loginForm(Request $req, Response $res): Response
    {
        if (!empty($_SESSION['user_id'])) {
            return $this->redirect($req, $res, '/');
        }
        return $this->render($res, 'auth/login.twig');
    }

    public function login(Request $req, Response $res): Response
    {
        $b = $this->body($req);
        try {
            $this->auth->attempt((string)($b['username'] ?? ''), (string)($b['password'] ?? ''));
            return $this->redirect($req, $res, '/');
        } catch (UserError $e) {
            return $this->render($res->withStatus(401), 'auth/login.twig', ['error' => $e->getMessage(), 'username' => $b['username'] ?? '']);
        }
    }

    public function logout(Request $req, Response $res): Response
    {
        $this->auth->logout();
        return $this->redirect($req, $res, '/login');
    }

    public function passwordForm(Request $req, Response $res): Response
    {
        return $this->render($res, 'auth/password.twig');
    }

    public function password(Request $req, Response $res): Response
    {
        $b = $this->body($req);
        return $this->attempt($req, $res,
            fn () => $this->auth->changePassword($this->user($req), (string)($b['current'] ?? ''), (string)($b['new'] ?? ''), (string)($b['confirm'] ?? '')),
            '/', '/password', 'تم تغيير كلمة المرور.');
    }
}
