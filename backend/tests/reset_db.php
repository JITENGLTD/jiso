<?php
declare(strict_types=1);

/**
 * Test-database reset.
 *
 * Wipes the data in the database the automated suites run against, so a run
 * never inherits the leftovers of an earlier run. The schema is kept: the
 * installer recreates what is missing, and the migration ledger stays in
 * place so no migration is applied twice.
 *
 * Usage:
 *   DB_DRIVER=mysql DB_NAME=nexatest DB_USER=nexa DB_PASS=nexapass php tests/reset_db.php
 *   DB_DRIVER=sqlite DB_PATH=/tmp/nexatest_ui.db php tests/reset_db.php
 *
 * On MySQL the database is dropped and recreated when the account is allowed
 * to do that; otherwise every table is emptied instead, which needs no
 * privilege beyond the tables themselves.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

$driver = strtolower((string) (getenv('DB_DRIVER') ?: 'sqlite'));

/** Read an environment variable with a fallback. */
function envOr(string $key, string $default): string
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : (string) $value;
}

if ($driver === 'sqlite') {
    $path = envOr('DB_PATH', sys_get_temp_dir() . '/nexatest.db');
    foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    echo "sqlite: removed {$path}\n";
    exit(0);
}

$host = envOr('DB_HOST', '127.0.0.1');
$port = (int) envOr('DB_PORT', '3306');
$name = envOr('DB_NAME', 'nexatest');
$user = envOr('DB_USER', 'root');
$pass = envOr('DB_PASS', '');

$options = [
    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
];

/* Preferred: a brand new database, exactly like a fresh SQLite file. */
try {
    $root = new \PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $options);
    $root->exec("DROP DATABASE IF EXISTS `{$name}`");
    $root->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "mysql: dropped and recreated `{$name}`\n";
    exit(0);
} catch (Throwable $e) {
    // No CREATE/DROP privilege: fall back to emptying the tables below.
    $reason = $e->getMessage();
}

/* Fallback: empty every table, keeping the migration ledger. */
$pdo = new \PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, $options);
$tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$emptied = 0;
foreach ($tables as $table) {
    // The ledger tells the installer which migrations already ran.
    if ($table === 'schema_migrations') {
        continue;
    }
    $pdo->exec('TRUNCATE TABLE `' . str_replace('`', '', (string) $table) . '`');
    $emptied++;
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "mysql: emptied {$emptied} tables in `{$name}`" . (isset($reason) ? " (drop not permitted)\n" : "\n");
