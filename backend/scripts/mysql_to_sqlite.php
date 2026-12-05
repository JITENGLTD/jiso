<?php
declare(strict_types=1);

/**
 * Convert sql/schema.mysql.sql into sql/schema.sqlite.sql.
 *
 * The application targets MySQL/MariaDB on shared hosting. SQLite is used for
 * the automated test-suite and for local development without a MySQL server,
 * so the two schemas are kept in sync by this script rather than by hand.
 *
 * Usage: php scripts/mysql_to_sqlite.php
 */

$root = dirname(__DIR__);
$source = $root . '/sql/schema.mysql.sql';
$target = $root . '/sql/schema.sqlite.sql';

if (!is_file($source)) {
    fwrite(STDERR, "Missing source schema: {$source}\n");
    exit(1);
}

$sql = (string) file_get_contents($source);

// Strip session-level directives that SQLite does not understand.
$sql = preg_replace('/^SET\s+(NAMES|FOREIGN_KEY_CHECKS).*;$/mi', '', $sql) ?? $sql;

// Remove comments BEFORE splitting into blocks: a section header comment would
// otherwise be glued to the CREATE TABLE that follows it and hide that table.
$sql = (string) preg_replace('#/\*.*?\*/#s', '', $sql);
$withoutLineComments = [];
foreach (explode("\n", $sql) as $line) {
    if (preg_match('/^\s*--/', $line) === 1) {
        continue;
    }
    $withoutLineComments[] = $line;
}
$sql = implode("\n", $withoutLineComments);

$blocks = preg_split('/;\s*\n/', $sql) ?: [];
$out = [];
$indexes = [];

