<?php
declare(strict_types=1);

class WalletEngine
{
    public static function getWalletSummary(int $userId, ?PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::pdo();
        $walletId = AuthEngine::ensureWallet($pdo, $userId);

        $txStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(CASE WHEN tx_type = "credit" THEN amount ELSE 0 END), 0) AS total_credits,
                    COALESCE(SUM(CASE WHEN tx_type = "debit" THEN amount ELSE 0 END), 0) AS total_debits
             FROM wallet_transactions
             WHERE wallet_id = ?'
        );
        $txStmt->execute([$walletId]);
        $tx = $txStmt->fetch() ?: ['total_credits' => 0, 'total_debits' => 0];

        $pendStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM withdrawal_requests
             WHERE wallet_id = ? AND status IN ("pending", "approved")'
        );
        $pendStmt->execute([$walletId]);
        $pending = (float) $pendStmt->fetchColumn();

        $credits = (float) $tx['total_credits'];
        $debits = (float) $tx['total_debits'];
        $available = round(max(0.0, $credits - $debits - $pending), 2);

        return [
            'wallet_id'           => $walletId,
            'currency'            => env('CURRENCY_CODE', 'INR') ?: 'INR',
            'total_credits'       => round($credits, 2),
            'total_debits'        => round($debits, 2),
            'pending_withdrawals' => round($pending, 2),
            'available_balance'   => $available,
        ];
    }

    public static function getNetApplicationCommission(PDO $pdo, int $appId): float
    {
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(
                CASE
                    WHEN tx_type = "credit" AND category = "commission" THEN amount
                    WHEN tx_type = "debit" AND category = "adjustment" THEN -amount
                    ELSE 0
                END
             ), 0) FROM wallet_transactions WHERE application_id = ?'
        );
        $stmt->execute([$appId]);
        return round(max(0.0, (float) $stmt->fetchColumn()), 2);
    }

    public static function creditCommissionForApplication(PDO $pdo, array $app, int $adminId): void
    {
        $amount = (float) ($app['commission_snapshot'] ?? 0);
        if ($amount <= 0 && !empty($app['campaign_id'])) {
            $cStmt = $pdo->prepare('SELECT commission_amount FROM campaigns WHERE id = ? LIMIT 1');
            $cStmt->execute([(int) $app['campaign_id']]);
            $amount = (float) ($cStmt->fetchColumn() ?: 0);
        }
        if ($amount <= 0) {
            return;
        }

        $agentId = (int) $app['agent_id'];
        $appId = (int) $app['id'];
        $walletId = AuthEngine::ensureWallet($pdo, $agentId);

        // Lock wallet row to prevent race conditions
        $pdo->prepare('SELECT id FROM wallets WHERE id = ? FOR UPDATE')->execute([$walletId]);

        $alreadyNet = self::getNetApplicationCommission($pdo, $appId);
        if ($alreadyNet >= $amount) {
            return; // Net commission already credited and not reversed
        }
        $creditAmount = round($amount - max(0.0, $alreadyNet), 2);
        if ($creditAmount <= 0) {
            return;
        }

        $refId = 'COM_' . strtoupper(bin2hex(random_bytes(6)));
        $ins = $pdo->prepare(
            'INSERT INTO wallet_transactions
             (wallet_id, user_id, application_id, tx_type, category, amount, reference_id, description, created_by)
             VALUES (?, ?, ?, "credit", "commission", ?, ?, ?, ?)'
        );
        $ins->execute([
            $walletId,
            $agentId,
            $appId,
            $creditAmount,
            $refId,
            'Commission credited for approved application ' . $app['app_uid'],
            $adminId,
        ]);

        $amtFormatted = number_format($creditAmount, 0);
        NotificationEngine::notifyUser(
            $agentId,
            'commission_credited',
            '🎉 +INR ' . $amtFormatted . ' Credited to Wallet!',
            'Earned from ' . $app['app_uid'] . ' (' . $app['customer_name'] . '). Balance is ready to withdraw.',
            'wallet',
            $walletId,
            'pulseflow://wallet'
        );
    }

    public static function reverseCommissionForApplication(PDO $pdo, array $app, int $adminId, string $reason = ''): float
    {
        $appId = (int) $app['id'];
        $agentId = (int) $app['agent_id'];
        $walletId = AuthEngine::ensureWallet($pdo, $agentId);
        $pdo->prepare('SELECT id FROM wallets WHERE id = ? FOR UPDATE')->execute([$walletId]);

        $net = self::getNetApplicationCommission($pdo, $appId);
        if ($net <= 0) {
            return 0.0;
        }

        $refId = 'REV_' . strtoupper(bin2hex(random_bytes(6)));
        $desc = 'Commission reversal for ' . $app['app_uid'] . ($reason !== '' ? (': ' . $reason) : '');
        $ins = $pdo->prepare(
            'INSERT INTO wallet_transactions
             (wallet_id, user_id, application_id, tx_type, category, amount, reference_id, description, created_by)
             VALUES (?, ?, ?, "debit", "adjustment", ?, ?, ?, ?)'
        );
        $ins->execute([
            $walletId,
            $agentId,
            $appId,
            $net,
            $refId,
            mb_substr($desc, 0, 250, 'UTF-8'),
            $adminId,
        ]);

        NotificationEngine::notifyUser(
            $agentId,
            'commission_reversed',
            'Commission Reversed: ' . number_format($net, 2),
            'Reversed for ' . $app['app_uid'] . ($reason !== '' ? (' (' . $reason . ')') : ''),
            'wallet',
            $walletId,
            'pulseflow://wallet'
        );

        return $net;
    }

    public static function listTransactions(?int $userId = null, int $limit = 200, int $offset = 0): array
    {
        $pdo = Database::pdo();
        $limit = max(10, min(500, $limit));
        $offset = max(0, $offset);
        $sql = 'SELECT wt.*, u.full_name AS user_name, u.mobile AS user_mobile, a.app_uid
                FROM wallet_transactions wt
                INNER JOIN users u ON u.id = wt.user_id
                LEFT JOIN applications a ON a.id = wt.application_id';
        $params = [];
        if ($userId !== null) {
            $sql .= ' WHERE wt.user_id = ?';
            $params[] = $userId;
        }
        $sql .= ' ORDER BY wt.created_at DESC, wt.id DESC LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['wallet_id'] = (int) $r['wallet_id'];
            $r['user_id'] = (int) $r['user_id'];
            $r['application_id'] = $r['application_id'] !== null ? (int) $r['application_id'] : null;
            $r['withdrawal_id'] = $r['withdrawal_id'] !== null ? (int) $r['withdrawal_id'] : null;
            $r['amount'] = (float) $r['amount'];
        }
        return $rows;
    }

    public static function listWalletsWithBalances(): array
    {
        $pdo = Database::pdo();
        $sql = 'SELECT u.id AS user_id, u.full_name, u.mobile, u.status,
                       w.id AS wallet_id, COALESCE(w.currency, "INR") AS currency,
                       COALESCE(SUM(CASE WHEN wt.tx_type = "credit" THEN wt.amount ELSE 0 END), 0) AS total_credits,
                       COALESCE(SUM(CASE WHEN wt.tx_type = "debit" THEN wt.amount ELSE 0 END), 0) AS total_debits,
                       COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.wallet_id = w.id AND wr.status IN ("pending","approved")), 0) AS pending_withdrawals
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id AND r.slug = "field_agent"
                LEFT JOIN wallets w ON w.user_id = u.id
                LEFT JOIN wallet_transactions wt ON wt.wallet_id = w.id
                GROUP BY u.id, w.id, w.currency
                ORDER BY total_credits DESC, u.id DESC';
        $rows = $pdo->query($sql)->fetchAll();
        foreach ($rows as &$r) {
            $credits = (float) $r['total_credits'];
            $debits = (float) $r['total_debits'];
            $pending = (float) $r['pending_withdrawals'];
            $r['total_credits'] = round($credits, 2);
            $r['total_debits'] = round($debits, 2);
            $r['pending_withdrawals'] = round($pending, 2);
            $r['available_balance'] = round(max(0.0, $credits - $debits - $pending), 2);
        }
        return $rows;
    }

    public static function requestWithdrawal(array $agent, float $amount, string $method, array $payoutDetails): array
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            Response::error('Withdrawal amount must be greater than zero.', 422);
        }

        $method = Validator::cleanString($method ?: 'bank_transfer', 60);

        return Database::transaction(function (PDO $pdo) use ($agent, $amount, $method, $payoutDetails): array {
            $minStmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "min_withdrawal_amount" LIMIT 1');
            $minStmt->execute();
            $minAmount = (float) ($minStmt->fetchColumn() ?: 100);
            if ($amount < $minAmount) {
                Response::error('Minimum withdrawal amount is ' . number_format($minAmount, 2) . '.', 422);
            }

            $walletId = AuthEngine::ensureWallet($pdo, (int) $agent['id']);
            $pdo->prepare('SELECT id FROM wallets WHERE id = ? FOR UPDATE')->execute([$walletId]);

            $dupWr = $pdo->prepare(
                'SELECT id FROM withdrawal_requests
                 WHERE user_id = ? AND amount = ? AND payout_method = ?
                   AND status IN ("pending", "approved")
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND)
                 LIMIT 1'
            );
            $dupWr->execute([(int) $agent['id'], $amount, $method]);
            if ($dupWr->fetchColumn() !== false) {
                Response::error('Duplicate withdrawal request submitted too quickly. Please wait 60 seconds.', 409);
            }

            $summary = self::getWalletSummary((int) $agent['id'], $pdo);
            if ($amount > $summary['available_balance']) {
                Response::error('Insufficient available balance (' . number_format($summary['available_balance'], 2) . ').', 422);
            }

            $reqUid = 'WDR' . strtoupper(bin2hex(random_bytes(5)));
            $ins = $pdo->prepare(
                'INSERT INTO withdrawal_requests (request_uid, user_id, wallet_id, amount, payout_method, payout_details_json, status)
                 VALUES (?, ?, ?, ?, ?, ?, "pending")'
            );
            $ins->execute([
                $reqUid,
                (int) $agent['id'],
                $walletId,
                $amount,
                $method,
                json_encode($payoutDetails, JSON_UNESCAPED_UNICODE),
            ]);
            $wrId = (int) $pdo->lastInsertId();

            NotificationEngine::notifyRole(
                'super_admin',
                'withdrawal_requested',
                'Withdrawal Requested: ' . $reqUid,
                $agent['full_name'] . ' requested ' . number_format($amount, 2),
                'withdrawal',
                $wrId
            );

            Security::auditLog((int) $agent['id'], 'withdrawal.requested', 'withdrawal', $wrId, ['amount' => $amount]);

            return ['id' => $wrId, 'request_uid' => $reqUid, 'amount' => $amount, 'status' => 'pending'];
        });
    }

    public static function listWithdrawals(?int $userId = null, int $limit = 200, int $offset = 0): array
    {
        $pdo = Database::pdo();
        $limit = max(10, min(500, $limit));
        $offset = max(0, $offset);
        $sql = 'SELECT wr.*, u.full_name AS agent_name, u.mobile AS agent_mobile, rev.full_name AS reviewer_name
                FROM withdrawal_requests wr
                INNER JOIN users u ON u.id = wr.user_id
                LEFT JOIN users rev ON rev.id = wr.reviewed_by';
        $params = [];
        if ($userId !== null) {
            $sql .= ' WHERE wr.user_id = ?';
            $params[] = $userId;
        }
        $sql .= ' ORDER BY wr.created_at DESC, wr.id DESC LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['user_id'] = (int) $r['user_id'];
            $r['wallet_id'] = (int) $r['wallet_id'];
            $r['amount'] = (float) $r['amount'];
            $r['payout_details'] = json_decode((string) $r['payout_details_json'], true) ?: [];
        }
        return $rows;
    }

    public static function listPayoutProfiles(int $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM user_payout_profiles WHERE user_id = ? ORDER BY is_default DESC, id DESC LIMIT 20');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['user_id'] = (int) $r['user_id'];
            $r['is_default'] = !empty($r['is_default']);
        }
        return $rows;
    }

    public static function savePayoutProfile(int $userId, string $label, string $method, string $account, bool $isDefault = false): array
    {
        $cleanLabel = Validator::cleanString($label, 80);
        $cleanMethod = Validator::cleanString($method ?: 'upi', 60);
        $cleanAccount = Validator::cleanString($account, 255);
        if ($cleanLabel === '' || $cleanAccount === '') {
            Response::error('Profile label and account/UPI details are required.', 422);
        }
        return Database::transaction(function (PDO $pdo) use ($userId, $cleanLabel, $cleanMethod, $cleanAccount, $isDefault): array {
            if ($isDefault) {
                $pdo->prepare('UPDATE user_payout_profiles SET is_default = 0 WHERE user_id = ?')->execute([$userId]);
            }
            $ins = $pdo->prepare(
                'INSERT INTO user_payout_profiles (user_id, label, payout_method, payout_account, is_default)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $ins->execute([$userId, $cleanLabel, $cleanMethod, $cleanAccount, $isDefault ? 1 : 0]);
            $id = (int) $pdo->lastInsertId();
            return ['id' => $id, 'label' => $cleanLabel, 'payout_method' => $cleanMethod, 'payout_account' => $cleanAccount, 'is_default' => $isDefault];
        });
    }

    public static function deletePayoutProfile(int $userId, int $profileId): void
    {
        Database::pdo()->prepare('DELETE FROM user_payout_profiles WHERE id = ? AND user_id = ?')->execute([$profileId, $userId]);
    }

    public static function processWithdrawal(int $withdrawalId, int $adminId, string $action, string $paymentRef = '', string $note = ''): array
    {
        if (!in_array($action, ['approve', 'reject', 'mark_paid'], true)) {
            Response::error('Invalid withdrawal action.', 422);
        }

        return Database::transaction(function (PDO $pdo) use ($withdrawalId, $adminId, $action, $paymentRef, $note): array {
            $stmt = $pdo->prepare('SELECT * FROM withdrawal_requests WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$withdrawalId]);
            $wr = $stmt->fetch();
            if (!$wr) {
                Response::error('Withdrawal request not found.', 404);
            }

            $curStatus = (string) $wr['status'];
            if ($action === 'approve') {
                if ($curStatus !== 'pending') {
                    Response::error('Only pending withdrawals can be approved.', 409);
                }
                $pdo->prepare('UPDATE withdrawal_requests SET status = "approved", admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?')
                    ->execute([$note !== '' ? $note : null, $adminId, $withdrawalId]);
                $newStatus = 'approved';
            } elseif ($action === 'reject') {
                if (!in_array($curStatus, ['pending', 'approved'], true)) {
                    Response::error('Only pending or approved withdrawals can be rejected.', 409);
                }
                $pdo->prepare('UPDATE withdrawal_requests SET status = "rejected", admin_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?')
                    ->execute([$note !== '' ? $note : null, $adminId, $withdrawalId]);
                $newStatus = 'rejected';
            } else {
                // mark_paid
                if (!in_array($curStatus, ['pending', 'approved'], true)) {
                    Response::error('Withdrawal cannot be marked paid from status ' . $curStatus . '.', 409);
                }
                $ref = Validator::cleanString($paymentRef, 120);
                if ($ref === '') {
                    $ref = 'PAY_' . strtoupper(bin2hex(random_bytes(5)));
                }
                $pdo->prepare('UPDATE withdrawal_requests SET status = "paid", payment_reference = ?, admin_note = ?, reviewed_by = COALESCE(reviewed_by, ?), reviewed_at = COALESCE(reviewed_at, NOW()), paid_at = NOW() WHERE id = ?')
                    ->execute([$ref, $note !== '' ? $note : null, $adminId, $withdrawalId]);

                $txRef = 'WDR_' . strtoupper(bin2hex(random_bytes(6)));
                $pdo->prepare(
                    'INSERT INTO wallet_transactions
                     (wallet_id, user_id, withdrawal_id, tx_type, category, amount, reference_id, description, created_by)
                     VALUES (?, ?, ?, "debit", "withdrawal", ?, ?, ?, ?)'
                )->execute([
                    (int) $wr['wallet_id'],
                    (int) $wr['user_id'],
                    $withdrawalId,
                    (float) $wr['amount'],
                    $txRef,
                    'Withdrawal paid (' . $wr['request_uid'] . ') Ref: ' . $ref,
                    $adminId,
                ]);
                $newStatus = 'paid';
            }

            $wAmt = number_format((float) $wr['amount'], 0);
            $wTitle = match ($newStatus) {
                'paid' => '💸 Payout Sent! INR ' . $wAmt . ' Transferred',
                'approved' => '✅ Payout Approved · INR ' . $wAmt,
                default => '⚠️ Withdrawal Declined · INR ' . $wAmt,
            };
            $wBody = match ($newStatus) {
                'paid' => 'Your withdrawal (' . $wr['request_uid'] . ') is completed.' . ($paymentRef !== '' ? (' Ref: ' . $paymentRef) : ''),
                'approved' => 'Admin approved ' . $wr['request_uid'] . '. Transfer processing shortly.',
                default => $wr['request_uid'] . ' was declined' . ($adminNote !== '' ? (': ' . $adminNote) : '. Balance remains in wallet.'),
            };
            NotificationEngine::notifyUser(
                (int) $wr['user_id'],
                'withdrawal_' . $newStatus,
                $wTitle,
                $wBody,
                'withdrawal',
                $withdrawalId,
                'pulseflow://wallet'
            );

            Security::auditLog($adminId, 'withdrawal.' . $action, 'withdrawal', $withdrawalId);

            return ['id' => $withdrawalId, 'status' => $newStatus];
        });
    }
}
