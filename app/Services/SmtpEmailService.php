<?php
declare(strict_types=1);

/** Minimal plain-text SMTP sender. Credentials are read only from process environment. */
final class SmtpEmailService
{
    private const MAX_SUBJECT_BYTES = 200;
    private const MAX_BODY_BYTES = 10000;

    /** Send plain text; exceptions stay generic and sanitized diagnostics go to PHP's error log. */
    public function sendText(string $recipient, string $subject, string $body): void
    {
        $recipient = trim($recipient);
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
            || $subject === '' || strlen($subject) > self::MAX_SUBJECT_BYTES
            || preg_match('/[\r\n\x00]/', $subject)
            || strlen($body) > self::MAX_BODY_BYTES || str_contains($body, "\0")) {
            throw new InvalidArgumentException('The email message is invalid.');
        }

        $settings = self::smtpSettings();
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('Email delivery is unavailable.');
        }
        require_once $autoload;
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new RuntimeException('Email delivery is unavailable.');
        }

        $mailer = null;
        try {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = $settings['host'];
            $mailer->Port = $settings['port'];
            $mailer->SMTPAuth = true;
            $mailer->Username = $settings['username'];
            $mailer->Password = $settings['password'];
            $mailer->SMTPSecure = $settings['encryption'] === 'smtps'
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->SMTPAutoTLS = false;
            $mailer->SMTPDebug = 0;
            $mailer->Timeout = 10;
            $mailer->CharSet = 'UTF-8';
            $mailer->isHTML(false);
            $mailer->setFrom($settings['from_email'], $settings['from_name']);
            $mailer->addAddress($recipient);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            if (!$mailer->send()) {
                throw new RuntimeException('Email delivery failed.');
            }
        } catch (Throwable $exception) {
            $reason = $mailer instanceof \PHPMailer\PHPMailer\PHPMailer
                ? $mailer->ErrorInfo : '';
            if ($reason === '') { $reason = $exception->getMessage(); }
            $response = '';
            if ($mailer instanceof \PHPMailer\PHPMailer\PHPMailer) {
                try { $response = $mailer->getSMTPInstance()->getLastReply(); }
                catch (Throwable) { $response = ''; }
            }
            $sensitiveValues = [
                $settings['username'], $settings['password'],
                base64_encode($settings['username']), base64_encode($settings['password']),
                $recipient, $settings['from_email'], $settings['from_name'], $subject, $body,
            ];
            $safeReason = self::sanitizeDiagnostic($reason, $sensitiveValues);
            $safeResponse = self::sanitizeDiagnostic($response, $sensitiveValues);
            error_log('Password recovery SMTP delivery failed; reason='
                . ($safeReason !== '' ? $safeReason : '[unavailable]')
                . '; response=' . ($safeResponse !== '' ? $safeResponse : '[unavailable]'));
            throw new RuntimeException('Email delivery failed.');
        }
    }

    /** Strip credentials, message data, email addresses, OTP-like codes, and log controls. */
    private static function sanitizeDiagnostic(string $value, array $sensitiveValues): string
    {
        foreach ($sensitiveValues as $sensitive) {
            if (is_string($sensitive) && $sensitive !== '') {
                $value = str_replace($sensitive, '[redacted]', $value);
            }
        }
        $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $value) ?? '';
        $value = preg_replace('/(?<![0-9])[0-9]{6}(?![0-9])/', '[code redacted]', $value) ?? '';
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        return substr(trim($value), 0, 500);
    }

    /** @return array{host:string,port:int,username:string,password:string,encryption:string,from_email:string,from_name:string} */
    private static function smtpSettings(): array
    {
        $host = self::environment('SMTP_HOST');
        $portText = self::environment('SMTP_PORT');
        $username = self::environment('SMTP_USERNAME');
        $password = self::environment('SMTP_PASSWORD', false);
        $encryption = strtolower(self::environment('SMTP_ENCRYPTION'));
        $fromEmail = self::environment('SMTP_FROM_EMAIL');
        $fromName = self::environment('SMTP_FROM_NAME');

        if (!preg_match('/^[0-9]{1,5}$/D', $portText)) {
            throw new RuntimeException('SMTP email service is not configured.');
        }
        $port = (int)$portText;
        if ($host === '' || $username === '' || $password === ''
            || !in_array($encryption, ['tls', 'smtps'], true)
            || $fromName === '' || preg_match('/[\r\n\x00]/', $fromName)
            || strlen($fromName) > 200
            || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('SMTP email service is not configured.');
        }

        return [
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'encryption' => $encryption,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
        ];
    }

    private static function environment(string $name, bool $trim = true): string
    {
        $value = getenv($name);
        if (!is_string($value)) {
            return '';
        }
        return $trim ? trim($value) : $value;
    }
}
