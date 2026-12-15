<?php

declare(strict_types=1);

namespace MicroCms;

final class Bootstrap
{
    private static bool $initialized = false;
    private static string $baseDir = '';
    private static array $schema = [];

    public static function init(string $baseDir): void
    {
        if (self::$initialized) {
            return;
        }

        self::$baseDir = rtrim($baseDir, '/');

        spl_autoload_register(static function (string $class): void {
            $prefix = 'MicroCms\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = self::$baseDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        self::loadEnvFile(self::$baseDir . '/.env');
        self::loadEnvFile(dirname(self::$baseDir) . '/.env');

        self::$schema = require self::$baseDir . '/config/schema.php';
        self::$initialized = true;
    }

    public static function baseDir(): string
    {
        return self::$baseDir;
    }

    public static function dataDir(): string
    {
        $configured = self::env('DATA_DIR');
        if ($configured) {
            return rtrim($configured, '/');
        }
        return self::$baseDir . '/data';
    }

    public static function mediaDir(): string
    {
        $configured = self::env('MEDIA_DIR');
        if ($configured) {
            return rtrim($configured, '/');
        }
        return self::$baseDir . '/media';
    }

    public static function schema(): array
    {
        return self::$schema;
    }

    public static function env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        return $default;
    }

    public static function publicCmsUrl(): string
    {
        $configured = self::env('PUBLIC_CMS_URL');
        if ($configured) {
            return rtrim($configured, '/');
        }
        $scheme = self::isHttps() ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? ('localhost:' . (self::env('PORT', '3000')));
        return "{$scheme}://{$host}";
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }

    public static function allowedOrigins(): array
    {
        $origins = [];
        $raw = self::env('CORS_ORIGINS', '');
        if ($raw !== '') {
            foreach (explode(',', $raw) as $origin) {
                $trimmed = rtrim(trim($origin), '/');
                if ($trimmed !== '') {
                    $origins[] = $trimmed;
                }
            }
        }
        $siteUrl = self::env('PUBLIC_SITE_URL') ?: self::env('SITE_URL');
        if ($siteUrl) {
            $origins[] = rtrim($siteUrl, '/');
        }
        $origins[] = 'http://localhost:4321';
        $origins[] = 'http://127.0.0.1:4321';
        return array_values(array_unique($origins));
    }

    public static function applySecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }

    public static function applyCorsHeaders(): void
    {
        $origin = rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
        $allowed = self::allowedOrigins();

        if ($origin !== '' && (in_array('*', $allowed, true) || in_array($origin, $allowed, true))) {
            header("Access-Control-Allow-Origin: {$origin}");
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
        } elseif ($origin === '' && in_array('*', $allowed, true)) {
            header('Access-Control-Allow-Origin: *');
        }

        header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
    }

    /**
     * Checks whether the HTTP Origin header matches an env-configured comma-separated allowlist.
     * Returns true when the allowlist env var is empty (unrestricted).
     */
    public static function originAllowed(string $envKey = 'FORMS_ALLOWED_ORIGINS'): bool
    {
        $raw = trim((string) self::env($envKey, ''));
        if ($raw === '') {
            return true;
        }
        $allowed = array_values(array_filter(array_map(
            static fn (string $o): string => rtrim(trim($o), '/'),
            explode(',', $raw)
        )));
        if (empty($allowed)) {
            return true;
        }
        $origin = rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
        return $origin !== '' && in_array($origin, $allowed, true);
    }

    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function readJsonBody(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if ($raw === false || trim($raw) === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return $_POST;
    }

    public static function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    private static function loadEnvFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            if ($name !== '' && getenv($name) === false && !array_key_exists($name, $_ENV)) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
            }
        }
    }
}
