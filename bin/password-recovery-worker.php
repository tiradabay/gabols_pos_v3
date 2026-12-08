<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$temporaryRoot = realpath(sys_get_temp_dir());
$projectRoot = realpath(dirname(__DIR__));
$webRoot = realpath(dirname(__DIR__, 2));
if ($temporaryRoot === false || $projectRoot === false || $webRoot === false) {
    fwrite(STDERR, "Password recovery worker logging is unavailable.\n");
    exit(1);
}
$temporaryRootPrefix = strtolower(rtrim($temporaryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
foreach ([$projectRoot, $webRoot] as $protectedRoot) {
    $protectedPrefix = strtolower(rtrim($protectedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    if (str_starts_with($temporaryRootPrefix, $protectedPrefix)) {
        fwrite(STDERR, "Password recovery worker logging is unavailable.\n");
        exit(1);
    }
}
$workerLogDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'gabols-pos-recovery';
if (!is_dir($workerLogDirectory) && !@mkdir($workerLogDirectory, 0700) && !is_dir($workerLogDirectory)) {
    fwrite(STDERR, "Password recovery worker logging is unavailable.\n");
    exit(1);
}
$resolvedLogDirectory = realpath($workerLogDirectory);
if ($resolvedLogDirectory === false || !is_writable($resolvedLogDirectory)) {
    fwrite(STDERR, "Password recovery worker logging is unavailable.\n");
    exit(1);
}
$logDirectoryPrefix = strtolower(rtrim($resolvedLogDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
if (!str_starts_with($logDirectoryPrefix, $temporaryRootPrefix)
    || ini_set('error_log', $resolvedLogDirectory . DIRECTORY_SEPARATOR . 'password-recovery-worker.log') === false) {
    fwrite(STDERR, "Password recovery worker logging is unavailable.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/bootstrap.php';
SessionSecurity::invalidate(); // The CLI worker has no user session.
require_once APP_ROOT . '/app/Services/StoreInformationService.php';
require_once APP_ROOT . '/app/Services/SmtpEmailService.php';
require_once APP_ROOT . '/app/Services/PasswordRecoveryQueue.php';
require_once APP_ROOT . '/app/Services/PasswordRecoveryService.php';
require_once APP_ROOT . '/app/Services/PasswordRecoveryQueueWorker.php';

try {
    $processed = (new PasswordRecoveryQueueWorker(
        new PasswordRecoveryQueue(),
        new PasswordRecoveryService()
    ))->run(50);
    fwrite(STDOUT, 'Processed ' . $processed . " recovery queue jobs.\n");
} catch (Throwable $exception) {
    error_log('Password recovery worker failed: ' . get_class($exception));
    fwrite(STDERR, "Password recovery worker failed. Check the server log.\n");
    exit(1);
}
