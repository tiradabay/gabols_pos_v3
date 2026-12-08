<?php
declare(strict_types=1);

/** Encrypted, filesystem-backed queue. Queue files are required to live outside APP_ROOT. */
final class PasswordRecoveryQueue
{
    private const CIPHER = 'aes-256-gcm';
    private const AAD_PREFIX = 'gabols-pos-password-recovery-queue:v1:';
    private const MAX_ATTEMPTS = 4;
    private const MAX_JOB_AGE_SECONDS = 300;
    private const STALE_CLAIM_SECONDS = 120;
    private const RETRY_DELAYS = [15, 30, 60];

    private string $root;
    private string $key;
    private int $maxJobs;

    public function __construct()
    {
        $configuredPath = getenv('PASSWORD_RESET_QUEUE_PATH');
        if (!is_string($configuredPath) || trim($configuredPath) === '' || !self::isAbsolutePath($configuredPath)) {
            throw new RuntimeException('Password recovery queue path is not configured.');
        }
        $root = realpath($configuredPath);
        $appRoot = realpath(APP_ROOT);
        $documentRoot = is_string($_SERVER['DOCUMENT_ROOT'] ?? null) && $_SERVER['DOCUMENT_ROOT'] !== ''
            ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        if ($root === false || $appRoot === false || !is_dir($root) || !is_writable($root)
            || self::isSameOrChildPath($root, $appRoot)
            || ($documentRoot !== false && self::isSameOrChildPath($root, $documentRoot))) {
            throw new RuntimeException('Password recovery queue path must be writable and outside the project and web directories.');
        }

        $encodedKey = getenv('PASSWORD_RESET_QUEUE_KEY');
        if (!is_string($encodedKey) || !preg_match('/^[a-fA-F0-9]{64}$/D', $encodedKey)) {
            throw new RuntimeException('Password recovery queue encryption is not configured.');
        }
        $key = hex2bin($encodedKey);
        if (!is_string($key) || strlen($key) !== 32 || !extension_loaded('openssl')) {
            throw new RuntimeException('Password recovery queue encryption is unavailable.');
        }

        $this->root = $root;
        $this->key = $key;
        $capacity = getenv('PASSWORD_RESET_QUEUE_MAX_JOBS');
        if ($capacity === false || $capacity === '') { $capacity = '500'; }
        if (!is_string($capacity) || !preg_match('/^[0-9]{1,5}$/D', $capacity)
            || (int)$capacity < 1 || (int)$capacity > 10000) {
            throw new RuntimeException('Password recovery queue capacity is invalid.');
        }
        $this->maxJobs = (int)$capacity;

        foreach (['pending', 'processing', 'active'] as $name) {
            $directory = $this->root . DIRECTORY_SEPARATOR . $name;
            if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
                throw new RuntimeException('Password recovery queue storage is unavailable.');
            }
            $resolvedDirectory = realpath($directory);
            if ($resolvedDirectory === false || !self::isSameOrChildPath($resolvedDirectory, $this->root)
                || self::isSameOrChildPath($this->root, $resolvedDirectory)) {
                throw new RuntimeException('Password recovery queue storage is invalid.');
            }
        }
    }

    /** Queueing never performs an account lookup or SMTP operation. */
    public function enqueueRecoveryRequest(string $username): string
    {
        $username = strtolower(trim($username));
        $lock = $this->lockFile('enqueue.lock');
        try {
            $this->cleanupExpiredActive();
            $existing = $this->findExistingForUsername($username);
            if ($existing !== null) { return $existing; }

            $count = 0;
            foreach (['pending', 'processing', 'active'] as $name) {
                $count += count(glob($this->directory($name) . DIRECTORY_SEPARATOR . '*.job') ?: []);
            }
            if ($count >= $this->maxJobs) { throw new RuntimeException('Password recovery queue is full.'); }

            $jobId = bin2hex(random_bytes(16));
            $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $payload = ['version' => 1, 'username' => $username, 'otp' => $otp,
                'queued_at' => time(), 'queued_order' => (int)floor(microtime(true) * 1000000)];
            $fileName = $jobId . '.0.' . time() . '.job';
            $this->atomicCreate($this->directory('pending') . DIRECTORY_SEPARATOR . $fileName, $this->encrypt($payload, $jobId));
            return $jobId;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Remove the encrypted active marker after its OTP is consumed or locked. */
    public function invalidateActiveForUsername(string $username): void
    {
        $username = strtolower(trim($username));
        $lock = $this->lockFile('enqueue.lock');
        try {
            foreach (glob($this->directory('active') . DIRECTORY_SEPARATOR . '*.job') ?: [] as $path) {
                $parts = $this->parseFileName(basename($path));
                if ($parts === null) { continue; }
                try {
                    $payload = $this->decryptFile($path, $parts['id']);
                } catch (Throwable) {
                    continue;
                }
                if (($payload['username'] ?? null) === $username) { @unlink($path); }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Do not let an invalidated job deduplicate a fresh post-change request. */
    public function invalidatePasswordRequestsBefore(int $cutoff): void
    {
        $lock = $this->lockFile('enqueue.lock');
        try {
            foreach (['pending', 'processing', 'active'] as $directoryName) {
                foreach (glob($this->directory($directoryName).DIRECTORY_SEPARATOR.'*.job') ?: [] as $path) {
                    $parts = $this->parseFileName(basename($path));
                    if ($parts === null) { continue; }
                    try { $payload = $this->decryptFile($path, $parts['id']); }
                    catch (Throwable) { continue; }
                    if (($payload['purpose'] ?? 'password_reset') !== 'password_reset') { continue; }
                    $order = filter_var($payload['queued_order'] ?? null, FILTER_VALIDATE_INT);
                    $queuedAt = filter_var($payload['queued_at'] ?? null, FILTER_VALIDATE_INT);
                    if ($order === false && $queuedAt !== false) { $order = $queuedAt * 1000000; }
                    if ($order !== false && $order <= $cutoff && !@unlink($path) && is_file($path)) {
                        throw new RuntimeException('Invalidated recovery queue cleanup failed.');
                    }
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return resource */
    public function lockAccount(string $username)
    {
        $username = strtolower(trim($username));
        $lockId = hash_hmac('sha256', "password-recovery-account-lock\0" . $username, $this->key);
        return $this->lockFile('account-' . $lockId . '.lock');
    }

    /** @param resource $lock */
    public function unlockAccount($lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<array<string,mixed>> */
    public function activeMarkersForUsername(string $username): array
    {
        $username = strtolower(trim($username));
        $lock = $this->lockFile('enqueue.lock');
        try {
            $markers = [];
            foreach (glob($this->directory('active') . DIRECTORY_SEPARATOR . '*.job') ?: [] as $path) {
                $parts = $this->parseFileName(basename($path));
                if ($parts === null || $parts['next_at'] <= time()) { continue; }
                try {
                    $payload = $this->decryptFile($path, $parts['id']);
                } catch (Throwable) {
                    continue;
                }
                if (($payload['username'] ?? null) !== $username
                    || !is_string($payload['otp'] ?? null)
                    || !preg_match('/^[0-9]{6}$/D', $payload['otp'])) { continue; }
                $payload['job_id'] = $parts['id'];
                $payload['expires_at'] = $parts['next_at'];
                $markers[] = $payload;
            }
            return $markers;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Run a bounded batch. Handler exceptions are retried without logging job payloads. */
    public function run(callable $handler, int $limit = 50): int
    {
        $workerLock = $this->lockFile('worker.lock', true);
        if ($workerLock === null) { return 0; }
        $completed = 0;
        try {
            $this->cleanupTemporaryFiles();
            $stateLock = $this->lockFile('enqueue.lock');
            try {
                $this->cleanupExpiredActive();
                $this->recoverStaleClaims();
                $this->deduplicatePendingJobs();
            } finally {
                flock($stateLock, LOCK_UN);
                fclose($stateLock);
            }
            $pending = glob($this->directory('pending') . DIRECTORY_SEPARATOR . '*.job') ?: [];
            sort($pending, SORT_STRING);
            foreach ($pending as $path) {
                if ($completed >= max(1, min(200, $limit))) { break; }
                $name = basename($path);
                $stateLock = $this->lockFile('enqueue.lock');
                try {
                    $parts = $this->parseFileName($name);
                    if ($parts === null) { @unlink($path); continue; }
                    if ($parts['next_at'] > time() || !is_file($path)) { continue; }
                    $processingPath = $this->directory('processing') . DIRECTORY_SEPARATOR . $name;
                    if (!@rename($path, $processingPath)) { continue; }
                    $attempt = $parts['attempt'] + 1;
                    $claimedPath = $this->directory('processing') . DIRECTORY_SEPARATOR
                        . $this->fileName($parts['id'], $attempt, $parts['next_at']);
                    if (!@rename($processingPath, $claimedPath)) { continue; }
                } finally {
                    flock($stateLock, LOCK_UN);
                    fclose($stateLock);
                }

                try {
                    $payload = null;
                    $payload = $this->decryptFile($claimedPath, $parts['id']);
                    $queuedAt = filter_var($payload['queued_at'] ?? null, FILTER_VALIDATE_INT);
                    if (($payload['version'] ?? null) !== 1 || !is_string($payload['username'] ?? null)
                        || !is_string($payload['otp'] ?? null) || !preg_match('/^[0-9]{6}$/D', $payload['otp'])
                        || $queuedAt === false || time() - $queuedAt > self::MAX_JOB_AGE_SECONDS) {
                        @unlink($claimedPath);
                        $completed++;
                        continue;
                    }
                    $accountLock = $this->lockAccount($payload['username']);
                    try {
                        $activeData = $handler($payload);
                        if (is_array($activeData) && is_int($activeData['expires_at'] ?? null)
                            && $activeData['expires_at'] > time() && is_int($activeData['user_id'] ?? null)
                            && is_int($activeData['otp_id'] ?? null) && is_string($activeData['otp'] ?? null)
                            && preg_match('/^[0-9]{6}$/D', $activeData['otp'])) {
                            $activePayload = $payload;
                            $activePayload['otp'] = $activeData['otp'];
                            $activePayload['user_id'] = $activeData['user_id'];
                            $activePayload['otp_id'] = $activeData['otp_id'];
                            $activePayload['expires_at'] = $activeData['expires_at'];
                            $activePath = $this->directory('active') . DIRECTORY_SEPARATOR
                                . $this->fileName($parts['id'], $attempt, $activeData['expires_at']);
                            $stateLock = $this->lockFile('enqueue.lock');
                            try {
                                $this->atomicCreate($activePath, $this->encrypt($activePayload, $parts['id']));
                                @unlink($claimedPath);
                            } finally {
                                flock($stateLock, LOCK_UN);
                                fclose($stateLock);
                            }
                        } else {
                            $stateLock = $this->lockFile('enqueue.lock');
                            try { @unlink($claimedPath); }
                            finally {
                                flock($stateLock, LOCK_UN);
                                fclose($stateLock);
                            }
                        }
                    } finally {
                        $this->unlockAccount($accountLock);
                    }
                    $completed++;
                } catch (Throwable $exception) {
                    error_log('Password recovery queue job failed; job_id=' . $parts['id'] . '; exception=' . get_class($exception));
                    $stateLock = $this->lockFile('enqueue.lock');
                    try {
                        if ($attempt >= self::MAX_ATTEMPTS || !is_array($payload) || !isset($payload['queued_at'])
                            || !is_int($payload['queued_at']) || time() - $payload['queued_at'] > self::MAX_JOB_AGE_SECONDS) {
                            @unlink($claimedPath);
                        } else {
                            $delay = self::RETRY_DELAYS[min($attempt - 1, count(self::RETRY_DELAYS) - 1)];
                            $retryPath = $this->directory('pending') . DIRECTORY_SEPARATOR
                                . $this->fileName($parts['id'], $attempt, time() + $delay);
                            if (!@rename($claimedPath, $retryPath)) { @unlink($claimedPath); }
                        }
                    } finally {
                        flock($stateLock, LOCK_UN);
                        fclose($stateLock);
                    }
                    $completed++;
                }
            }
        } finally {
            flock($workerLock, LOCK_UN);
            fclose($workerLock);
        }
        return $completed;
    }

    private function recoverStaleClaims(): void
    {
        foreach (glob($this->directory('processing') . DIRECTORY_SEPARATOR . '*.job') ?: [] as $path) {
            $parts = $this->parseFileName(basename($path));
            if ($parts === null) { @unlink($path); continue; }
            $modified = @filemtime($path);
            if (!is_int($modified) || time() - $modified < self::STALE_CLAIM_SECONDS) { continue; }
            if ($parts['attempt'] >= self::MAX_ATTEMPTS) { @unlink($path); continue; }
            $retry = $this->directory('pending') . DIRECTORY_SEPARATOR
                . $this->fileName($parts['id'], $parts['attempt'], time());
            @rename($path, $retry);
        }
    }

    private function cleanupExpiredActive(): void
    {
        foreach (glob($this->directory('active') . DIRECTORY_SEPARATOR . '*.job') ?: [] as $path) {
            $parts = $this->parseFileName(basename($path));
            if ($parts === null || $parts['next_at'] <= time()) { @unlink($path); }
        }
    }

    private function findExistingForUsername(string $username): ?string
    {
        foreach (['pending', 'processing'] as $directoryName) {
            $paths = glob($this->directory($directoryName) . DIRECTORY_SEPARATOR . '*.job') ?: [];
            foreach ($paths as $path) {
                $parts = $this->parseFileName(basename($path));
                if ($parts === null) { continue; }
                try {
                    $payload = $this->decryptFile($path, $parts['id']);
                } catch (Throwable) {
                    continue;
                }
                if (($payload['version'] ?? null) !== 1 || ($payload['username'] ?? null) !== $username
                    || !is_string($payload['otp'] ?? null) || !preg_match('/^[0-9]{6}$/D', $payload['otp'])) {
                    continue;
                }
                $queuedAt = filter_var($payload['queued_at'] ?? null, FILTER_VALIDATE_INT);
                if ($queuedAt === false || time() - $queuedAt > self::MAX_JOB_AGE_SECONDS) {
                    continue;
                }
                return $parts['id'];
            }
        }
        return null;
    }

    /** Keep only the newest valid pending OTP job per normalized username. */
    private function deduplicatePendingJobs(): void
    {
        $newestByUsername = [];
        foreach (glob($this->directory('pending') . DIRECTORY_SEPARATOR . '*.job') ?: [] as $path) {
            $parts = $this->parseFileName(basename($path));
            if ($parts === null) { continue; }
            try {
                $payload = $this->decryptFile($path, $parts['id']);
            } catch (Throwable) {
                continue;
            }
            $username = $payload['username'] ?? null;
            $queuedAt = filter_var($payload['queued_at'] ?? null, FILTER_VALIDATE_INT);
            if (($payload['version'] ?? null) !== 1 || !is_string($username)
                || !is_string($payload['otp'] ?? null) || !preg_match('/^[0-9]{6}$/D', $payload['otp'])
                || $queuedAt === false) { continue; }
            $username = strtolower(trim($username));
            $queuedOrder = filter_var($payload['queued_order'] ?? null, FILTER_VALIDATE_INT);
            $candidate = ['path' => $path, 'queued_at' => (int)$queuedAt,
                'queued_order' => $queuedOrder === false ? ((int)$queuedAt * 1000000) : (int)$queuedOrder,
                'mtime' => (int)(@filemtime($path) ?: 0)];
            $previous = $newestByUsername[$username] ?? null;
            if ($previous === null) {
                $newestByUsername[$username] = $candidate;
                continue;
            }
            $candidateIsNewer = [$candidate['queued_order'], $candidate['mtime'], basename($candidate['path'])]
                > [$previous['queued_order'], $previous['mtime'], basename($previous['path'])];
            if ($candidateIsNewer) {
                @unlink($previous['path']);
                $newestByUsername[$username] = $candidate;
            } else {
                @unlink($candidate['path']);
            }
        }
    }

    private function cleanupTemporaryFiles(): void
    {
        foreach (['pending', 'processing'] as $directoryName) {
            foreach (glob($this->directory($directoryName) . DIRECTORY_SEPARATOR . '.tmp-*') ?: [] as $path) {
                $modified = @filemtime($path);
                if (is_int($modified) && time() - $modified >= 3600) { @unlink($path); }
            }
        }
    }

    private function encrypt(array $payload, string $jobId): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $plaintext = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD_PREFIX . $jobId, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Password recovery queue encryption failed.');
        }
        return json_encode(['v' => 1, 'n' => base64_encode($nonce), 't' => base64_encode($tag),
            'c' => base64_encode($ciphertext)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function decryptFile(string $path, string $jobId): array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || strlen($raw) > 16384) { throw new RuntimeException('Queue job is unavailable.'); }
        $envelope = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($envelope) || ($envelope['v'] ?? null) !== 1) { throw new RuntimeException('Queue job is invalid.'); }
        $nonce = is_string($envelope['n'] ?? null) ? base64_decode($envelope['n'], true) : false;
        $tag = is_string($envelope['t'] ?? null) ? base64_decode($envelope['t'], true) : false;
        $ciphertext = is_string($envelope['c'] ?? null) ? base64_decode($envelope['c'], true) : false;
        if (!is_string($nonce) || strlen($nonce) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($ciphertext)) {
            throw new RuntimeException('Queue job is invalid.');
        }
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD_PREFIX . $jobId);
        if (!is_string($plaintext)) { throw new RuntimeException('Queue job authentication failed.'); }
        $payload = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) { throw new RuntimeException('Queue job is invalid.'); }
        return $payload;
    }

    private function lockFile(string $name, bool $nonBlocking = false)
    {
        $handle = @fopen($this->root . DIRECTORY_SEPARATOR . $name, 'c+b');
        if (!is_resource($handle)) { throw new RuntimeException('Password recovery queue lock is unavailable.'); }
        $mode = LOCK_EX | ($nonBlocking ? LOCK_NB : 0);
        if (!flock($handle, $mode)) { fclose($handle); return null; }
        return $handle;
    }

    private function atomicCreate(string $path, string $contents): void
    {
        $temporary = dirname($path) . DIRECTORY_SEPARATOR . '.tmp-' . bin2hex(random_bytes(12));
        $handle = @fopen($temporary, 'xb');
        if (!is_resource($handle)) { throw new RuntimeException('Password recovery queue write failed.'); }
        try {
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if (!is_int($written) || $written < 1) { throw new RuntimeException('Password recovery queue write failed.'); }
                $offset += $written;
            }
            if (!fflush($handle)) { throw new RuntimeException('Password recovery queue write failed.'); }
            if (function_exists('fsync') && !@fsync($handle)) { throw new RuntimeException('Password recovery queue sync failed.'); }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temporary);
            throw $exception;
        }
        fclose($handle);
        if (PHP_OS_FAMILY !== 'Windows') { @chmod($temporary, 0600); }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Password recovery queue publish failed.');
        }
    }

    private function directory(string $name): string
    {
        return $this->root . DIRECTORY_SEPARATOR . $name;
    }

    private function fileName(string $id, int $attempt, int $nextAt): string
    {
        return $id . '.' . $attempt . '.' . $nextAt . '.job';
    }

    private function parseFileName(string $name): ?array
    {
        if (preg_match('/^([a-f0-9]{32})\.([0-4])\.([0-9]{1,12})\.job$/D', $name, $matches) !== 1) { return null; }
        return ['id' => $matches[1], 'attempt' => (int)$matches[2], 'next_at' => (int)$matches[3]];
    }

    private static function isAbsolutePath(string $path): bool
    {
        return preg_match('/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\|\/)/', $path) === 1;
    }

    private static function isSameOrChildPath(string $path, string $parent): bool
    {
        $path = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $parent = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $parent), DIRECTORY_SEPARATOR);
        if (PHP_OS_FAMILY === 'Windows') { $path = strtolower($path); $parent = strtolower($parent); }
        return $path === $parent || str_starts_with($path, $parent . DIRECTORY_SEPARATOR);
    }
}
