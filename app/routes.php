<?php
declare(strict_types=1);

use App\AuthMiddleware;
use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\ReportController;
use App\Controllers\ReviewController;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    $c = $app->getContainer();
    $auth    = $c->make(AuthMiddleware::class, ['role' => null]);
    $manager = $c->make(AuthMiddleware::class, ['role' => 'manager']);
    $admin   = $c->make(AuthMiddleware::class, ['role' => 'admin']);

    // الدخول
    $app->get('/login',  [AuthController::class, 'loginForm']);
    $app->post('/login', [AuthController::class, 'login']);

    $app->group('', function (RouteCollectorProxy $g) {
        $g->post('/logout',  [AuthController::class, 'logout']);
        $g->get('/password',  [AuthController::class, 'passwordForm']);
        $g->post('/password', [AuthController::class, 'password']);

        $g->get('/', [DashboardController::class, 'index']);

        // التقارير (المرسل، والمدراء للعرض)
        $g->get('/reports',                [ReportController::class, 'index']);
        $g->get('/reports/new',            [ReportController::class, 'create']);
        $g->post('/reports',               [ReportController::class, 'store']);
        $g->get('/reports/{id:\d+}',       [ReportController::class, 'show']);
        $g->get('/reports/{id:\d+}/edit',  [ReportController::class, 'edit']);
        $g->post('/reports/{id:\d+}',      [ReportController::class, 'update']);
        $g->post('/reports/{id:\d+}/delete', [ReportController::class, 'delete']);
        $g->get('/reports/{id:\d+}/submit',  [ReportController::class, 'confirmSubmit']);
        $g->post('/reports/{id:\d+}/submit', [ReportController::class, 'submit']);
        $g->post('/reports/{id:\d+}/photos', [ReportController::class, 'uploadPhoto']);
        $g->get('/photos/{id:\d+}',          [ReportController::class, 'photo']);
        $g->post('/photos/{id:\d+}/delete',  [ReportController::class, 'deletePhoto']);
        $g->get('/tickets/search',           [ReportController::class, 'ticketSearch']);
    })->add($auth);

    // المدراء: مدير الشعبة ثم مدير الإدارة
    $app->group('/review', function (RouteCollectorProxy $g) {
        $g->get('',                          [ReviewController::class, 'inbox']);
        $g->post('/{id:\d+}/section-approve',   [ReviewController::class, 'sectionApprove']);
        $g->post('/{id:\d+}/return',            [ReviewController::class, 'returnToEmployee']);
        $g->post('/{id:\d+}/approve',           [ReviewController::class, 'approve']);
        $g->post('/{id:\d+}/return-to-section', [ReviewController::class, 'returnToSection']);
        $g->post('/{id:\d+}/cancel',            [ReviewController::class, 'cancel']);
        $g->post('/batches/send/{unit:\d+}',    [ReviewController::class, 'sendBatch']);
        $g->get('/batches/{id:\d+}',            [ReviewController::class, 'batch']);
        $g->post('/batches/{id:\d+}/approve-all', [ReviewController::class, 'approveAll']);
    })->add($manager);

    // لوحة الأدمن
    $app->group('/admin', function (RouteCollectorProxy $g) {
        $g->get('/users',                 [AdminController::class, 'users']);
        $g->get('/users/new',             [AdminController::class, 'userForm']);
        $g->get('/users/{id:\d+}',        [AdminController::class, 'userForm']);
        $g->post('/users',                [AdminController::class, 'saveUser']);
        $g->get('/lookups/{name}',        [AdminController::class, 'lookups']);
        $g->post('/lookups/{name}',       [AdminController::class, 'saveLookup']);
        $g->get('/settings',              [AdminController::class, 'settings']);
        $g->post('/settings',             [AdminController::class, 'saveSettings']);
        $g->get('/tickets/import',        [AdminController::class, 'importForm']);
        $g->post('/tickets/import',       [AdminController::class, 'import']);
        $g->post('/reports/{id:\d+}/reopen', [AdminController::class, 'reopen']);
        $g->get('/audit',                 [AdminController::class, 'audit']);
    })->add($admin);
};
