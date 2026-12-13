<?php
declare(strict_types=1);

return [
    'app_name'  => $_ENV['APP_NAME'] ?? 'نظام التقارير الفنية',
    'debug'     => filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'timezone'  => 'Asia/Riyadh',
    'db' => [
        'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
        'port' => $_ENV['DB_PORT'] ?? '3306',
        'name' => $_ENV['DB_NAME'] ?? 'reports_system',
        'user' => $_ENV['DB_USER'] ?? 'root',
        'pass' => $_ENV['DB_PASS'] ?? '',
    ],
    'uploads' => [
        'dir'       => dirname(__DIR__) . '/storage/uploads',
        'max_bytes' => (int)($_ENV['UPLOAD_MAX_MB'] ?? 8) * 1024 * 1024,
        'max_side'  => 1600,                       // تصغير الصور إلى 1600 بكسل كحد أقصى
        'types'     => ['image/jpeg', 'image/png', 'image/webp'],
    ],
    'login' => [
        'max_attempts' => 5,
        'lock_minutes' => 15,
    ],
];
