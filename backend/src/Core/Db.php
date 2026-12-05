<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Thin PDO wrapper.
 *
 * - Every statement is prepared; values are always bound, never interpolated.
 * - The same code runs on MySQL/MariaDB (production) and SQLite (local
 *   development + the automated test-suite) by staying inside the portable
 *   subset of SQL.
 */
final class Db
{
    private static ?\PDO $pdo = null;
    private static string $driver = 'mysql';

    public static function init(array $cfg): void
    {
        self::$driver = $cfg['driver'] ?? 'mysql';

        if (self::$driver === 'sqlite') {
            $path = $cfg['path'] ?? ':memory:';
            self::$pdo = new \PDO('sqlite:' . $path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA journal_mode = WAL');
            self::$pdo->exec('PRAGMA foreign_keys = ON');
            self::$pdo->exec('PRAGMA busy_timeout = 5000');
            return;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'] ?? '127.0.0.1',
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'] ?? 'app'
        );
        self::$pdo = new \PDO($dsn, $cfg['user'] ?? 'root', $cfg['pass'] ?? '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::$pdo->exec("SET time_zone = '+00:00'");
        self::$pdo->exec("SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    public static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            throw new \RuntimeException('Database has not been initialised.');
        }
        return self::$pdo;
    }

    public static function driver(): string
    {
        return self::$driver;
    }

    /** True when running on SQLite (used to switch schema/feature differences). */
    public static function isSqlite(): bool
    {
        return self::$driver === 'sqlite';
    }

    /** UTC timestamp string, the single time format used for every column. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * Execute a prepared statement. Placeholders are positional (?) and always
     * bound with the correct PDO type so SQLite LIMIT/OFFSET works.
     *
     * PDO addresses positional markers by their ordinal (1, 2, 3 ...), not by
     * their position in the SQL string, so the bindings are applied in order.
     */
    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach (array_values($params) as $index => $value) {
            $position = $index + 1;
            if ($value === null) {
                $stmt->bindValue($position, null, \PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($position, $value ? 1 : 0, \PDO::PARAM_INT);
            } elseif (is_int($value)) {
                $stmt->bindValue($position, $value, \PDO::PARAM_INT);
            } else {
                $stmt->bindValue($position, (string) $value, \PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return array<int,array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function val(string $sql, array $params = [], mixed $default = null): mixed
    {
        $row = self::run($sql, $params)->fetch(\PDO::FETCH_NUM);
        if ($row === false) {
            return $default;
        }
        return $row[0] ?? $default;
    }

    public static function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::quoteIdentifier($table),
            implode(', ', array_map([self::class, 'quoteIdentifier'], $columns)),
            $placeholders
        );
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if ($data === []) {
            return 0;
        }
        $sets = [];
        foreach (array_keys($data) as $column) {
            $sets[] = self::quoteIdentifier($column) . ' = ?';
        }
        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            self::quoteIdentifier($table),
            implode(', ', $sets),
            $where
        );
        $params = array_values($data);
        foreach ($whereParams as $value) {
            $params[] = $value;
        }
        return self::run($sql, $params)->rowCount();
    }

    public static function delete(string $table, string $where, array $whereParams = []): int
    {
        $sql = sprintf('DELETE FROM %s WHERE %s', self::quoteIdentifier($table), $where);
        return self::run($sql, $whereParams)->rowCount();
    }

    public static function count(string $table, string $where = '1=1', array $params = []): int
    {
        $sql = sprintf('SELECT COUNT(*) FROM %s WHERE %s', self::quoteIdentifier($table), $where);
        return (int) self::val($sql, $params, 0);
    }

    public static function exists(string $table, string $where, array $params = []): bool
    {
        $sql = sprintf('SELECT 1 FROM %s WHERE %s LIMIT 1', self::quoteIdentifier($table), $where);
        return self::one($sql, $params) !== null;
    }

    /** Run a callback inside a transaction; rolls back on any exception. */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }
        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Insert a row, or update it when the unique columns already exist. */
    public static function upsert(string $table, array $insertData, array $uniqueColumns, array $updateData = []): int
    {
        $whereParts = [];
        $lookup = [];
        foreach ($uniqueColumns as $column) {
            $whereParts[] = self::quoteIdentifier($column) . ' = ?';
            $lookup[] = $insertData[$column] ?? null;
        }
        $whereSql = implode(' AND ', $whereParts);

        $existing = self::one(
            sprintf('SELECT * FROM %s WHERE %s LIMIT 1', self::quoteIdentifier($table), $whereSql),
            $lookup
        );

        if ($existing !== null) {
            if ($updateData !== []) {
                self::update($table, $updateData, $whereSql, $lookup);
            }
            return (int) ($existing['id'] ?? 0);
        }
        return self::insert($table, $insertData);
    }

    public static function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
            throw new \InvalidArgumentException('Illegal SQL identifier: ' . $identifier);
        }
        return '`' . $identifier . '`';
    }


}
