<?php
declare(strict_types=1);

/** Shared, private, single-server throttle. Never uses browser sessions as storage. */
final class LoginThrottle
{
    public const LIMIT = 5;
    public const WINDOW = 900;
    public const BLOCK = 900;
    public const RETENTION = 86400;
    private const MAX_ENTRIES = 4096; // Per shard; refuse safely rather than evict active blocks.
    private string $directory;
    private Closure $clock;

    public function __construct(?string $directory = null, ?Closure $clock = null)
    {
        $this->directory = $directory ?? (getenv('APP_LOGIN_THROTTLE_DIR') ?: APP_ROOT . '/storage/security/login-throttle');
        $this->clock = $clock ?? static fn(): int => time();
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Throttle storage unavailable.');
        }
    }

    /** The identifier is normalized before entry; no password is ever passed to this store. */
    public function attempt(string $identifier, string $ip, callable $authenticate): array
    {
        $secret = $this->secret();
        $key = hash_hmac('sha256', strtolower(trim($identifier)), $secret);
        $packedIp = @inet_pton($ip);
        $ipKey = hash_hmac('sha256', 'ip:' . ($packedIp === false ? 'unknown' : bin2hex($packedIp)), $secret);
        $base = $this->directory . '/shard-' . $key[0];
        $lock = @fopen($base . '.lock', 'c+b');
        if ($lock === false) { throw new RuntimeException('Throttle lock unavailable.'); }
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('Throttle lock unavailable.'); }
            $now = ($this->clock)();
            $state = ['version'=>1, 'cleanup_at'=>$now, 'entries'=>[]];
            if (is_file($base . '.json')) {
                $text = @file_get_contents($base . '.json');
                if ($text === false) { throw new RuntimeException('Throttle state unreadable.'); }
                $state = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
                if (($state['version'] ?? null) !== 1 || !is_array($state['entries'] ?? null)
                    || !is_int($state['cleanup_at'] ?? null)) { throw new RuntimeException('Throttle state invalid.'); }
            }
            $dirty = false;
            // Bounded shards, hourly retention cleanup; lock files are never unlinked while in use.
            if ($now - $state['cleanup_at'] >= 3600) {
                foreach ($state['entries'] as $entryKey => $entry) {
                    if (!is_int($entry['last_failed_at'] ?? null) || !is_int($entry['blocked_until'] ?? null)) {
                        throw new RuntimeException('Throttle entry invalid.');
                    }
                    if ($entry['last_failed_at'] <= $now - self::RETENTION && $entry['blocked_until'] <= $now) {
                        unset($state['entries'][$entryKey]);
                    }
                }
                foreach (glob($base . '.*.tmp') ?: [] as $orphan) { @unlink($orphan); }
                $state['cleanup_at'] = $now; $dirty = true;
            }
            $entry = $state['entries'][$key] ?? null;
            if ($entry !== null && (!is_int($entry['failed_attempts'] ?? null)
                || !is_int($entry['first_failed_at'] ?? null) || !is_int($entry['blocked_until'] ?? null)
                || !is_array($entry['ip_failures'] ?? null))) { throw new RuntimeException('Throttle entry invalid.'); }
            if ($entry !== null && $entry['blocked_until'] > $now) {
                if ($dirty) { $this->write($base, $state); }
                return ['success'=>false, 'message'=>'Too many login attempts. Please try again later.'];
            }
            if ($entry === null || $entry['blocked_until'] > 0 || $now - $entry['first_failed_at'] >= self::WINDOW) {
                $entry = ['failed_attempts'=>0, 'first_failed_at'=>$now, 'last_failed_at'=>$now,
                    'blocked_until'=>0, 'ip_failures'=>[]];
            }
            if (!isset($state['entries'][$key]) && count($state['entries']) >= self::MAX_ENTRIES) {
                throw new RuntimeException('Throttle capacity reached.');
            }
            // Hold this shard lock through verification: concurrent sessions cannot pass the check together.
            $result = $authenticate();
            if (!is_array($result) || !is_bool($result['success'] ?? null)) { throw new RuntimeException('Invalid login result.'); }
            if ($result['success']) {
                unset($state['entries'][$key]); // Clears the username and all of its IP pairs.
            } else {
                ++$entry['failed_attempts'];
                $entry['last_failed_at'] = $now;
                $entry['ip_failures'][$ipKey] = ($entry['ip_failures'][$ipKey] ?? 0) + 1;
                if ($entry['failed_attempts'] >= self::LIMIT || $entry['ip_failures'][$ipKey] >= self::LIMIT) {
                    $entry['blocked_until'] = $now + self::BLOCK;
                }
                $state['entries'][$key] = $entry;
            }
            $this->write($base, $state);
            return $result;
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    private function secret(): string
    {
        $file = $this->directory . '/key';
        $handle = @fopen($file, 'c+b');
        if ($handle === false) { throw new RuntimeException('Throttle key unavailable.'); }
        try {
            if (!flock($handle, LOCK_EX)) { throw new RuntimeException('Throttle key lock unavailable.'); }
            $key = stream_get_contents($handle);
            if ($key === '') {
                $key = bin2hex(random_bytes(32));
                if (@fwrite($handle, $key) !== strlen($key) || !@fflush($handle)) {
                    throw new RuntimeException('Throttle key write failed.');
                }
                @chmod($file, 0600);
            }
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) { throw new RuntimeException('Throttle key invalid.'); }
            return $key;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    private function write(string $base, array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $temp = $base . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (@file_put_contents($temp, $json, LOCK_EX) !== strlen($json)) { throw new RuntimeException('Throttle state write failed.'); }
            @chmod($temp, 0600);
            if (!@rename($temp, $base . '.json')) { throw new RuntimeException('Throttle state replacement failed.'); }
        } finally { if (is_file($temp)) { @unlink($temp); } }
    }
}
