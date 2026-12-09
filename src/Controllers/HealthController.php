<?php
declare(strict_types=1);

namespace AlumniIstü\Controllers;

use AlumniIstü\Core\Database;
use AlumniIstü\Core\Response;

class HealthController {
    /**
     * GET /api/health (and /api/v1/health)
     * Lightweight Render.com & GitHub Actions CI health probe.
     * Verifies PHP runtime and executes a live SELECT 1 query against `alumni_istu`.
     * Returns HTTP 200 when healthy or HTTP 503 if database connectivity fails.
     */
    public function check(): void {
        Database::resetConnection();
        $db = Database::getConnection();
        $isDbUp = false;
        $activeDbName = Database::getDatabaseName();
        $errorMessage = Database::getLastError();

        if ($db !== null) {
            try {
                $stmt = $db->query('SELECT 1 AS ok, DATABASE() AS current_db');
                $row = $stmt ? $stmt->fetch() : false;
                if (is_array($row) && (int)($row['ok'] ?? 0) === 1) {
                    $isDbUp = true;
                    if (!empty($row['current_db'])) {
                        $activeDbName = (string)$row['current_db'];
                    }
                    $errorMessage = null;
                }
            } catch (\Throwable $e) {
                $isDbUp = false;
                $errorMessage = $e->getMessage();
            }
        }

        if ($isDbUp) {
            Response::json([
                'status' => 'ok',
                'database' => 'connected',
                'database_name' => $activeDbName,
                'tls' => Database::isSslEnabled(),
                'service' => 'AlumniIstü API Core',
                'php_version' => PHP_VERSION,
                'timestamp' => gmdate('c'),
            ], 200);
            return;
        }

        Response::json([
            'status' => 'error',
            'database' => 'disconnected',
            'database_name' => $activeDbName,
            'tls' => Database::isSslEnabled(),
            'error' => $errorMessage ?? 'Unable to connect to MySQL/TiDB database.',
            'service' => 'AlumniIstü API Core',
            'php_version' => PHP_VERSION,
            'timestamp' => gmdate('c'),
        ], 503);
    }

    public function ping(): void {
        Response::json([
            'status' => 'ok',
            'message' => 'AlumniIstü API is running smoothly',
            'timestamp' => gmdate('c'),
        ], 200);
    }
}
