<?php
declare(strict_types=1);

// CLI diagnostics and test runners retain their existing PHP configuration.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');

    // Keep a partially rendered page from exposing output on an uncaught failure.
    ob_start();
    $httpErrorBufferLevel = ob_get_level();
    $httpErrorResponse = static function () use ($httpErrorBufferLevel): void {
        while (ob_get_level() >= $httpErrorBufferLevel) {
            if (!ob_end_clean()) { break; }
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Cache-Control: no-store');
            $accept = is_string($_SERVER['HTTP_ACCEPT'] ?? null) ? $_SERVER['HTTP_ACCEPT'] : '';
            $xhr = is_string($_SERVER['HTTP_X_REQUESTED_WITH'] ?? null) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '';
            if (stripos($accept, 'application/json') !== false || strcasecmp($xhr, 'XMLHttpRequest') === 0) {
                header('Content-Type: application/json; charset=UTF-8');
                echo '{"success":false,"message":"An unexpected error occurred. Please try again."}';
                return;
            }
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'An unexpected error occurred. Please try again.';
    };

    set_exception_handler(static function (Throwable $exception) use ($httpErrorResponse): void {
        // Do not log exception messages: they may contain SQL or submitted secrets.
        error_log('Unhandled application exception: ' . get_class($exception));
        $httpErrorResponse();
    });
    register_shutdown_function(static function () use ($httpErrorResponse): void {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            // PHP's existing server-side error log retains fatal diagnostics.
            $httpErrorResponse();
        }
    });
}
