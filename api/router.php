<?php
/**
 * روتر سبک و مدرن REST API
 */
declare(strict_types=1);

require_once __DIR__ . '/response.php';

class Router {
    private array $routes = [];

    public function get(string $path, callable $handler): void {
        $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void {
        $this->addRoute('POST', $path, $handler);
    }

    private function addRoute(string $method, string $path, callable $handler): void {
        $cleanPath = '/' . trim($path, '/');
        $this->routes[$method][$cleanPath] = $handler;
    }

    public function dispatch(string $method, string $path, PDO $pdo): void {
        $cleanPath = '/' . trim($path, '/');

        // مدیریت Preflight Request در CORS
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        if (!isset($this->routes[$method][$cleanPath])) {
            Response::error('مسیر یا متد موردنظر در API یافت نشد.', 404, [
                'requested_method' => $method,
                'requested_path'   => $cleanPath
            ]);
            return;
        }

        // استخراج و پارس بادی درخواست JSON
        $body = [];
        $raw = file_get_contents('php://input');
        if ($raw) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)) {
                $body = $parsed;
            }
        }

        $handler = $this->routes[$method][$cleanPath];
        call_user_func($handler, $pdo, $body);
    }
}
