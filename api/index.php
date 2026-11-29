<?php
/**
 * مدخل اصلی REST API دفترداری
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

$config = require __DIR__ . '/config.php';
$origin = $config['security']['cors_allowed_origin'] ?? '*';

// تنظیم هدرهای استاندارد CORS
header("Access-Control-Allow-Origin: {$origin}");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// هدرهای امنیتی استاندارد
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sync.php';

$pdo = Database::getConnection();
$router = new Router();

// مسیر سلامت و تست سرور
$router->get('/health', function(PDO $pdo) {
    Response::success(['status' => 'online', 'time' => time()], 'سرویس دفترداری فعال است');
});

// مسیرهای احراز هویت
$router->post('/auth/register', function(PDO $pdo, array $body) {
    Auth::register($pdo, $body);
});

$router->post('/auth/login', function(PDO $pdo, array $body) {
    Auth::login($pdo, $body);
});

$router->get('/auth/me', function(PDO $pdo) {
    Auth::me($pdo);
});

$router->post('/auth/logout', function(PDO $pdo) {
    Auth::logout($pdo);
});

// مسیر همگام‌سازی ابری
$router->post('/sync', function(PDO $pdo, array $body) {
    Sync::handle($pdo, $body);
});

// استخراج مسیر تمیز درخواست
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$endpoint = $_GET['endpoint'] ?? '';

if (!$endpoint) {
    $parsedUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $endpoint = preg_replace('#^.*?/api/?#i', '', (string)$parsedUri);
}

$path = '/' . trim($endpoint, '/');
$router->dispatch($method, $path, $pdo);
