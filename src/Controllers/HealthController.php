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
     * Returns HTTP 200 when healthy or HTTP 503 with safe connection diagnostics if DB fails.
     */
    public function check(): void {
        Database::resetConnection();
        $diag = Database::getDiagnosticInfo();
        $db = Database::getConnection();
        $isDbUp = false;
        $activeDbName = (string)$diag['db_name'];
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
                'db_host' => $diag['db_host'],
                'db_port' => $diag['db_port'],
                'db_user' => $diag['db_user'],
                'db_name' => $activeDbName,
                'database_name' => $activeDbName,
                'ssl_enabled' => $diag['ssl_enabled'],
                'ssl_ca' => $diag['ssl_ca'],
                'ssl_ca_exists' => $diag['ssl_ca_exists'],
                'tls' => $diag['ssl_enabled'],
                'service' => 'AlumniIstü API Core',
                'php_version' => PHP_VERSION,
                'timestamp' => gmdate('c'),
            ], 200);
            return;
        }

        $hint = null;
        if (is_string($errorMessage) && (str_contains($errorMessage, '1105') || stripos($errorMessage, 'Access denied') !== false)) {
            $hint = 'Verify DB_USER (TiDB Cloud Serverless requires the cluster prefix, e.g. <prefix>.root), DB_PASS (regenerate in TiDB Cloud if needed), and ensure no stray spaces/quotes exist in Render Environment Variables.';
        }

        Response::json([
            'status' => 'error',
            'database' => 'disconnected',
            'db_host' => $diag['db_host'],
            'db_port' => $diag['db_port'],
            'db_user' => $diag['db_user'],
            'db_name' => $activeDbName,
            'database_name' => $activeDbName,
            'ssl_enabled' => $diag['ssl_enabled'],
            'ssl_ca' => $diag['ssl_ca'],
            'ssl_ca_exists' => $diag['ssl_ca_exists'],
            'db_pass_configured' => $diag['db_pass_configured'],
            'tls' => $diag['ssl_enabled'],
            'error' => $errorMessage ?? 'Unable to connect to MySQL/TiDB database.',
            'hint' => $hint,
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
