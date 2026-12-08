<?php
declare(strict_types=1);
require_once __DIR__ . '/UserAccess.php';

/** Password recovery using the protected Administrator's saved recovery email. */
final class PasswordRecoveryService
{
    private const OTP_LIFETIME_MINUTES = 5;
    private const RATE_WINDOW_MINUTES = 15;
    private const RATE_BLOCK_MINUTES = 15;
    private const RATE_LIMITS = [
        'password_reset_request' => ['account' => 3, 'ip' => 20],
        'password_reset_verify' => ['account' => 10, 'ip' => 30],
    ];

    public function requestCode(string $username, string $ip): void
    {
        $pdo = get_db_connection();
        $username = $this->normalizeUsername($username);
        $accountKey = $this->accountHmac($username);
        if ($this->rateLimited($pdo, 'password_reset_request', $accountKey, $this->ipRateKey($ip))) { return; }

        if (!$this->validUsername($username)) { return; }
        (new PasswordRecoveryQueue())->enqueueRecoveryRequest($username);
    }

    /** Worker-only delivery; current account and saved recipient are revalidated. */
    public function deliverQueuedRequest(array $job): ?array
    {
        if (($job['purpose'] ?? 'password_reset') !== 'password_reset') { return null; }
        $username = $this->normalizeUsername(is_string($job['username'] ?? null) ? $job['username'] : '');
        $otp = is_string($job['otp'] ?? null) ? $job['otp'] : '';
        if (!$this->validUsername($username) || !preg_match('/^[0-9]{6}$/D', $otp)) { return null; }

        $pdo = get_db_connection();
        $query = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $query->execute([$username]);
        $user = $query->fetch();
        if (!$this->recoverable($user)) { return null; }

        $administrator = UserAccess::protectedAdministrator();
        $email = $administrator['recovery_email'] ?? '';
        if (!$administrator || !is_string($email)
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) { return null; }

        $userId = (int)$user['id'];
        $queue = new PasswordRecoveryQueue();
        $pdo->beginTransaction();
        try {
            $fields = UserAccess::ready() ? '*, UNIX_TIMESTAMP(recovery_invalidated_at)*1000000 AS recovery_cutoff' : '*';
            $lock = $pdo->prepare('SELECT '.$fields.' FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
            $lock->execute([$userId]);
            $lockedUser = $lock->fetch();
            $queuedOrder = filter_var($job['queued_order'] ?? null, FILTER_VALIDATE_INT);
            if (!$this->recoverable($lockedUser) || (!empty($lockedUser['recovery_cutoff']) && ($queuedOrder === false || $queuedOrder <= (float)$lockedUser['recovery_cutoff']))) {
                $pdo->commit();
                return null;
            }

            // A published marker is reusable only when its exact OTP row remains
            // unconsumed, under the attempt limit, and unexpired in the database.
            $otpId = 0;
            $expiresAt = 0;
            $deliveryOtp = '';
            foreach ($queue->activeMarkersForUsername($username) as $marker) {
                if ((int)($marker['user_id'] ?? 0) !== $userId || !is_int($marker['otp_id'] ?? null)
                    || !is_int($marker['expires_at'] ?? null) || $marker['expires_at'] <= time()) { continue; }
                $markerOtp = is_string($marker['otp'] ?? null) ? $marker['otp'] : '';
                if (!preg_match('/^[0-9]{6}$/D', $markerOtp)) { continue; }
                $lookup = $pdo->prepare("SELECT id, otp_hmac, incorrect_attempts, is_consumed, UNIX_TIMESTAMP(expires_at) AS expires_epoch FROM password_reset_otps WHERE id = ? AND user_id = ? AND purpose = 'password_reset' LIMIT 1 FOR UPDATE");
                $lookup->execute([(int)$marker['otp_id'], $userId]);
                $record = $lookup->fetch();
                if (!$this->isReusableActiveMarker($marker, $record, $userId)) { continue; }
                $otpId = (int)$record['id'];
                $expiresAt = (int)$record['expires_epoch'];
                $deliveryOtp = $markerOtp;
                break;
            }

            if ($otpId === 0) {
                // Clear stale markers before publishing a replacement code.
                $queue->invalidateActiveForUsername($username);
                $otpHash = $this->otpHash($userId, $otp);
                // A retry after SMTP failure reuses its original row and expiry.
                $existing = $pdo->prepare("SELECT id, incorrect_attempts, is_consumed, UNIX_TIMESTAMP(expires_at) AS expires_epoch FROM password_reset_otps WHERE user_id = ? AND purpose = 'password_reset' AND otp_hmac = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $existing->execute([$userId, $otpHash]);
                $record = $existing->fetch();
                if ($record) {
                    if ((int)$record['is_consumed'] === 1 || (int)$record['incorrect_attempts'] >= 5
                        || (int)$record['expires_epoch'] <= time()) {
                        $pdo->commit();
                        return null;
                    }
                    $otpId = (int)$record['id'];
                    $expiresAt = (int)$record['expires_epoch'];
                    $deliveryOtp = $otp;
                } else {
                    $consume = $pdo->prepare("UPDATE password_reset_otps SET is_consumed = 1 WHERE user_id = ? AND purpose = 'password_reset' AND is_consumed = 0");
                    $consume->execute([$userId]);
                    $insert = $pdo->prepare("INSERT INTO password_reset_otps (user_id, purpose, otp_hmac, expires_at) VALUES (?, 'password_reset', ?, DATE_ADD(NOW(), INTERVAL " . self::OTP_LIFETIME_MINUTES . " MINUTE))");
                    $insert->execute([$userId, $otpHash]);
                    $otpId = (int)$pdo->lastInsertId();
                    $expiry = $pdo->prepare('SELECT UNIX_TIMESTAMP(expires_at) FROM password_reset_otps WHERE id = ?');
                    $expiry->execute([$otpId]);
                    $expiresAt = (int)$expiry->fetchColumn();
                    $deliveryOtp = $otp;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }

        if ($expiresAt <= time() + 10) { return null; }

        (new SmtpEmailService())->sendText(
            $email,
            'Password recovery code',
            "Your password recovery code is {$deliveryOtp}. It expires five minutes after issuance. If you did not request this code, you can ignore this message."
        );
        return ['user_id' => $userId, 'otp_id' => $otpId, 'expires_at' => $expiresAt, 'otp' => $deliveryOtp];
    }

    /** Return only a short-lived server-side grant after a valid code; the OTP remains one-use at reset. */
    public function verifyCode(string $username, string $otp, string $ip): ?array
    {
        $pdo = get_db_connection();
        $username = $this->normalizeUsername($username);
        $validUsername = $this->validUsername($username);
        $accountKey = $this->accountHmac($username);
        if ($this->rateLimited($pdo, 'password_reset_verify', $accountKey, $this->ipRateKey($ip))) { return null; }
        if (!$validUsername || strlen($otp) !== 6 || !preg_match('/^[0-9]{6}$/D', $otp)) { return null; }

        $queue = new PasswordRecoveryQueue();
        $accountLock = $queue->lockAccount($username);
        try {
        $pdo->beginTransaction();
        try {
            $userQuery = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1 FOR UPDATE');
            $userQuery->execute([$username]);
            $user = $userQuery->fetch();
            if (!$this->recoverable($user)) {
                $pdo->commit();
                return null;
            }

            $otpQuery = $pdo->prepare("SELECT id, otp_hmac, incorrect_attempts, is_consumed, UNIX_TIMESTAMP(expires_at) AS expires_epoch FROM password_reset_otps WHERE user_id = ? AND purpose = 'password_reset' AND is_consumed = 0 AND expires_at > NOW() AND incorrect_attempts < 5 ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $otpQuery->execute([(int)$user['id']]);
            $record = $otpQuery->fetch();
            if (!$record) {
                $pdo->commit();
                return null;
            }

            $candidate = $this->otpHash((int)$user['id'], $otp);
            if (!hash_equals((string)$record['otp_hmac'], $candidate)) {
                $attempts = min(5, (int)$record['incorrect_attempts'] + 1);
                $update = $pdo->prepare('UPDATE password_reset_otps SET incorrect_attempts = ?, is_consumed = ? WHERE id = ? AND is_consumed = 0');
                $update->execute([$attempts, $attempts >= 5 ? 1 : 0, (int)$record['id']]);
                $pdo->commit();
                if ($attempts >= 5) {
                    $queue->invalidateActiveForUsername($username);
                }
                return null;
            }

            $grant = ['user_id' => (int)$user['id'], 'auth_version'=>(string)$user['auth_version'], 'otp_id' => (int)$record['id'], 'expires_at' => (int)$record['expires_epoch'], 'account_hmac' => $accountKey, 'username' => $username];
            $pdo->commit();
            return $grant;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        } finally {
            $queue->unlockAccount($accountLock);
        }
    }

    public function resetPassword(array $grant, string $password, string $confirmation, string $ip): void
    {
        $userId = filter_var($grant['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $otpId = filter_var($grant['otp_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $expiresAt = filter_var($grant['expires_at'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $accountKey = $grant['account_hmac'] ?? null;
        $username = is_string($grant['username'] ?? null) ? $this->normalizeUsername($grant['username']) : '';
        if ($userId === false || $otpId === false || $expiresAt === false || $expiresAt <= time()
            || !$this->validUsername($username) || !is_string($accountKey) || !preg_match('/^[a-f0-9]{64}$/D', $accountKey)
            || !hash_equals($this->accountHmac($username), $accountKey)) {
            throw new InvalidArgumentException('The recovery session has expired. Request a new code.');
        }
        $pdo = get_db_connection();
        if ($this->rateLimited($pdo, 'password_reset_verify', $accountKey, $this->ipRateKey($ip))) {
            throw new InvalidArgumentException('The recovery session has expired. Request a new code.');
        }
        $hash = self::newPassword($password, $confirmation);

        $queue = new PasswordRecoveryQueue();
        $accountLock = $queue->lockAccount($username);
        try {
        $pdo->beginTransaction();
        try {
            // Keep the same user-then-OTP lock order used by issuance and verification.
            $userLock = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
            $userLock->execute([$userId]);
            $user = $userLock->fetch();
            if (!$this->recoverable($user) || !is_string($grant['auth_version'] ?? null) || !hash_equals((string)$user['auth_version'], $grant['auth_version']) || !hash_equals($username, $this->normalizeUsername((string)$user['username']))) { throw new InvalidArgumentException('The recovery session has expired. Request a new code.'); }

            $otpLock = $pdo->prepare("SELECT id FROM password_reset_otps WHERE id = ? AND user_id = ? AND purpose = 'password_reset' AND is_consumed = 0 AND incorrect_attempts < 5 AND expires_at > NOW() LIMIT 1 FOR UPDATE");
            $otpLock->execute([$otpId, $userId]);
            if (!$otpLock->fetchColumn()) { throw new InvalidArgumentException('The recovery session has expired. Request a new code.'); }
            if (password_verify($password, (string)$user['password_hash'])) {
                throw new InvalidArgumentException('Choose a different new password.');
            }

            $consume = $pdo->prepare("UPDATE password_reset_otps SET is_consumed = 1 WHERE user_id = ? AND purpose = 'password_reset' AND is_consumed = 0");
            $consume->execute([$userId]);
            $cutoff = UserAccess::ready() ? ', recovery_invalidated_at=NOW(6)' : '';
            $update = $pdo->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1'.$cutoff.' WHERE id = ? AND is_active = 1 AND auth_version < 4294967295');
            $update->execute([$hash, $userId]);
            if ($update->rowCount() !== 1) { throw new RuntimeException('The password could not be reset.'); }
            $pdo->commit();
            try {
                $queue->invalidateActiveForUsername((string)$user['username']);
            } catch (Throwable $cleanupException) {
                error_log('Password recovery active marker cleanup failed: ' . get_class($cleanupException));
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        } finally {
            $queue->unlockAccount($accountLock);
        }
    }

    private function rateLimited(PDO $pdo, string $operation, string $accountKey, string $ipKey): bool
    {
        $policy = self::RATE_LIMITS[$operation] ?? null;
        if (!is_array($policy)) { throw new LogicException('Unknown password recovery rate-limit operation.'); }
        $pdo->beginTransaction();
        try {
            // Check and count the IP first, so a blocked source cannot create
            // one persistent account-key row for every username it submits.
            $limited = $this->consumeRateLimitScope($pdo, $operation, 'ip', $ipKey, (int)$policy['ip']);
            if (!$limited) {
                $limited = $this->consumeRateLimitScope($pdo, $operation, 'account', $accountKey, (int)$policy['account']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }

        // Cleanup is outside the rate-limit transaction so it cannot roll back
        // a just-counted request. The predicates retain any live window/block.
        $this->cleanupExpiredRateLimits($pdo);
        return $limited;
    }

    private function consumeRateLimitScope(PDO $pdo, string $operation, string $scope, string $keyHmac, int $limit): bool
    {
        $insert = $pdo->prepare('INSERT IGNORE INTO password_reset_rate_limits (operation, scope, key_hmac, window_started_at, attempt_count) VALUES (?, ?, ?, NOW(), 0)');
        $insert->execute([$operation, $scope, $keyHmac]);
        $select = $pdo->prepare('SELECT attempt_count, blocked_until, (blocked_until IS NOT NULL AND blocked_until > NOW()) AS is_blocked, (window_started_at <= DATE_SUB(NOW(), INTERVAL ' . self::RATE_WINDOW_MINUTES . ' MINUTE)) AS is_expired FROM password_reset_rate_limits WHERE operation = ? AND scope = ? AND key_hmac = ? FOR UPDATE');
        $select->execute([$operation, $scope, $keyHmac]);
        $row = $select->fetch();
        if (!$row) { throw new RuntimeException('Rate-limit state is unavailable.'); }

        $attempts = (int)$row['attempt_count'];
        if ((int)$row['is_expired'] === 1) {
            $reset = $pdo->prepare('UPDATE password_reset_rate_limits SET window_started_at = NOW(), attempt_count = 0, blocked_until = NULL WHERE operation = ? AND scope = ? AND key_hmac = ?');
            $reset->execute([$operation, $scope, $keyHmac]);
            $attempts = 0;
        } elseif ((int)$row['is_blocked'] === 1) {
            return true;
        }

        if ($attempts >= $limit) {
            $block = $pdo->prepare('UPDATE password_reset_rate_limits SET blocked_until = DATE_ADD(NOW(), INTERVAL ' . self::RATE_BLOCK_MINUTES . ' MINUTE) WHERE operation = ? AND scope = ? AND key_hmac = ?');
            $block->execute([$operation, $scope, $keyHmac]);
            return true;
        }

        $increment = $pdo->prepare('UPDATE password_reset_rate_limits SET attempt_count = attempt_count + 1 WHERE operation = ? AND scope = ? AND key_hmac = ?');
        $increment->execute([$operation, $scope, $keyHmac]);
        return false;
    }

    private function cleanupExpiredRateLimits(PDO $pdo): void
    {
        // Extra updated_at age is conservative; active windows and active blocks
        // are explicitly excluded even if this cleanup runs concurrently.
        $retentionMinutes = self::RATE_WINDOW_MINUTES + self::RATE_BLOCK_MINUTES;
        $cleanup = $pdo->prepare('DELETE FROM password_reset_rate_limits WHERE window_started_at <= DATE_SUB(NOW(), INTERVAL ' . self::RATE_WINDOW_MINUTES . ' MINUTE) AND (blocked_until IS NULL OR blocked_until <= NOW()) AND updated_at <= DATE_SUB(NOW(), INTERVAL ' . $retentionMinutes . ' MINUTE) ORDER BY updated_at LIMIT 500');
        $cleanup->execute();
    }

    private function accountHmac(string $username): string
    {
        return hash_hmac('sha256', "password-recovery-account\0" . $this->normalizeUsername($username), self::hmacKey());
    }

    private function ipRateKey(string $ip): string
    {
        $packed = @inet_pton($ip);
        return hash_hmac('sha256', "password-recovery-ip\0" . ($packed === false ? 'unknown' : $packed), self::hmacKey());
    }

    private function otpHash(int $userId, string $otp): string
    {
        return hash_hmac('sha256', 'otp|password_reset|' . $userId . '|' . $otp, self::hmacKey());
    }

    /** Marker metadata alone is insufficient; the matching database OTP must still be usable. */
    private function isReusableActiveMarker(array $marker, array|false $record, int $userId): bool
    {
        $otp = $marker['otp'] ?? null;
        $otpId = $marker['otp_id'] ?? null;
        $expiresAt = $marker['expires_at'] ?? null;
        if (!is_array($record) || !is_string($otp) || !preg_match('/^[0-9]{6}$/D', $otp)
            || !is_int($otpId) || $otpId < 1 || !is_int($expiresAt) || $expiresAt <= time()
            || (int)($record['id'] ?? 0) !== $otpId
            || (int)($record['is_consumed'] ?? 1) !== 0
            || (int)($record['incorrect_attempts'] ?? 5) >= 5
            || (int)($record['expires_epoch'] ?? 0) <= time()
            || (int)$record['expires_epoch'] !== $expiresAt
            || !is_string($record['otp_hmac'] ?? null)) {
            return false;
        }
        return hash_equals($record['otp_hmac'], $this->otpHash($userId, $otp));
    }

    private static function hmacKey(): string
    {
        $configured = getenv('PASSWORD_RESET_HMAC_KEY');
        if (!is_string($configured) || !preg_match('/^[a-fA-F0-9]{64}$/D', $configured)) {
            throw new RuntimeException('Password recovery is not configured.');
        }
        $key = hex2bin($configured);
        if (!is_string($key) || strlen($key) !== 32) { throw new RuntimeException('Password recovery is not configured.'); }
        return $key;
    }

    private function validUsername(string $username): bool
    {
        return strlen($username) >= 3 && strlen($username) <= 80
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{2,79}$/D', $username) === 1;
    }

    private function normalizeUsername(string $username): string
    {
        return strtolower(trim($username));
    }

    private function recoverable(array|false $user): bool
    {
        return is_array($user) && empty($user['deleted_at']) && (int)($user['is_active'] ?? 0) === 1
            && (!UserAccess::ready() || !empty($user['role_id']));
    }

    private static function newPassword(string $password, string $confirmation): string
    {
        if (strlen($password) > 72 || mb_strlen($password) < 12 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new InvalidArgumentException('Use a password with at least 12 characters, at most 72 bytes, and no control characters.');
        }
        if (!hash_equals($password, $confirmation)) { throw new InvalidArgumentException('The new password and confirmation do not match.'); }
        return password_hash($password, PASSWORD_DEFAULT);
    }
}
