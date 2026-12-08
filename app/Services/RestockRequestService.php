<?php
declare(strict_types=1);

/** A dedicated, session-bound identity, separate from CSRF. Never stored raw. */
final class RestockRequestService
{
    public static function sessionSecret(): string
    {
        if (!isset($_SESSION['restock_request_secret']) || !is_string($_SESSION['restock_request_secret'])
            || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION['restock_request_secret'])) {
            $_SESSION['restock_request_secret'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['restock_request_secret'];
    }

    public static function issue(): string
    {
        $nonce = bin2hex(random_bytes(32));
        return $nonce . '.' . hash_hmac('sha256', $nonce . ':' . (int)($_SESSION['user_id'] ?? 0), self::sessionSecret());
    }

    public static function verify(string $token, string $secret, int $actor): void
    {
        if (!preg_match('/^[a-f0-9]{64}\.[a-f0-9]{64}$/D', $token)
            || !preg_match('/^[a-f0-9]{64}$/D', $secret)
            || !hash_equals(hash_hmac('sha256', substr($token, 0, 64) . ':' . $actor, $secret), substr($token, 65))) {
            throw new InvalidArgumentException('Invalid or missing restock request token. Reload Inventory and try again.');
        }
    }
}
