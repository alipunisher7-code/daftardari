<?php
/**
 * مدیریت اتصال به دیتابیس با PDO و ایجاد خودکار جداول (Auto-Migration)
 */
declare(strict_types=1);

require_once __DIR__ . '/response.php';

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $config = require __DIR__ . '/config.php';
        $dbConfig = $config['db'];

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            $dbConfig['port'] ?? 3306,
            $dbConfig['dbname'],
            $dbConfig['charset'] ?? 'utf8mb4'
        );

        try {
            $pdo = new PDO($dsn, $dbConfig['username'], $dbConfig['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            // بررسی و ایجاد خودکار جداول در صورت عدم وجود
            self::autoMigrate($pdo);

            self::$instance = $pdo;
            return self::$instance;
        } catch (PDOException $e) {
            Response::error('خطا در اتصال به پایگاه‌داده: لطفاً مشخصات را در api/config.php بررسی نمایید.', 500, [
                'error_code' => $e->getCode(),
                'hint'       => 'اطمینان حاصل کنید دیتابیس MySQL در هاست ساخته شده و دسترسی‌های لازم داده شده است.'
            ]);
            exit;
        }
    }

    /**
     * اجرای خودکار اسکریپت ساخت جداول دیتابیس در اولین اتصال
     */
    private static function autoMigrate(PDO $pdo): void {
        $queries = [
            // جدول کاربران
            "CREATE TABLE IF NOT EXISTS `users` (
                `id` VARCHAR(36) NOT NULL,
                `username` VARCHAR(64) NOT NULL,
                `password_hash` VARCHAR(255) NOT NULL,
                `created_at` BIGINT NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `idx_username` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول توکن‌های احراز هویت
            "CREATE TABLE IF NOT EXISTS `auth_tokens` (
                `token` VARCHAR(64) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `created_at` BIGINT NOT NULL,
                `expires_at` BIGINT NOT NULL,
                PRIMARY KEY (`token`),
                KEY `idx_user_id` (`user_id`),
                CONSTRAINT `fk_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول حساب‌های بانکی
            "CREATE TABLE IF NOT EXISTS `accounts` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `label` VARCHAR(128) NOT NULL,
                `bank_name` VARCHAR(64) DEFAULT NULL,
                `account_number` VARCHAR(64) DEFAULT NULL,
                `initial_balance` BIGINT DEFAULT 0,
                `currency` VARCHAR(16) DEFAULT 'IRR',
                `irr_rate` BIGINT DEFAULT 1,
                `rate_history` TEXT DEFAULT NULL,
                `is_pinned` TINYINT(1) DEFAULT 0,
                `sort_order` INT DEFAULT 0,
                `note` TEXT DEFAULT NULL,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_acc_user_sync` (`user_id`, `updated_at`),
                CONSTRAINT `fk_acc_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول تراکنش‌ها (با پشتیبانی از انتقال بین‌حسابی و کارمزد)
            "CREATE TABLE IF NOT EXISTS `transactions` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `account_id` VARCHAR(36) DEFAULT NULL,
                `to_account_id` VARCHAR(36) DEFAULT NULL,
                `type` ENUM('income', 'expense', 'transfer') NOT NULL,
                `amount` BIGINT NOT NULL,
                `fee` BIGINT DEFAULT 0,
                `category` VARCHAR(64) NOT NULL,
                `date` VARCHAR(10) NOT NULL,
                `time` VARCHAR(8) DEFAULT NULL,
                `note` TEXT DEFAULT NULL,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_tx_user_sync` (`user_id`, `updated_at`),
                CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول دسته‌بندی‌ها
            "CREATE TABLE IF NOT EXISTS `categories` (
                `user_id` VARCHAR(36) NOT NULL,
                `type` ENUM('income', 'expense') NOT NULL,
                `name` VARCHAR(64) NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`user_id`, `type`, `name`),
                CONSTRAINT `fk_cat_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول محدودیت تلاش‌های ورود (Rate Limiting علیه Brute-force)
            "CREATE TABLE IF NOT EXISTS `login_attempts` (
                `ip` VARCHAR(45) NOT NULL,
                `attempts` INT NOT NULL DEFAULT 1,
                `last_attempt` BIGINT NOT NULL,
                PRIMARY KEY (`ip`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول بدهی‌ها و مطالبات اشخاص
            "CREATE TABLE IF NOT EXISTS `debts` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `person_name` VARCHAR(128) NOT NULL,
                `type` ENUM('receivable', 'payable') NOT NULL,
                `amount` BIGINT NOT NULL,
                `paid_amount` BIGINT DEFAULT 0,
                `due_date` VARCHAR(10) DEFAULT NULL,
                `account_id` VARCHAR(36) DEFAULT NULL,
                `payments` TEXT DEFAULT NULL,
                `note` TEXT DEFAULT NULL,
                `is_settled` TINYINT(1) DEFAULT 0,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_debts_sync` (`user_id`, `updated_at`),
                CONSTRAINT `fk_debts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول تراکنش‌های دوره‌ای و اقساط
            "CREATE TABLE IF NOT EXISTS `recurring` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `account_id` VARCHAR(36) DEFAULT NULL,
                `to_account_id` VARCHAR(36) DEFAULT NULL,
                `type` ENUM('income', 'expense', 'transfer') NOT NULL,
                `amount` BIGINT NOT NULL,
                `category` VARCHAR(64) NOT NULL,
                `day_of_month` INT NOT NULL,
                `note` TEXT DEFAULT NULL,
                `last_processed_date` VARCHAR(10) DEFAULT NULL,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_recurring_sync` (`user_id`, `updated_at`),
                CONSTRAINT `fk_rec_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول بودجه‌بندی ماهانه دسته‌ها
            "CREATE TABLE IF NOT EXISTS `budgets` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `category` VARCHAR(64) NOT NULL,
                `month_key` VARCHAR(7) NOT NULL,
                `amount_limit` BIGINT NOT NULL,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `idx_cat_month` (`user_id`, `category`, `month_key`),
                CONSTRAINT `fk_budgets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

            // جدول چک‌های دریافتی و پرداختی (دفترچه چک صیادی)
            "CREATE TABLE IF NOT EXISTS `checks` (
                `id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `type` ENUM('receivable', 'payable') NOT NULL,
                `amount` BIGINT NOT NULL,
                `due_date` VARCHAR(10) NOT NULL,
                `sayad_number` VARCHAR(32) DEFAULT NULL,
                `bank_name` VARCHAR(64) DEFAULT NULL,
                `person_name` VARCHAR(128) NOT NULL,
                `account_id` VARCHAR(36) DEFAULT NULL,
                `status` ENUM('pending', 'cleared', 'bounced') NOT NULL DEFAULT 'pending',
                `cleared_at` BIGINT DEFAULT NULL,
                `note` TEXT DEFAULT NULL,
                `created_at` BIGINT NOT NULL,
                `updated_at` BIGINT NOT NULL,
                `is_deleted` TINYINT(1) DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_checks_sync` (`user_id`, `updated_at`),
                CONSTRAINT `fk_checks_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        ];

        foreach ($queries as $sql) {
            $pdo->exec($sql);
        }

        // مایگریشن ایمن ستون‌های جدید جدول تراکنش‌ها و حساب‌ها در صورتی که قبلاً ساخته شده باشد
        try {
            $pdo->exec("ALTER TABLE `transactions` MODIFY COLUMN `type` ENUM('income', 'expense', 'transfer') NOT NULL");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `transactions` ADD COLUMN `to_account_id` VARCHAR(36) DEFAULT NULL AFTER `account_id`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `accounts` ADD COLUMN `currency` VARCHAR(16) DEFAULT 'IRR' AFTER `initial_balance`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `accounts` ADD COLUMN `irr_rate` BIGINT DEFAULT 1 AFTER `currency`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `accounts` ADD COLUMN `rate_history` TEXT DEFAULT NULL AFTER `irr_rate`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `accounts` ADD COLUMN `is_pinned` TINYINT(1) DEFAULT 0 AFTER `rate_history`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `accounts` ADD COLUMN `sort_order` INT DEFAULT 0 AFTER `is_pinned`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `transactions` ADD COLUMN `time` VARCHAR(8) DEFAULT NULL AFTER `date`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `transactions` ADD COLUMN `fee` BIGINT DEFAULT 0 AFTER `amount`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `debts` ADD COLUMN `account_id` VARCHAR(36) DEFAULT NULL AFTER `due_date`");
        } catch (Throwable $e) { /* ignore */ }
        try {
            $pdo->exec("ALTER TABLE `debts` ADD COLUMN `payments` TEXT DEFAULT NULL AFTER `account_id`");
        } catch (Throwable $e) { /* ignore */ }
    }
}
