<?php
declare(strict_types=1);

/** One deployment base for routing and URL generation; never derives an origin from request headers. */
final class DeploymentUrl
{
    public static function baseUrl(array $server): string
    {
        $configured = getenv('APP_BASE_URL');
        if ($configured !== false && trim($configured) !== '') {
            return self::validateBase(trim($configured));
        }
        $script = (string)($server['SCRIPT_NAME'] ?? '');
        if (str_ends_with($script, '/index.php')) {
            return self::validateBase(substr($script, 0, -strlen('/index.php')));
        }
        // Useful for local front-controller servers. Aliases outside DOCUMENT_ROOT need APP_BASE_URL.
        $documentRoot = realpath((string)($server['DOCUMENT_ROOT'] ?? ''));
        $public = realpath(dirname(__DIR__, 2) . '/public');
        if ($documentRoot !== false && $public !== false && !empty($server['DOCUMENT_ROOT'])) {
            $documentRoot = rtrim(str_replace('\\', '/', $documentRoot), '/');
            $public = str_replace('\\', '/', $public);
            $prefix = $documentRoot . '/';
            if (strcasecmp($public, $documentRoot) === 0) { return ''; }
            if (strncasecmp($public, $prefix, strlen($prefix)) === 0) {
                return '/' . implode('/', array_map('rawurlencode', explode('/', substr($public, strlen($prefix)))));
            }
        }
        return ''; 
    }

    public static function validateBase(string $base): string
    {
        if ($base === '' || $base === '/') { return ''; }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $base) || str_starts_with($base, '//')) {
            throw new InvalidArgumentException('APP_BASE_URL must be an HTTP(S) URL or an absolute URL path.');
        }
        $parts = parse_url($base);
        if ($parts === false || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('APP_BASE_URL must not contain credentials, a query or a fragment.');
        }
        if (isset($parts['scheme'])) {
            if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true) || empty($parts['host'])
                || !preg_match('/^(?:[A-Za-z0-9][A-Za-z0-9.\-]*|\[[a-fA-F0-9:]+\])$/D', $parts['host'])) {
                throw new InvalidArgumentException('APP_BASE_URL must use a valid HTTP(S) origin.');
            }
        } elseif (!str_starts_with($base, '/') || isset($parts['host'])) {
            throw new InvalidArgumentException('APP_BASE_URL paths must start with /.');
        }
        $path = $parts['path'] ?? '';
        if (!self::safePath($path) || str_contains($path, '//')) {
            throw new InvalidArgumentException('APP_BASE_URL contains an unsafe path.');
        }
        return rtrim($base, '/');
    }

    public static function basePath(string $base): string
    {
        return rtrim((string)(parse_url($base, PHP_URL_PATH) ?? ''), '/');
    }

    public static function to(string $base, string $path = ''): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path)) { throw new InvalidArgumentException('Invalid URL path.'); }
        $path = ltrim($path, '/');
        return $path === '' ? $base : $base . '/' . $path;
    }

    /** Exact leading path-boundary removal only. Query strings are left in $_GET untouched. */
    public static function requestPath(string $uri, string $base): ?string
    {
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//')) { return null; }
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || !self::safePath($path) || str_contains($path, '//')) { return null; }
        $prefix = self::basePath($base);
        if ($prefix !== '') {
            if ($path === $prefix) { $path = '/'; }
            elseif (str_starts_with($path, $prefix . '/')) { $path = substr($path, strlen($prefix)); }
            else { return null; }
        }
        $path = rtrim($path, '/') ?: '/';
        return $path === '/index.php' ? '/' : $path;
    }

    private static function safePath(string $path): bool
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]|%(?![0-9a-f]{2})|%(?:2f|5c|0[0-9a-f]|1[0-9a-f]|7f)/i', $path)) { return false; }
        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment === '.' || $segment === '..') { return false; }
        }
        return true;
    }
}