foreach ($blocks as $block) {
    $block = trim($block);
    if ($block === '' || !preg_match('/^CREATE TABLE/i', $block)) {
        continue;
    }

    if (!preg_match('/CREATE TABLE(?: IF NOT EXISTS)?\s+`([^`]+)`\s*\((.*)\)\s*(ENGINE=.*)?$/is', $block, $m)) {
        fwrite(STDERR, "Skipping unparsable block:\n" . substr($block, 0, 120) . "\n");
        continue;
    }

    $table = $m[1];
    $body = $m[2];

    // A MySQL column comment has no meaning in SQLite. It is removed
    // before the body is split, because a comment may contain a comma.
    $body = (string) preg_replace('/\bCOMMENT\s+(\'[^\']*\'|"[^"]*")/i', '', $body);

    // Split the table body into top-level definitions. Commas inside a
    // string or inside brackets do not separate two definitions.
    $parts = [];
    $depth = 0;
    $buffer = '';
    $quote = '';
    $length = strlen($body);
    for ($i = 0; $i < $length; $i++) {
        $char = $body[$i];
        if ($quote !== '') {
            $buffer .= $char;
            if ($char === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }
        if ($char === '(') {
            $depth++;
        } elseif ($char === ')') {
            $depth--;
        }
        if ($char === ',' && $depth === 0) {
            $parts[] = trim($buffer);
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    if (trim($buffer) !== '') {
        $parts[] = trim($buffer);
    }

    $columns = [];
    $hasAutoincrement = false;

    foreach ($parts as $part) {
        if (preg_match('/^PRIMARY KEY\s*\((.+)\)$/i', $part, $pm)) {
            continue; // handled with the AUTOINCREMENT column
        }
        if (preg_match('/^UNIQUE KEY\s+`?([^`\s(]+)`?\s*\((.+)\)$/i', $part, $km)) {
            $indexes[] = 'CREATE UNIQUE INDEX IF NOT EXISTS "' . $km[1] . '" ON "' . $table . '" (' . $km[2] . ');';
            continue;
        }
        if (preg_match('/^FULLTEXT\s+KEY\s+`?([^`\s(]+)`?\s*\((.+)\)$/i', $part, $km)) {
            // SQLite has no full text index in the schema. A normal index
            // keeps the lookups fast enough for development and tests.
            $indexes[] = 'CREATE INDEX IF NOT EXISTS "' . $km[1] . '" ON "' . $table . '" (' . $km[2] . ');';
            continue;
        }
        if (preg_match('/^KEY\s+`?([^`\s(]+)`?\s*\((.+)\)$/i', $part, $km)) {
            $indexes[] = 'CREATE INDEX IF NOT EXISTS "' . $km[1] . '" ON "' . $table . '" (' . $km[2] . ');';
            continue;
        }
        if (preg_match('/^CONSTRAINT/i', $part)) {
            continue;
        }

        $columns[] = convertColumn($part, $hasAutoincrement);
    }

    // Re-add the table level PRIMARY KEY when there is no AUTOINCREMENT column.
    if (!$hasAutoincrement) {
        foreach ($parts as $part) {
            if (preg_match('/^PRIMARY KEY\s*\((.+)\)$/i', $part, $pm)) {
                $columns[] = 'PRIMARY KEY (' . $pm[1] . ')';
            }
        }
    }

    $out[] = 'CREATE TABLE IF NOT EXISTS "' . $table . '" (' . "\n  " . implode(",\n  ", $columns) . "\n);";
}

$header = <<<TXT
-- =====================================================================
--  Schema - SQLite (auto-generated from sql/schema.mysql.sql by
--  scripts/mysql_to_sqlite.php - do not edit by hand).
--
--  Used for the automated test-suite and for local development.
--  Production deployments use sql/schema.mysql.sql.
-- =====================================================================

TXT;

file_put_contents(
    $target,
    $header . implode("\n\n", $out) . "\n\n" . implode("\n", $indexes) . "\n"
);

printf("Wrote %s (%d tables, %d indexes)\n", $target, count($out), count($indexes));

/**
 * Convert a single MySQL column definition into its SQLite equivalent.
 */
function convertColumn(string $definition, bool &$hasAutoincrement): string
{
    if (!preg_match('/^`([^`]+)`\s+(.*)$/s', $definition, $m)) {
        return $definition;
    }
    $name = $m[1];
    $rest = trim($m[2]);

    // A MySQL column comment has no meaning in SQLite and would confuse the
    // attribute detection below.
    $rest = trim((string) preg_replace('/\bCOMMENT\s+(\'[^\']*\'|"[^"]*")/i', '', $rest));

    $isAutoincrement = stripos($rest, 'AUTO_INCREMENT') !== false;
    $isPrimary = stripos($rest, 'PRIMARY KEY') !== false;

    // Normalise the type.
    $type = 'TEXT';
    $typePatterns = [
        '/^(BIGINT|INT|INTEGER|SMALLINT|TINYINT)\s*(UNSIGNED)?/i' => 'INTEGER',
        '/^(DECIMAL|NUMERIC|FLOAT|DOUBLE)\s*(\([^)]*\))?/i' => 'REAL',
        '/^(VARCHAR|CHAR|TEXT|MEDIUMTEXT|LONGTEXT|TINYTEXT|BLOB|LONGBLOB|VARBINARY)\b/i' => 'TEXT',
        '/^DATE\b/i' => 'TEXT',
        '/^DATETIME\b/i' => 'TEXT',
        '/^TIME\b/i' => 'TEXT',
    ];
    foreach ($typePatterns as $pattern => $replacement) {
        if (preg_match($pattern, $rest)) {
            $type = $replacement;
            break;
        }
    }

    $attributes = [];
    if (preg_match('/\bNOT NULL\b/i', $rest)) {
        $attributes[] = 'NOT NULL';
    }
    if (preg_match('/\bDEFAULT\s+(\'[^\']*\'|"[^"]*"|[^\s,]+)/i', $rest, $dm)) {
        $default = trim($dm[1]);
        // MySQL's CURRENT_TIMESTAMP style defaults are handled by the app.
        if (!preg_match('/^(CURRENT_TIMESTAMP|NOW\(\))$/i', $default)) {
            $attributes[] = 'DEFAULT ' . $default;
        }
    }

    if ($isAutoincrement) {
        $hasAutoincrement = true;
        return '"' . $name . '" INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    $suffix = implode(' ', $attributes);
    return '"' . $name . '" ' . $type . ($suffix !== '' ? ' ' . $suffix : '');
}
