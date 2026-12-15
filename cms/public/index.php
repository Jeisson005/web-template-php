<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Bootstrap.php';

use MicroCms\AdminController;
use MicroCms\ApiController;
use MicroCms\Auth;
use MicroCms\Bootstrap;
use MicroCms\Database;
use MicroCms\Repository;
use MicroCms\SitePublisher;
use MicroCms\Storage;

Bootstrap::init(dirname(__DIR__));
Bootstrap::applySecurityHeaders();

$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// When run with PHP's built-in dev server, let static assets in public/ be served directly
if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}

$db = new Database();
$auth = new Auth($db);
$auth->bootstrapAdminFromEnv();
$publisher = new SitePublisher($db);
$storage = new Storage($db, $publisher);
$repo = new Repository($db, $publisher);

if ($path === '/api' || str_starts_with($path, '/api/')) {
    (new ApiController($db, $auth, $repo, $storage, $publisher))->handle($method, $path);
}

if ($path === '/admin' || str_starts_with($path, '/admin/')) {
    (new AdminController($db, $auth, $repo, $storage, $publisher))->handle($method, $path);
}

// Root landing redirects to /admin (or returns status JSON for API clients)
if ($path === '/') {
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($accept, 'application/json')) {
        Bootstrap::json([
            'name' => Bootstrap::schema()['branding']['name'] ?? 'Micro-CMS PHP',
            'admin' => '/admin',
            'api' => '/api/pages',
            'health' => '/api/health',
        ]);
    }
    header('Location: /admin', true, 302);
    exit;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['error' => 'Not found']);
