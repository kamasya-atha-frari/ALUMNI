<?php
declare(strict_types=1);

namespace AlumniIstü\Core;

use PDO;
use PDOException;

class Database {
    private static ?PDO $connection = null;
    private static ?string $lastError = null;

    public static function getConnection(): ?PDO {
        if (self::$connection !== null) {
            return self::$connection;
        }

        Env::load();

        $host = trim((string)Env::get('DB_HOST', '127.0.0.1'));
        $port = trim((string)Env::get('DB_PORT', '3306'));
        $db   = self::getDatabaseName();
        $user = (string)Env::get('DB_USER', 'alumni_admin');
        $pass = (string)Env::get('DB_PASS', 'alumni_secure_2026');
        $charset = 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];

        // Optional TLS/SSL support for TiDB Cloud (DB_PORT=4000, DB_SSL=true)
        if (self::isSslEnabled()) {
            $caPath = trim((string)Env::get('DB_SSL_CA', '/etc/ssl/certs/ca-certificates.crt'));
            if ($caPath === '') {
                $caPath = '/etc/ssl/certs/ca-certificates.crt';
            }

            if (defined('PDO::MYSQL_ATTR_SSL_CA') && file_exists($caPath)) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }

            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $verifyRaw = strtolower(trim((string)Env::get('DB_SSL_VERIFY_SERVER_CERT', 'false')));
                $verifyCert = in_array($verifyRaw, ['1', 'true', 'yes', 'on'], true);
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $verifyCert;
            }
        }

        try {
            self::$connection = new PDO($dsn, $user, $pass, $options);
            self::$lastError = null;
            return self::$connection;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return null;
        }
    }

    public static function getDatabaseName(): string {
        Env::load();
        $db = trim((string)Env::get('DB_NAME', 'alumni_istu'));
        return $db !== '' ? $db : 'alumni_istu';
    }

    public static function isSslEnabled(): bool {
        Env::load();
        $raw = strtolower(trim((string)Env::get('DB_SSL', 'false')));
        return in_array($raw, ['1', 'true', 'yes', 'on', 'required'], true);
    }

    public static function resetConnection(): void {
        self::$connection = null;
        self::$lastError = null;
    }

    public static function getLastError(): ?string {
        return self::$lastError;
    }
}
