<?php
/**
 * کلاس فرمت‌دهی و ارسال خروجی‌های استاندارد JSON
 */
declare(strict_types=1);

class Response {
    public static function json(mixed $data, int $statusCode = 200): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function success(mixed $data = null, string $message = 'عملیات با موفقیت انجام شد'): void {
        self::json([
            'status'  => 'success',
            'message' => $message,
            'data'    => $data,
        ], 200);
    }

    public static function error(string $message, int $statusCode = 400, mixed $details = null): void {
        self::json([
            'status'  => 'error',
            'message' => $message,
            'details' => $details,
        ], $statusCode);
    }
}
