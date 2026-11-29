<?php
/**
 * مدیریت احراز هویت، ثبت‌نام، ورود و اعتبارسنجی نشست‌ها (Authentication)
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/response.php';

class Auth {
    /**
     * استخراج و اعتبارسنجی کاربر لاگین‌شده از هدر Authorization: Bearer <token>
     */
    public static function authenticate(PDO $pdo): array {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';

        if (!preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
            Response::error('لطفاً ابتدا وارد حساب کاربری خود شوید.', 401);
            exit;
        }

        $token = $matches[1];
        $now = time();

        $stmt = $pdo->prepare(
            "SELECT u.id, u.username, t.expires_at 
             FROM auth_tokens t 
             JOIN users u ON u.id = t.user_id 
             WHERE t.token = :token AND t.expires_at > :now LIMIT 1"
        );
        $stmt->execute(['token' => $token, 'now' => $now]);
        $user = $stmt->fetch();

        if (!$user) {
            Response::error('نشست شما منقضی شده یا نامعتبر است. لطفاً مجدداً وارد شوید.', 401);
            exit;
        }

        return $user;
    }

    /**
     * ثبت‌نام کاربر جدید
     */
    public static function register(PDO $pdo, array $body): void {
        $username = trim($body['username'] ?? '');
        $password = (string)($body['password'] ?? '');

        if (mb_strlen($username) < 3 || mb_strlen($username) > 32) {
            Response::error('نام کاربری باید بین ۳ تا ۳۲ کاراکتر باشد.', 422);
            return;
        }

        if (strlen($password) < 6) {
            Response::error('رمز عبور باید حداقل ۶ کاراکتر باشد.', 422);
            return;
        }

        // بررسی یکتا بودن نام کاربری
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = :u LIMIT 1");
        $checkStmt->execute(['u' => $username]);
        if ($checkStmt->fetch()) {
            Response::error('این نام کاربری قبلاً ثبت شده است. نام دیگری انتخاب کنید.', 409);
            return;
        }

        $userId = bin2hex(random_bytes(16));
        $passwordHash = password_hash($password, PASSWORD_BCRYPT);
        $createdAt = time();

        $insertStmt = $pdo->prepare(
            "INSERT INTO users (id, username, password_hash, created_at) 
             VALUES (:id, :username, :hash, :created_at)"
        );
        $insertStmt->execute([
            'id'         => $userId,
            'username'   => $username,
            'hash'       => $passwordHash,
            'created_at' => $createdAt
        ]);

        // ایجاد توکن نشست
        $token = self::createToken($pdo, $userId);

        Response::success([
            'user'  => ['id' => $userId, 'username' => $username],
            'token' => $token,
        ], 'ثبت‌نام با موفقیت انجام شد');
    }

    /**
     * ورود به حساب کاربری
     */
    public static function login(PDO $pdo, array $body): void {
        $ip = self::getClientIp();
        self::checkRateLimit($pdo, $ip);

        $username = trim($body['username'] ?? '');
        $password = (string)($body['password'] ?? '');

        if (!$username || !$password) {
            Response::error('نام کاربری و رمز عبور را وارد کنید.', 422);
            return;
        }

        $stmt = $pdo->prepare("SELECT id, username, password_hash FROM users WHERE username = :u LIMIT 1");
        $stmt->execute(['u' => $username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            self::recordFailedAttempt($pdo, $ip);
            Response::error('نام کاربری یا رمز عبور اشتباه است.', 401);
            return;
        }

        // ورود موفق: ریست تلاش‌های ناموفق
        self::clearLoginAttempts($pdo, $ip);
        $token = self::createToken($pdo, $user['id']);

        Response::success([
            'user'  => ['id' => $user['id'], 'username' => $user['username']],
            'token' => $token,
        ], 'ورود با موفقیت انجام شد');
    }

    /**
     * اطلاعات کاربر جاری
     */
    public static function me(PDO $pdo): void {
        $user = self::authenticate($pdo);
        Response::success([
            'user' => ['id' => $user['id'], 'username' => $user['username']]
        ]);
    }

    /**
     * خروج از حساب کاربری
     */
    public static function logout(PDO $pdo): void {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
            $stmt = $pdo->prepare("DELETE FROM auth_tokens WHERE token = :token");
            $stmt->execute(['token' => $matches[1]]);
        }
        Response::success(null, 'از حساب خارج شدید');
    }

    private static function createToken(PDO $pdo, string $userId): string {
        $token = bin2hex(random_bytes(32));
        $config = require __DIR__ . '/config.php';
        $lifetimeDays = $config['security']['token_lifetime_days'] ?? 90;
        $createdAt = time();
        $expiresAt = $createdAt + ($lifetimeDays * 86400);

        $stmt = $pdo->prepare(
            "INSERT INTO auth_tokens (token, user_id, created_at, expires_at) 
             VALUES (:t, :u, :c, :e)"
        );
        $stmt->execute([
            't' => $token,
            'u' => $userId,
            'c' => $createdAt,
            'e' => $expiresAt
        ]);

        // پاکسازی توکن‌های منقضی‌شده به صورت خودکار
        try {
            $pdo->exec("DELETE FROM auth_tokens WHERE expires_at < {$createdAt}");
        } catch (Throwable $e) { /* ignore */ }

        return $token;
    }

    private static function getClientIp(): string {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip)[0]);
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ?: '127.0.0.1';
    }

    private static function checkRateLimit(PDO $pdo, string $ip): void {
        $now = time();
        $stmt = $pdo->prepare("SELECT attempts, last_attempt FROM login_attempts WHERE ip = :ip LIMIT 1");
        $stmt->execute(['ip' => $ip]);
        $row = $stmt->fetch();

        if ($row) {
            // اگر بیش از ۵ تلاش در ۱۰ دقیقه گذشته انجام شده باشد
            if ((int)$row['attempts'] >= 5 && ($now - (int)$row['last_attempt']) < 600) {
                $waitMinutes = ceil((600 - ($now - (int)$row['last_attempt'])) / 60);
                Response::error("تعداد دفعات ورود ناموفق بیش از حد مجاز است. لطفاً {$waitMinutes} دقیقه دیگر دوباره تلاش کنید.", 429);
                exit;
            }
        }
    }

    private static function recordFailedAttempt(PDO $pdo, string $ip): void {
        $now = time();
        $stmt = $pdo->prepare(
            "INSERT INTO login_attempts (ip, attempts, last_attempt) 
             VALUES (:ip, 1, :now) 
             ON DUPLICATE KEY UPDATE 
                attempts = IF(:now2 - last_attempt > 600, 1, attempts + 1), 
                last_attempt = :now3"
        );
        $stmt->execute(['ip' => $ip, 'now' => $now, 'now2' => $now, 'now3' => $now]);
    }

    private static function clearLoginAttempts(PDO $pdo, string $ip): void {
        $stmt = $pdo->prepare("DELETE FROM login_attempts WHERE ip = :ip");
        $stmt->execute(['ip' => $ip]);
    }
}
