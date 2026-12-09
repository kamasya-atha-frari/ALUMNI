<?php
declare(strict_types=1);

namespace AlumniIstü\Core;

class Env {
    private static bool $loaded = false;

    public static function load(?string $path = null): void {
        if (self::$loaded) {
            return;
        }

        $filePath = $path ?? dirname(__DIR__, 2) . '/.env';

        if (file_exists($filePath) && is_readable($filePath)) {
            $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) {
                        continue;
                    }

                    if (str_contains($line, '=')) {
                        [$key, $value] = explode('=', $line, 2);
                        $key = trim($key);
                        $value = trim($value);

                        if ($key === '') {
                            continue;
                        }

                        // Remove wrapping quotes if present
                        if (strlen($value) >= 2 && (
                            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                            (str_starts_with($value, "'") && str_ends_with($value, "'"))
                        )) {
                            $value = substr($value, 1, -1);
                        }

                        // Strictly prioritize OS / Docker / Render environment variables over local .env
                        if (getenv($key) !== false || array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER)) {
                            continue;
                        }

                        putenv("{$key}={$value}");
                        $_ENV[$key] = $value;
                        $_SERVER[$key] = $value;
                    }
                }
            }
        }

        self::$loaded = true;
    }

    public static function get(string $key, mixed $default = null): mixed {
        // 1. Check runtime OS / Render environment variables first (before loading .env)
        $runtimeVal = self::readRuntime($key);
        if ($runtimeVal !== null) {
            return $runtimeVal;
        }

        // 2. Fallback to local .env file if present
        self::load();

        $loadedVal = self::readRuntime($key);
        if ($loadedVal !== null) {
            return $loadedVal;
        }

        return $default;
    }

    private static function readRuntime(string $key): mixed {
        $val = getenv($key);
        if ($val !== false) {
            return trim($val);
        }

        if (array_key_exists($key, $_ENV) && $_ENV[$key] !== null) {
            return is_string($_ENV[$key]) ? trim($_ENV[$key]) : $_ENV[$key];
        }

        if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== null) {
            return is_string($_SERVER[$key]) ? trim($_SERVER[$key]) : $_SERVER[$key];
        }

        return null;
    }
}
