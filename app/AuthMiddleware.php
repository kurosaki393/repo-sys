<?php
declare(strict_types=1);

namespace App;

use App\Services\AccessPolicy;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

/**
 * يمنع غير المسجّل، ويعيد قراءة المستخدم من القاعدة في كل طلب (الحساب المعطَّل يُطرد فوراً).
 * $role: null = أي مستخدم، 'admin' = مدير النظام، 'manager' = مدير شعبة أو إدارة.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Db $db,
        private Twig $twig,
        private AccessPolicy $access,
        private ?string $role = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $base = RouteContext::fromRequest($request)->getBasePath();
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            $user = $this->db->one(
                'SELECT u.*, ou.name AS unit_name FROM users u
                 LEFT JOIN org_units ou ON ou.id = u.org_unit_id
                 WHERE u.id = ? AND u.is_active = 1',
                [$_SESSION['user_id']]
            );
        }
        if (!$user) {
            unset($_SESSION['user_id']);
            return (new Response(302))->withHeader('Location', $base . '/login');
        }

        $path = $request->getUri()->getPath();
        if ($user['must_change_password'] && !str_ends_with($path, '/password') && !str_ends_with($path, '/logout')) {
            return (new Response(302))->withHeader('Location', $base . '/password');
        }

        $user['managed_units'] = $this->access->managedUnits((int)$user['id']);
        $isManager = $user['managed_units'] !== [];

        if ($this->role === 'admin' && !$user['is_admin']) {
            throw new HttpForbiddenException($request);
        }
        if ($this->role === 'manager' && !$isManager) {
            throw new HttpForbiddenException($request);
        }

        $env = $this->twig->getEnvironment();
        $env->addGlobal('me', $user);
        $env->addGlobal('is_manager', $isManager);

        return $handler->handle($request->withAttribute('user', $user));
    }
}
