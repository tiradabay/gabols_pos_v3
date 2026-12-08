<?php
declare(strict_types=1);

/** JSON endpoints for the public Admin/Cashier password recovery flow. */
final class PasswordRecoveryController
{
    private const REQUEST_MESSAGE = 'If the account can be recovered, a code has been sent.';
    private const INVALID_MESSAGE = 'The code or recovery details are invalid or expired.';

    public function csrfToken(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            $this->respond(405, ['success' => false, 'message' => 'Method not allowed.']);
            return;
        }
        $this->respond(200, ['success' => true, 'csrf_token' => generate_csrf_token()]);
    }

    public function requestCode(): void
    {
        if (!$this->requirePost()) { return; }
        $input = $this->input();
        if (!$this->checkCsrf($input)) { return; }
        $username = $this->stringField($input, 'username');
        try {
            (new PasswordRecoveryService())->requestCode($username, $this->clientIp());
        } catch (Throwable $exception) {
            // Do not log usernames, addresses, OTPs, message bodies, or exception details.
            error_log('Password recovery request failed: ' . get_class($exception));
        }
        $this->respond(202, ['success' => true, 'message' => self::REQUEST_MESSAGE]);
    }

    public function verifyCode(): void
    {
        if (!$this->requirePost()) { return; }
        $input = $this->input();
        if (!$this->checkCsrf($input)) { return; }
        $username = $this->stringField($input, 'username');
        $otp = $this->stringField($input, 'otp');
        try {
            $grant = (new PasswordRecoveryService())->verifyCode($username, $otp, $this->clientIp());
            if ($grant === null) {
                $this->respond(400, ['success' => false, 'message' => self::INVALID_MESSAGE]);
                return;
            }

            if (!session_regenerate_id(true)) { throw new RuntimeException('Recovery session could not be rotated.'); }
            // Replace every pre-recovery value. This grants no authenticated identity or POS state.
            $_SESSION = [
                'password_recovery_grant' => $grant,
                'csrf_token' => bin2hex(random_bytes(32)),
            ];
            $this->respond(200, ['success' => true, 'message' => 'Code verified.', 'csrf_token' => $_SESSION['csrf_token']]);
        } catch (Throwable $exception) {
            error_log('Password recovery verification failed: ' . get_class($exception));
            $this->respond(400, ['success' => false, 'message' => self::INVALID_MESSAGE]);
        }
    }

    public function resetPassword(): void
    {
        if (!$this->requirePost()) { return; }
        $input = $this->input();
        if (!$this->checkCsrf($input)) { return; }
        $grant = $_SESSION['password_recovery_grant'] ?? null;
        if (!is_array($grant)) {
            $this->respond(400, ['success' => false, 'message' => self::INVALID_MESSAGE]);
            return;
        }
        try {
            (new PasswordRecoveryService())->resetPassword(
                $grant,
                $this->stringField($input, 'password'),
                $this->stringField($input, 'password_confirmation'),
                $this->clientIp()
            );
            // Clear the recovery grant and do not establish an authenticated session.
            SessionSecurity::invalidate();
            SessionSecurity::start();
            $this->respond(200, ['success' => true, 'message' => 'Password reset. Sign in with your new password.']);
        } catch (InvalidArgumentException $exception) {
            $this->respond(400, ['success' => false, 'message' => self::INVALID_MESSAGE]);
        } catch (Throwable $exception) {
            error_log('Password recovery reset failed: ' . get_class($exception));
            $this->respond(400, ['success' => false, 'message' => self::INVALID_MESSAGE]);
        }
    }

    private function requirePost(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { return true; }
        header('Allow: POST');
        $this->respond(405, ['success' => false, 'message' => 'Method not allowed.']);
        return false;
    }

    private function checkCsrf(array $input): bool
    {
        try {
            validate_csrf_token($this->stringField($input, 'csrf_token'));
            return true;
        } catch (InvalidArgumentException $exception) {
            $this->respond(403, ['success' => false, 'message' => 'Security token is invalid. Reload and try again.']);
            return false;
        }
    }

    /** @return array<string,mixed> */
    private function input(): array
    {
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ((is_string($contentLength) || is_int($contentLength)) && ctype_digit((string)$contentLength)
            && (int)$contentLength > 8192) { return []; }
        $contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType === 'application/json') {
            $raw = file_get_contents('php://input', false, null, 0, 8193);
            if (!is_string($raw) || strlen($raw) > 8192) { return []; }
            try { $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR); }
            catch (JsonException $exception) { return []; }
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($_POST) ? $_POST : [];
    }

    private function stringField(array $input, string $field): string
    {
        return is_string($input[$field] ?? null) ? $input[$field] : '';
    }

    private function clientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return is_string($ip) ? $ip : '';
    }

    private function respond(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
