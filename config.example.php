<?php
declare(strict_types=1);

/*
 * Copy this file to config.php and change the credentials.
 * Keep config.php, data/ and downloads/ outside the public web root in production
 * where possible. If that is not possible, deny direct HTTP access to them.
 */
return [
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;dbname=webspider;charset=utf8mb4',
        'user' => 'root',
        'password' => '',
    ],
    'admin_password' => 'CHANGE-THIS-TO-A-LONG-RANDOM-PASSWORD',
    'user_agent' => 'WebSpider/1.0 (+contact: webmaster@example.invalid)',
    'max_pages_per_run' => 100,
    'request_timeout' => 15,
    'delay_ms' => 1200,
    'max_download_bytes' => 250 * 1024 * 1024,
    'download_dir' => __DIR__ . '/downloads',
    'allowed_extensions' => ['jpg','jpeg','png','gif','webp','avif','pdf','txt','zip','mp4'],
    'max_depth' => 2,
];
