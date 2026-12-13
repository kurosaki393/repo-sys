<?php
declare(strict_types=1);

use App\Db;
use App\UserError;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Twig\TwigFunction;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Dotenv\Dotenv::createImmutable($root)->safeLoad();
$settings = require $root . '/config/settings.php';
date_default_timezone_set($settings['timezone']);

// الجلسة: كوكيز آمنة، وتُجدَّد عند الدخول (AuthService)
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_name('RSSESSID');
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// المسار الأساسي: يعمل من http://localhost/projects/reports-system/ أو من /public/
$basePath = '';
if (PHP_SAPI !== 'cli') {
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (!str_starts_with($uri, $basePath . '/') && $uri !== $basePath && str_ends_with($basePath, '/public')) {
        $basePath = substr($basePath, 0, -strlen('/public'));
    }
}

$builder = new ContainerBuilder();
$builder->useAutowiring(true);
$builder->addDefinitions([
    'settings' => $settings,
    Db::class => fn () => new Db($settings['db']),
    ResponseFactoryInterface::class => fn () => new Slim\Psr7\Factory\ResponseFactory(),
    Guard::class => function (ContainerInterface $c) {
        $cliStorage = [];
        $guard = PHP_SAPI === 'cli'
            ? new Guard($c->get(ResponseFactoryInterface::class), 'csrf', $cliStorage)
            : new Guard($c->get(ResponseFactoryInterface::class));
        $guard->setPersistentTokenMode(true);
        $guard->setFailureHandler(function (ServerRequestInterface $request) {
            throw new UserError('انتهت صلاحية الصفحة. أعد تحميلها وحاول مرة أخرى.');
        });
        return $guard;
    },
    Twig::class => function (ContainerInterface $c) use ($root, $settings, &$basePath) {
        $twig = Twig::create($root . '/templates', ['cache' => false, 'autoescape' => 'html']);
        $env = $twig->getEnvironment();
        $env->addGlobal('app_name', $settings['app_name']);
        $env->addGlobal('me', null);
        $env->addGlobal('is_manager', false);
        $env->addFunction(new TwigFunction('url', fn (string $p = '/') => $basePath . $p));
        $env->addFunction(new TwigFunction('asset', fn (string $p) => $basePath . '/assets/' . $p));
        $env->addFunction(new TwigFunction('csrf', function () use ($c) {
            $g = $c->get(Guard::class);
            $n = htmlspecialchars((string)$g->getTokenName());
            $v = htmlspecialchars((string)$g->getTokenValue());
            return '<input type="hidden" name="' . $g->getTokenNameKey() . '" value="' . $n . '">'
                 . '<input type="hidden" name="' . $g->getTokenValueKey() . '" value="' . $v . '">';
        }, ['is_safe' => ['html']]));
        $env->addFunction(new TwigFunction('flashes', function () {
            $f = $_SESSION['flash'] ?? [];
            unset($_SESSION['flash']);
            return $f;
        }));
        $env->addFilter(new \Twig\TwigFilter('status_label', [App\Services\WorkflowService::class, 'statusLabel']));
        $env->addFilter(new \Twig\TwigFilter('type_label', [App\Services\WorkflowService::class, 'typeLabel']));
        return $twig;
    },
]);
$container = $builder->build();

AppFactory::setContainer($container);
$app = AppFactory::create();
$app->setBasePath($basePath);

$app->addBodyParsingMiddleware();
$app->add(TwigMiddleware::create($app, $container->get(Twig::class)));
$app->add($container->get(Guard::class));
$app->addRoutingMiddleware();

// رسائل الأخطاء: UserError تُعرض كما هي، والباقي صفحة عامة (والتفاصيل في storage/logs)
$errors = $app->addErrorMiddleware($settings['debug'], true, true);
$errors->setDefaultErrorHandler(function (ServerRequestInterface $request, Throwable $e, bool $display) use ($app, $container, $root) {
    $status = 500;
    $message = 'حدث خطأ غير متوقع. سُجّل الخطأ للمراجعة.';
    if ($e instanceof UserError) {
        $status = 400;
        $message = $e->getMessage();
    } elseif ($e instanceof Slim\Exception\HttpNotFoundException) {
        $status = 404;
        $message = 'الصفحة غير موجودة.';
    } elseif ($e instanceof Slim\Exception\HttpForbiddenException) {
        $status = 403;
        $message = 'ليست لديك صلاحية لهذه الصفحة.';
    } elseif ($e instanceof Slim\Exception\HttpMethodNotAllowedException) {
        $status = 405;
        $message = 'طريقة الطلب غير مسموحة.';
    } else {
        error_log(date('c') . ' ' . $e . "\n", 3, $root . '/storage/logs/app.log');
        if ($display) {
            $message .= "\n" . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
        }
    }
    $response = $app->getResponseFactory()->createResponse($status);
    return $container->get(Twig::class)->render($response, 'error.twig', ['status' => $status, 'message' => $message]);
});

(require __DIR__ . '/routes.php')($app);

return $app;
