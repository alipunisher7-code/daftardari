<?php
/**
 * هماهنگ‌سازی دوطرفه داده‌ها بین کلاینت و سرور (Two-Way Delta Sync)
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/response.php';

class Sync {
    public static function handle(PDO $pdo, array $body): void {
        $user = Auth::authenticate($pdo);
        $userId = $user['id'];

        $clientSyncTime = (int)($body['clientSyncTime'] ?? 0);
        $clientAccounts = (array)($body['accounts'] ?? []);
        $clientTransactions = (array)($body['transactions'] ?? []);
        $clientCategories = (array)($body['categories'] ?? []);
        $clientDebts = (array)($body['debts'] ?? []);
        $clientRecurring = (array)($body['recurring'] ?? []);
        $clientBudgets = (array)($body['budgets'] ?? []);

        // محافظت در برابر حملات DoS و مصرف بیش از حد حافظه
        if (count($clientAccounts) > 500 || count($clientTransactions) > 3000 || count($clientDebts) > 1000) {
            Response::error('حجم بسته همگام‌سازی بیش از حد مجاز است.', 413);
            return;
        }

        $serverNow = (int)round(microtime(true) * 1000);

        $pdo->beginTransaction();
        try {
            // ۱. ثبت و به‌روزرسانی حساب‌ها
            self::upsertAccounts($pdo, $userId, $clientAccounts, $serverNow);

            // ۲. ثبت و به‌روزرسانی تراکنش‌ها (با پشتیبانی از انتقال)
            self::upsertTransactions($pdo, $userId, $clientTransactions, $serverNow);

            // ۳. ثبت دسته‌بندی‌ها
            self::upsertCategories($pdo, $userId, $clientCategories, $serverNow);

            // ۴. ثبت بدهی‌ها و طلب‌ها
            self::upsertDebts($pdo, $userId, $clientDebts, $serverNow);

            // ۵. ثبت تراکنش‌های دوره‌ای
            self::upsertRecurring($pdo, $userId, $clientRecurring, $serverNow);

            // ۶. ثبت بودجه‌بندی‌ها
            self::upsertBudgets($pdo, $userId, $clientBudgets, $serverNow);

            // ۷. ثبت چک‌ها
            $clientChecks = is_array($body['checks'] ?? null) ? $body['checks'] : [];
            self::upsertChecks($pdo, $userId, $clientChecks, $serverNow);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error('خطا در پردازش اطلاعات همگام‌سازی: ' . $e->getMessage(), 500);
            return;
        }

        // واکشی تغییراتی که روی سرور بعد از clientSyncTime رخ داده‌اند
        $changedAccounts = self::fetchChangedAccounts($pdo, $userId, $clientSyncTime);
        $changedTransactions = self::fetchChangedTransactions($pdo, $userId, $clientSyncTime);
        $allCategories = self::fetchCategories($pdo, $userId);
        $changedDebts = self::fetchChangedDebts($pdo, $userId, $clientSyncTime);
        $changedRecurring = self::fetchChangedRecurring($pdo, $userId, $clientSyncTime);
        $changedBudgets = self::fetchChangedBudgets($pdo, $userId, $clientSyncTime);
        $changedChecks = self::fetchChangedChecks($pdo, $userId, $clientSyncTime);

        Response::success([
            'serverSyncTime' => $serverNow,
            'accounts'       => $changedAccounts,
            'transactions'   => $changedTransactions,
            'categories'     => $allCategories,
            'debts'          => $changedDebts,
            'recurring'      => $changedRecurring,
            'budgets'        => $changedBudgets,
            'checks'         => $changedChecks,
        ], 'همگام‌سازی با موفقیت انجام شد');
    }

    private static function upsertAccounts(PDO $pdo, string $userId, array $accounts, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM accounts WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO accounts (id, user_id, label, bank_name, account_number, initial_balance, currency, irr_rate, rate_history, is_pinned, sort_order, note, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :label, :bank, :num, :init, :curr, :irate, :rhist, :pinned, :sort_order, :note, :cat, :uat, :del)"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE accounts SET label = :label, bank_name = :bank, account_number = :num, 
                                initial_balance = :init, currency = :curr, irr_rate = :irate, rate_history = :rhist,
                                is_pinned = :pinned, sort_order = :sort_order, note = :note, updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($accounts as $a) {
            $id = (string)($a['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($a['updatedAt'] ?? $a['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            $curr = (string)($a['currency'] ?? 'IRR');
            $irrRate = (int)($a['irrRate'] ?? 1);
            $rateHist = is_array($a['rateHistory'] ?? null) ? json_encode($a['rateHistory']) : (string)($a['rateHistory'] ?? '[]');

            $params = [
                'id'         => $id,
                'uid'        => $userId,
                'label'      => (string)($a['label'] ?? 'حساب'),
                'bank'       => (string)($a['bankName'] ?? ''),
                'num'        => (string)($a['accountNumber'] ?? ''),
                'init'       => (int)($a['initialBalance'] ?? 0),
                'curr'       => $curr,
                'irate'      => $irrRate,
                'rhist'      => $rateHist,
                'pinned'     => !empty($a['isPinned']) ? 1 : 0,
                'sort_order' => isset($a['sortOrder']) ? (int)$a['sortOrder'] : 0,
                'note'       => (string)($a['note'] ?? ''),
                'uat'        => $clientUpdatedAt,
                'del'        => !empty($a['isDeleted']) ? 1 : 0
            ];

            if (!$existing) {
                $params['cat'] = (int)($a['createdAt'] ?? $serverNow);
                $stmtInsert->execute($params);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute($params);
            }
        }
    }

    private static function upsertTransactions(PDO $pdo, string $userId, array $transactions, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM transactions WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO transactions (id, user_id, account_id, to_account_id, type, amount, fee, category, date, time, note, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :acc_id, :to_acc_id, :type, :amt, :fee, :cat, :date, :time, :note, :cat_t, :uat, :del)"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE transactions SET account_id = :acc_id, to_account_id = :to_acc_id, type = :type, amount = :amt, fee = :fee, 
                                    category = :cat, date = :date, time = :time, note = :note, updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($transactions as $t) {
            $id = (string)($t['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($t['updatedAt'] ?? $t['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            $type = in_array($t['type'] ?? '', ['income', 'expense', 'transfer'], true) ? $t['type'] : 'expense';

            $params = [
                'id'        => $id,
                'uid'       => $userId,
                'acc_id'    => !empty($t['accountId']) ? (string)$t['accountId'] : null,
                'to_acc_id' => !empty($t['toAccountId']) ? (string)$t['toAccountId'] : null,
                'type'      => $type,
                'amt'       => (int)($t['amount'] ?? 0),
                'fee'       => (int)($t['fee'] ?? 0),
                'cat'       => (string)($t['category'] ?? 'سایر'),
                'date'      => (string)($t['date'] ?? ''),
                'time'      => !empty($t['time']) ? (string)$t['time'] : null,
                'note'      => (string)($t['note'] ?? ''),
                'uat'       => $clientUpdatedAt,
                'del'       => !empty($t['isDeleted']) ? 1 : 0
            ];

            if (!$existing) {
                $params['cat_t'] = (int)($t['createdAt'] ?? $serverNow);
                $stmtInsert->execute($params);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute($params);
            }
        }
    }

    private static function upsertCategories(PDO $pdo, string $userId, array $cats, int $serverNow): void {
        $stmt = $pdo->prepare(
            "INSERT INTO categories (user_id, type, name, updated_at, is_deleted)
             VALUES (:uid, :type, :name, :uat, 0)
             ON DUPLICATE KEY UPDATE updated_at = :uat2, is_deleted = 0"
        );
        $income = (array)($cats['income'] ?? []);
        $expense = (array)($cats['expense'] ?? []);

        foreach ($income as $name) {
            $name = trim((string)$name);
            if ($name) $stmt->execute(['uid' => $userId, 'type' => 'income', 'name' => $name, 'uat' => $serverNow, 'uat2' => $serverNow]);
        }
        foreach ($expense as $name) {
            $name = trim((string)$name);
            if ($name) $stmt->execute(['uid' => $userId, 'type' => 'expense', 'name' => $name, 'uat' => $serverNow, 'uat2' => $serverNow]);
        }
    }

    private static function upsertDebts(PDO $pdo, string $userId, array $debts, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM debts WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO debts (id, user_id, person_name, type, amount, paid_amount, due_date, account_id, payments, note, is_settled, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :pname, :type, :amt, :paid, :due, :acc_id, :payments, :note, :settled, :cat, :uat, :del)"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE debts SET person_name = :pname, type = :type, amount = :amt, paid_amount = :paid,
                             due_date = :due, account_id = :acc_id, payments = :payments, note = :note, is_settled = :settled, updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($debts as $d) {
            $id = (string)($d['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($d['updatedAt'] ?? $d['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            $type = in_array($d['type'] ?? '', ['receivable', 'payable'], true) ? $d['type'] : 'payable';
            $payments = is_array($d['payments'] ?? null) ? json_encode($d['payments']) : (string)($d['payments'] ?? '[]');

            $params = [
                'id'       => $id,
                'uid'      => $userId,
                'pname'    => (string)($d['personName'] ?? ''),
                'type'     => $type,
                'amt'      => (int)($d['amount'] ?? 0),
                'paid'     => (int)($d['paidAmount'] ?? 0),
                'due'      => !empty($d['dueDate']) ? (string)$d['dueDate'] : null,
                'acc_id'   => !empty($d['accountId']) ? (string)$d['accountId'] : null,
                'payments' => $payments,
                'note'     => (string)($d['note'] ?? ''),
                'settled'  => !empty($d['isSettled']) ? 1 : 0,
                'uat'      => $clientUpdatedAt,
                'del'      => !empty($d['isDeleted']) ? 1 : 0
            ];

            if (!$existing) {
                $params['cat'] = (int)($d['createdAt'] ?? $serverNow);
                $stmtInsert->execute($params);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute($params);
            }
        }
    }

    private static function upsertRecurring(PDO $pdo, string $userId, array $recurring, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM recurring WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO recurring (id, user_id, account_id, to_account_id, type, amount, category, day_of_month, note, last_processed_date, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :acc_id, :to_acc_id, :type, :amt, :cat, :dom, :note, :last_proc, :cat_t, :uat, :del)"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE recurring SET account_id = :acc_id, to_account_id = :to_acc_id, type = :type, amount = :amt,
                                 category = :cat, day_of_month = :dom, note = :note, last_processed_date = :last_proc,
                                 updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($recurring as $r) {
            $id = (string)($r['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($r['updatedAt'] ?? $r['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            $type = in_array($r['type'] ?? '', ['income', 'expense', 'transfer'], true) ? $r['type'] : 'expense';

            $params = [
                'id'        => $id,
                'uid'       => $userId,
                'acc_id'    => !empty($r['accountId']) ? (string)$r['accountId'] : null,
                'to_acc_id' => !empty($r['toAccountId']) ? (string)$r['toAccountId'] : null,
                'type'      => $type,
                'amt'       => (int)($r['amount'] ?? 0),
                'cat'       => (string)($r['category'] ?? 'سایر'),
                'dom'       => (int)($r['dayOfMonth'] ?? 1),
                'note'      => (string)($r['note'] ?? ''),
                'last_proc' => !empty($r['lastProcessedDate']) ? (string)$r['lastProcessedDate'] : null,
                'uat'       => $clientUpdatedAt,
                'del'       => !empty($r['isDeleted']) ? 1 : 0
            ];

            if (!$existing) {
                $params['cat_t'] = (int)($r['createdAt'] ?? $serverNow);
                $stmtInsert->execute($params);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute($params);
            }
        }
    }

    private static function upsertBudgets(PDO $pdo, string $userId, array $budgets, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM budgets WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO budgets (id, user_id, category, month_key, amount_limit, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :cat, :mkey, :lim, :cat_t, :uat, :del)
             ON DUPLICATE KEY UPDATE amount_limit = :lim2, updated_at = :uat2, is_deleted = :del2"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE budgets SET category = :cat, month_key = :mkey, amount_limit = :lim, updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($budgets as $b) {
            $id = (string)($b['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($b['updatedAt'] ?? $b['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            if (!$existing) {
                $stmtInsert->execute([
                    'id'     => $id,
                    'uid'    => $userId,
                    'cat'    => (string)($b['category'] ?? ''),
                    'mkey'   => (string)($b['monthKey'] ?? ''),
                    'lim'    => (int)($b['amountLimit'] ?? 0),
                    'lim2'   => (int)($b['amountLimit'] ?? 0),
                    'cat_t'  => (int)($b['createdAt'] ?? $serverNow),
                    'uat'    => $clientUpdatedAt,
                    'uat2'   => $clientUpdatedAt,
                    'del'    => !empty($b['isDeleted']) ? 1 : 0,
                    'del2'   => !empty($b['isDeleted']) ? 1 : 0
                ]);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute([
                    'id'   => $id,
                    'uid'  => $userId,
                    'cat'  => (string)($b['category'] ?? ''),
                    'mkey' => (string)($b['monthKey'] ?? ''),
                    'lim'  => (int)($b['amountLimit'] ?? 0),
                    'uat'  => $clientUpdatedAt,
                    'del'  => !empty($b['isDeleted']) ? 1 : 0
                ]);
            }
        }
    }

    private static function upsertChecks(PDO $pdo, string $userId, array $checks, int $serverNow): void {
        $stmtFind = $pdo->prepare("SELECT updated_at FROM checks WHERE id = :id AND user_id = :uid LIMIT 1");
        $stmtInsert = $pdo->prepare(
            "INSERT INTO checks (id, user_id, type, amount, due_date, sayad_number, bank_name, person_name, account_id, status, cleared_at, note, created_at, updated_at, is_deleted)
             VALUES (:id, :uid, :type, :amt, :due, :sayad, :bank, :person, :acc_id, :status, :cleared, :note, :cat, :uat, :del)"
        );
        $stmtUpdate = $pdo->prepare(
            "UPDATE checks SET type = :type, amount = :amt, due_date = :due, sayad_number = :sayad,
                              bank_name = :bank, person_name = :person, account_id = :acc_id, status = :status,
                              cleared_at = :cleared, note = :note, updated_at = :uat, is_deleted = :del
             WHERE id = :id AND user_id = :uid"
        );

        foreach ($checks as $c) {
            $id = (string)($c['id'] ?? '');
            if (!$id) continue;

            $clientUpdatedAt = (int)($c['updatedAt'] ?? $c['createdAt'] ?? $serverNow);
            $stmtFind->execute(['id' => $id, 'uid' => $userId]);
            $existing = $stmtFind->fetch();

            $type = in_array($c['type'] ?? '', ['receivable', 'payable'], true) ? $c['type'] : 'payable';
            $status = in_array($c['status'] ?? '', ['pending', 'cleared', 'bounced'], true) ? $c['status'] : 'pending';

            $params = [
                'id'      => $id,
                'uid'     => $userId,
                'type'    => $type,
                'amt'     => (int)($c['amount'] ?? 0),
                'due'     => (string)($c['dueDate'] ?? ''),
                'sayad'   => !empty($c['sayadNumber']) ? (string)$c['sayadNumber'] : null,
                'bank'    => !empty($c['bankName']) ? (string)$c['bankName'] : null,
                'person'  => (string)($c['personName'] ?? ''),
                'acc_id'  => !empty($c['accountId']) ? (string)$c['accountId'] : null,
                'status'  => $status,
                'cleared' => !empty($c['clearedAt']) ? (int)$c['clearedAt'] : null,
                'note'    => (string)($c['note'] ?? ''),
                'uat'     => $clientUpdatedAt,
                'del'     => !empty($c['isDeleted']) ? 1 : 0
            ];

            if (!$existing) {
                $params['cat'] = (int)($c['createdAt'] ?? $serverNow);
                $stmtInsert->execute($params);
            } elseif ($clientUpdatedAt > (int)$existing['updated_at']) {
                $stmtUpdate->execute($params);
            }
        }
    }

    private static function fetchChangedAccounts(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, label, bank_name AS bankName, account_number AS accountNumber, 
                    initial_balance AS initialBalance, currency, irr_rate AS irrRate, rate_history AS rateHistory,
                    is_pinned AS isPinned, sort_order AS sortOrder, note, created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM accounts 
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['initialBalance'] = (int)$r['initialBalance'];
            $r['irrRate'] = (int)($r['irrRate'] ?? 1);
            $r['rateHistory'] = !empty($r['rateHistory']) ? json_decode($r['rateHistory'], true) : [];
            $r['isPinned'] = !empty($r['isPinned']);
            $r['sortOrder'] = (int)($r['sortOrder'] ?? 0);
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchChangedTransactions(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, account_id AS accountId, to_account_id AS toAccountId, type, amount, fee, category, date, time, note, 
                    created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM transactions 
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['amount'] = (int)$r['amount'];
            $r['fee'] = (int)($r['fee'] ?? 0);
            $r['time'] = (string)($r['time'] ?? '');
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchChangedDebts(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, person_name AS personName, type, amount, paid_amount AS paidAmount,
                    due_date AS dueDate, account_id AS accountId, payments, note, is_settled AS isSettled,
                    created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM debts
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['amount'] = (int)$r['amount'];
            $r['paidAmount'] = (int)$r['paidAmount'];
            $r['accountId'] = !empty($r['accountId']) ? (string)$r['accountId'] : null;
            $r['payments'] = !empty($r['payments']) ? json_decode($r['payments'], true) : [];
            $r['isSettled'] = (bool)$r['isSettled'];
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchChangedRecurring(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, account_id AS accountId, to_account_id AS toAccountId, type, amount,
                    category, day_of_month AS dayOfMonth, note, last_processed_date AS lastProcessedDate,
                    created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM recurring
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['amount'] = (int)$r['amount'];
            $r['dayOfMonth'] = (int)$r['dayOfMonth'];
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchChangedBudgets(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, category, month_key AS monthKey, amount_limit AS amountLimit,
                    created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM budgets
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['amountLimit'] = (int)$r['amountLimit'];
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchChangedChecks(PDO $pdo, string $userId, int $sinceTime): array {
        $stmt = $pdo->prepare(
            "SELECT id, type, amount, due_date AS dueDate, sayad_number AS sayadNumber,
                    bank_name AS bankName, person_name AS personName, account_id AS accountId,
                    status, cleared_at AS clearedAt, note,
                    created_at AS createdAt, updated_at AS updatedAt, is_deleted AS isDeleted
             FROM checks
             WHERE user_id = :uid AND updated_at > :since"
        );
        $stmt->execute(['uid' => $userId, 'since' => $sinceTime]);
        $rows = $stmt->fetchAll();
        return array_map(function($r) {
            $r['amount'] = (int)$r['amount'];
            $r['clearedAt'] = !empty($r['clearedAt']) ? (int)$r['clearedAt'] : null;
            $r['createdAt'] = (int)$r['createdAt'];
            $r['updatedAt'] = (int)$r['updatedAt'];
            $r['isDeleted'] = (bool)$r['isDeleted'];
            return $r;
        }, $rows);
    }

    private static function fetchCategories(PDO $pdo, string $userId): array {
        $stmt = $pdo->prepare(
            "SELECT type, name FROM categories WHERE user_id = :uid AND is_deleted = 0 ORDER BY name ASC"
        );
        $stmt->execute(['uid' => $userId]);
        $rows = $stmt->fetchAll();

        $income = [];
        $expense = [];
        foreach ($rows as $r) {
            if ($r['type'] === 'income') $income[] = $r['name'];
            else $expense[] = $r['name'];
        }

        return ['income' => $income, 'expense' => $expense];
    }
}
