<?php
declare(strict_types=1);

/**
 * AlumniIstü Database Migration Runner (MySQL 8.0 & TiDB Cloud compatible)
 * Usage:
 *   php database/migrate.php [up|status|fresh]
 */

$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

// Autoload core classes (standby fallback)
spl_autoload_register(function (string $class): void {
    $prefix = 'AlumniIstü\\';
    $baseDir = __DIR__ . '/../src/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) return;
    $file = $baseDir . str_replace('\\', '/', substr($class, $len)) . '.php';
    if (file_exists($file)) require_once $file;
});

use AlumniIstü\Core\Database;
use AlumniIstü\Core\Env;

Env::load();

$action = $argv[1] ?? 'up';

echo "\033[1;36m==================================================\033[0m\n";
echo "\033[1;36m      AlumniIstü Database Migration Engine       \033[0m\n";
echo "\033[1;36m==================================================\033[0m\n\n";

$diag = Database::getDiagnosticInfo();
echo sprintf(
    "Target: %s:%s/%s (user: %s, ssl: %s, ca_exists: %s)\n",
    $diag['db_host'],
    $diag['db_port'],
    $diag['db_name'],
    $diag['db_user'],
    $diag['ssl_enabled'] ? 'true' : 'false',
    $diag['ssl_ca_exists'] ? 'true' : 'false'
);

// Auto-create target database (e.g. `alumni_istu`) on TiDB Cloud / MySQL if it does not exist yet
$pdo = Database::getConnection();
if (!$pdo) {
    // Fallback: attempt server-level connection to create database explicitly before retrying
    if (Database::ensureDatabaseExists()) {
        echo "\033[32m✔ Ensured database '" . Database::getDatabaseName() . "' exists.\033[0m\n";
        Database::resetConnection();
        $pdo = Database::getConnection();
    }
}

if (!$pdo) {
    echo "\033[1;31m[ERROR] Unable to connect to MySQL/TiDB database (" . Database::getDatabaseName() . ").\033[0m\n";
    echo "Reason: " . (Database::getLastError() ?? 'Unknown connection error') . "\n";
    echo "Diagnostics: host={$diag['db_host']} port={$diag['db_port']} user={$diag['db_user']} db={$diag['db_name']} ssl=" . ($diag['ssl_enabled'] ? 'true' : 'false') . " ca={$diag['ssl_ca']} (exists=" . ($diag['ssl_ca_exists'] ? 'yes' : 'no') . ")\n";
    echo "Check your environment variables (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_SSL, DB_SSL_CA).\n";
    exit(1);
}

/**
 * Split a SQL migration file into individual statements so it runs cleanly on
 * both MySQL 8.0 and TiDB Cloud (where multi-statement DDL is disabled by default).
 *
 * @return array<int, string>
 */
function splitSqlStatements(string $sql): array {
    // Strip single-line SQL comments (-- ...)
    $lines = preg_split('/\R/', $sql) ?: [];
    $filtered = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $filtered[] = $line;
    }
    $cleaned = implode("\n", $filtered);

    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $len = strlen($cleaned);

    for ($i = 0; $i < $len; $i++) {
        $ch = $cleaned[$i];
        $prev = $i > 0 ? $cleaned[$i - 1] : '';

        if ($ch === "'" && !$inDouble && $prev !== '\\') {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && $prev !== '\\') {
            $inDouble = !$inDouble;
        }

        if ($ch === ';' && !$inSingle && !$inDouble) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

// 1. Ensure migrations tracking table exists
$pdo->exec("
    CREATE TABLE IF NOT EXISTS migrations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        migration VARCHAR(255) NOT NULL UNIQUE,
        batch INT NOT NULL,
        executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$migrationsDir = __DIR__ . '/migrations';
$files = glob($migrationsDir . '/*.sql') ?: [];
sort($files);

if (empty($files)) {
    echo "\033[1;33m[NOTICE] No migration files found in {$migrationsDir}\033[0m\n";
    exit(0);
}

if ($action === 'status') {
    $stmt = $pdo->query("SELECT migration, batch, executed_at FROM migrations ORDER BY id ASC");
    $applied = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $appliedMap = [];
    foreach ($applied as $row) {
        $appliedMap[$row['migration']] = $row;
    }

    echo "Migration Status (Database: " . Database::getDatabaseName() . "):\n";
    echo sprintf("%-45s | %-8s | %-20s\n", "Migration File", "Status", "Executed At");
    echo str_repeat("-", 80) . "\n";
    foreach ($files as $file) {
        $base = basename($file);
        if (isset($appliedMap[$base])) {
            echo sprintf("\033[32m%-45s | %-8s | %-20s\033[0m\n", $base, "APPLIED", $appliedMap[$base]['executed_at']);
        } else {
            echo sprintf("\033[33m%-45s | %-8s | %-20s\033[0m\n", $base, "PENDING", "-");
        }
    }
    echo "\n";
    exit(0);
}

if ($action === 'fresh') {
    echo "\033[1;33m[WARNING] Dropping existing database tables...\033[0m\n";
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        echo "  Dropped table: {$table}\n";
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    // Recreate migrations table
    $pdo->exec("
        CREATE TABLE migrations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(255) NOT NULL UNIQUE,
            batch INT NOT NULL,
            executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    echo "\033[32m✔ Tables wiped clean. Running all migrations fresh...\033[0m\n\n";
}

// 2. Fetch already executed migrations
$stmt = $pdo->query("SELECT migration FROM migrations");
$executed = $stmt->fetchAll(PDO::FETCH_COLUMN);

// Calculate next batch number
$batchStmt = $pdo->query("SELECT MAX(batch) as max_batch FROM migrations");
$currentBatch = (int)($batchStmt->fetch(PDO::FETCH_ASSOC)['max_batch'] ?? 0);
$nextBatch = $currentBatch + 1;

$appliedCount = 0;
foreach ($files as $file) {
    $baseName = basename($file);
    if (in_array($baseName, $executed, true)) {
        continue;
    }

    echo "Migrating: \033[1;34m{$baseName}\033[0m ... ";
    $sql = (string)file_get_contents($file);
    $statements = splitSqlStatements($sql);

    try {
        foreach ($statements as $statement) {
            try {
                $pdo->exec($statement);
            } catch (\PDOException $stmtErr) {
                $driverCode = (int)($stmtErr->errorInfo[1] ?? 0);
                // Idempotent handling if schema.sql already created table/column/index:
                // 1050 = Table already exists, 1060 = Duplicate column name, 1061 = Duplicate key name
                if (in_array($driverCode, [1050, 1060, 1061], true)) {
                    continue;
                }
                throw $stmtErr;
            }
        }

        $insertStmt = $pdo->prepare("INSERT IGNORE INTO migrations (migration, batch) VALUES (:migration, :batch)");
        $insertStmt->execute([
            'migration' => $baseName,
            'batch' => $nextBatch,
        ]);
        echo "\033[32mDONE ✔\033[0m\n";
        $appliedCount++;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo "\033[31mFAILED ✖\033[0m\n";
        echo "Error: " . $e->getMessage() . "\n";
        exit(1);
    }
}

if ($appliedCount === 0) {
    echo "\033[32m✔ Nothing to migrate. Database schema is up to date.\033[0m\n\n";
} else {
    echo "\n\033[1;32m✔ Successfully applied {$appliedCount} migration(s) (Batch {$nextBatch}).\033[0m\n\n";
}
