<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Checks that the database is at least as new as the code.
 *
 * A shared-hosting installation is updated by uploading the files and
 * running the installer. If the installer is forgotten, the code asks a
 * table that does not exist yet and the answer is a plain "500, something
 * went wrong", which tells the operator nothing.
 *
 * This guard turns that into a clear instruction instead: the missing
 * tables are named and the command that fixes it is given.
 */
final class Schema
{
    /** @var array<string,bool> */
    private static array $tables = [];

    /**
     * Whether the table exists.
     */
    public static function hasTable(string $table): bool
    {
        if (isset(self::$tables[$table])) {
            return self::$tables[$table];
        }

        try {
            if (Db::isSqlite()) {
                $row = Db::one(
                    "SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = ? LIMIT 1",
                    [$table]
                );
            } else {
                $row = Db::one(
                    'SELECT `table_name` FROM `information_schema`.`tables`
                      WHERE `table_schema` = DATABASE() AND `table_name` = ? LIMIT 1',
                    [$table]
                );
            }
        } catch (\Throwable $e) {
            // The connection itself is broken; let the real error surface.
            return true;
        }

        self::$tables[$table] = $row !== null;
        return self::$tables[$table];
    }

    /**
     * Whether the column exists.
     */
    public static function hasColumn(string $table, string $column): bool
    {
        try {
            if (Db::isSqlite()) {
                $rows = Db::all('PRAGMA table_info(' . Db::quoteIdentifier($table) . ')');
                foreach ($rows as $row) {
                    if (($row['name'] ?? '') === $column) {
                        return true;
                    }
                }
                return false;
            }

            $row = Db::one(
                'SELECT `column_name` FROM `information_schema`.`columns`
                  WHERE `table_schema` = DATABASE() AND `table_name` = ? AND `column_name` = ? LIMIT 1',
                [$table, $column]
            );
            return $row !== null;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Stop the request when the database is older than the code.
     *
     * @param array<int,string> $tables
     * @param array<int,array<int,string>> $columns pairs of [table, column]
     * @throws HttpException
     */
    public static function guard(array $tables = [], array $columns = []): void
    {
        $missing = [];
        foreach ($tables as $table) {
            if (!self::hasTable($table)) {
                $missing[] = $table;
            }
        }
        foreach ($columns as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $table = (string) $pair[0];
            $column = (string) $pair[1];
            if (self::hasTable($table) && !self::hasColumn($table, $column)) {
                $missing[] = $table . '.' . $column;
            }
        }

        if ($missing === []) {
            return;
        }

        throw new HttpException(
            503,
            'DATABASE_NEEDS_UPDATE',
            'This database is older than the code. Run "php scripts/install.php" once to add the missing tables.',
            ['missing' => $missing]
        );
    }

    /**
     * Forget what is known about the tables (after a migration).
     */
    public static function forget(): void
    {
        self::$tables = [];
    }
}
