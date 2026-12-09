<?php
declare(strict_types=1);

namespace AlumniIstü\Core;

use PDO;
use PDOException;

class Database {
    private const DEFAULT_SSL_CA = '/etc/ssl/certs/ca-certificates.crt';

    private static ?PDO $connection = null;
    private static ?string $lastError = null;

    public static function getConnection(): ?PDO {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $host = self::getHost();
        $port = self::getPort();
        $db   = self::getDatabaseName();
        $user = self::getUser();
        $pass = self::getPassword();
        $charset = 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";
        $options = self::buildPdoOptions();

        try {
            self::$connection = new PDO($dsn, $user, $pass, $options);
            self::$lastError = null;
            return self::$connection;
        } catch (PDOException $e) {
            $driverCode = (int)($e->errorInfo[1] ?? 0);
            // Error 1049 = Unknown database: attempt auto-creation if server credentials are valid
            if ($driverCode === 1049 || str_contains($e->getMessage(), 'Unknown database')) {
                if (self::ensureDatabaseExists()) {
                    try {
                        self::$connection = new PDO($dsn, $user, $pass, $options);
                        self::$lastError = null;
                        return self::$connection;
                    } catch (PDOException $retryErr) {
                        self::$lastError = $retryErr->getMessage();
                        return null;
                    }
                }
            }

            self::$lastError = $e->getMessage();
            return null;
        }
    }

    /**
     * Connect to the MySQL/TiDB server without selecting a specific database.
     * Used by migrations & startup scripts to auto-create `alumni_istu` if missing.
     */
    public static function getServerConnection(): ?PDO {
        $host = self::getHost();
        $port = self::getPort();
        $user = self::getUser();
        $pass = self::getPassword();
        $charset = 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};charset={$charset}";
        $options = self::buildPdoOptions();

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            self::$lastError = null;
            return $pdo;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return null;
        }
    }

    /**
     * Ensure the configured database (default: `alumni_istu`) exists on the target MySQL/TiDB server.
     */
    public static function ensureDatabaseExists(): bool {
        $dbName = self::getDatabaseName();
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
            self::$lastError = "Invalid database name '{$dbName}'. Only alphanumeric characters and underscores are allowed.";
            return false;
        }

        $serverPdo = self::getServerConnection();
        if ($serverPdo === null) {
            return false;
        }

        try {
            $serverPdo->exec(
                "CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            self::$lastError = null;
            return true;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return false;
        }
    }

    public static function getHost(): string {
        $host = trim((string)Env::get('DB_HOST', '127.0.0.1'));
        return $host !== '' ? $host : '127.0.0.1';
    }

    public static function getPort(): string {
        $port = trim((string)Env::get('DB_PORT', '3306'));
        return $port !== '' ? $port : '3306';
    }

    public static function getDatabaseName(): string {
        $db = trim((string)Env::get('DB_NAME', 'alumni_istu'));
        return $db !== '' ? $db : 'alumni_istu';
    }

    public static function getUser(): string {
        $user = trim((string)Env::get('DB_USER', 'alumni_admin'));
        return $user !== '' ? $user : 'alumni_admin';
    }

    private static function getPassword(): string {
        $raw = Env::get('DB_PASS', 'alumni_secure_2026');
        return is_string($raw) ? trim($raw) : (string)$raw;
    }

    public static function isSslEnabled(): bool {
        $raw = strtolower(trim((string)Env::get('DB_SSL', 'false')));
        return in_array($raw, ['1', 'true', 'yes', 'on', 'required'], true);
    }

    public static function getSslCaPath(): string {
        $caPath = trim((string)Env::get('DB_SSL_CA', self::DEFAULT_SSL_CA));
        return $caPath !== '' ? $caPath : self::DEFAULT_SSL_CA;
    }

    /**
     * Non-secret diagnostic metadata for /api/health and startup logs.
     *
     * @return array<string, mixed>
     */
    public static function getDiagnosticInfo(): array {
        $caPath = self::getSslCaPath();
        return [
            'db_host' => self::getHost(),
            'db_port' => self::getPort(),
            'db_user' => self::getUser(),
            'db_name' => self::getDatabaseName(),
            'ssl_enabled' => self::isSslEnabled(),
            'ssl_ca' => $caPath,
            'ssl_ca_exists' => file_exists($caPath),
            'db_pass_configured' => self::getPassword() !== '',
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function buildPdoOptions(): array {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];

        // Optional TLS/SSL support for TiDB Cloud Serverless (DB_PORT=4000, DB_SSL=true)
        if (self::isSslEnabled()) {
            $caPath = self::getSslCaPath();

            if (defined('PDO::MYSQL_ATTR_SSL_CA') && file_exists($caPath)) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }

            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $verifyRaw = strtolower(trim((string)Env::get('DB_SSL_VERIFY_SERVER_CERT', 'false')));
                $verifyCert = in_array($verifyRaw, ['1', 'true', 'yes', 'on'], true);
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $verifyCert;
            }
        }

        return $options;
    }

    public static function resetConnection(): void {
        self::$connection = null;
        self::$lastError = null;
    }

    public static function getLastError(): ?string {
        return self::$lastError;
    }
}
