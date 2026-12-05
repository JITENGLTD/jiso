<?php
declare(strict_types=1);

/**
 * Installer / schema updater.
 *
 * Usage:
 *   php scripts/install.php [--admin-email=admin@example.com] [--admin-password=secret]
 *                           [--admin-name="Site Admin"] [--force]
 *
 * Creates the tables, installs the default feature flags and settings, and
 * creates the first super administrator. Safe to re-run: it only creates what
 * is missing and never drops existing data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

$appRoot = dirname(__DIR__);
require_once $appRoot . '/src/bootstrap.php';

use App\Core\Config;
use App\Core\Db;
use App\Core\Settings;
use App\Core\Password;
use App\Core\Str;

/** @return array<string,string|bool> */
function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $arg = substr($arg, 2);
        $pos = strpos($arg, '=');
        if ($pos === false) {
            $out[$arg] = true;
        } else {
            $out[substr($arg, 0, $pos)] = substr($arg, $pos + 1);
        }
    }
    return $out;
}


/**
 * Split a SQL file into individual statements.
 *
 * Line comments are removed first (they may appear between statements), then
 * the file is split on semicolons that are not inside a quoted string.
 *
 * @return string[]
 */
function splitStatements(string $sql): array
{
    // Remove /* */ block comments and -- line comments.
    $sql = (string) preg_replace('#/\*.*?\*/#s', '', $sql);
    $lines = [];
    foreach (explode("\n", $sql) as $line) {
        if (preg_match('/^\s*--/', $line) === 1) {
            continue;
        }
        $lines[] = $line;
    }
    $sql = implode("\n", $lines);

    // SQLite trigger bodies contain statement-ending semicolons before their
    // final END. Protect those semicolons before the generic splitter runs.
    $sql = (string) preg_replace_callback('/CREATE\s+TRIGGER\b.*?\bEND\s*;/is', static function (array $match): string {
        return str_replace(';', '__JISO_TRIGGER_SEMICOLON__', $match[0]);
    }, $sql);

    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        if ($char === "'" && !$inDouble) {
            $inSingle = !$inSingle;
        } elseif ($char === '"' && !$inSingle) {
            $inDouble = !$inDouble;
        }
        if ($char === ';' && !$inSingle && !$inDouble) {
            $statement = trim($buffer);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    $statement = trim($buffer);
    if ($statement !== '') {
        $statements[] = $statement;
    }
    return array_map(static fn(string $statement): string => str_replace('__JISO_TRIGGER_SEMICOLON__', ';', $statement), $statements);
}

$args = parseArgs($argv);

/**
 * True when the database refused a statement because a column it names does
 * not exist yet.
 *
 * SQLite says "no such column", MySQL says "Unknown column" or "Key
 * column ... doesn't exist in table". Such a statement is not broken: the
 * table is older than the schema, and the migration that adds the column
 * runs right after the schema.
 */
function isMissingColumn(Throwable $error): bool
{
    $message = $error->getMessage();
    foreach (['no such column', 'Unknown column', "doesn't exist in table", 'does not exist in table'] as $needle) {
        if (stripos($message, $needle) !== false) {
            return true;
        }
    }
    return false;
}

echo "=== JiSo installer ===\n";
echo 'Environment : ' . Config::str('APP_ENV', 'production') . "\n";
echo 'Database    : ' . Config::str('DB_DRIVER', 'mysql') . ' / ' . Config::str('DB_NAME', '(sqlite)') . "\n";
echo 'App URL     : ' . Config::str('APP_URL') . "\n\n";

/* ------------------------------------------------------------------ */
/* 1. Schema                                                           */
/* ------------------------------------------------------------------ */

$driver = Config::str('DB_DRIVER', 'mysql');
$schemaFile = $appRoot . '/sql/schema.' . ($driver === 'sqlite' ? 'sqlite' : 'mysql') . '.sql';

if (!is_file($schemaFile)) {
    fwrite(STDERR, "Schema file not found: {$schemaFile}\n");
    exit(1);
}

echo '1/5 Applying schema from ' . basename($schemaFile) . ' ... ';

$sql = (string) file_get_contents($schemaFile);
$statements = splitStatements($sql);
$applied = 0;
// A statement of the schema that needs a column the database does not have
// yet is not an error: the migration that adds the column runs a moment
// later, and the statement is tried again after it.
$deferred = [];
foreach ($statements as $statement) {
    if ($statement === '') {
        continue;
    }
    try {
        Db::pdo()->exec($statement);
        $applied++;
    } catch (Throwable $e) {
        if (isMissingColumn($e)) {
            $deferred[] = $statement;
            continue;
        }
        fwrite(STDERR, "\n   Failed statement:\n   " . substr($statement, 0, 200) . "\n   " . $e->getMessage() . "\n");
        exit(1);
    }
}
echo "ok ({$applied} statements" . ($deferred !== [] ? ', ' . count($deferred) . ' waiting for a migration' : '') . ")\n";

/* ------------------------------------------------------------------ */
/* 2. First administrator                                              */
/* ------------------------------------------------------------------ */

echo '2/5 Creating the first administrator ... ';

$now = Db::now();
$adminEmail = is_string($args['admin-email'] ?? null) ? $args['admin-email'] : 'admin@example.com';
$adminName = is_string($args['admin-name'] ?? null) ? $args['admin-name'] : 'Administrator';
$adminPassword = is_string($args['admin-password'] ?? null) ? $args['admin-password'] : '';

$existing = Db::one('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1', [strtolower($adminEmail)]);

if ($existing !== null) {
    $adminUserId = (int) $existing['id'];
    echo "skipped ({$adminEmail} already exists, id {$adminUserId})\n";
} else {
    if ($adminPassword === '') {
        $adminPassword = Str::hex(9);
        echo "\n   Generated password: {$adminPassword}\n";
        echo "   Store it now - it is not shown again.\n";
    }
    $adminUserId = Db::insert('users', [
        'email'            => strtolower($adminEmail),
        'username'         => 'admin',
        'password_hash'    => Password::hash($adminPassword),
        'role'             => 'super_admin',
        'status'           => 'active',
        'email_verified_at' => $now,
        'token_version'    => 1,
        'referral_code'    => 'ADMIN' . strtoupper(substr(Str::hex(4), 0, 8)),
        'created_at'       => $now,
        'updated_at'       => $now,
    ]);
    Db::insert('profiles', [
        'user_id'      => $adminUserId,
        'display_name' => $adminName,
        'about'        => '',
        'created_at'   => $now,
        'updated_at'   => $now,
    ]);
    echo "ok ({$adminEmail}, id {$adminUserId})\n";
}

/* ------------------------------------------------------------------ */
/* 2b. Migrations                                                       */
/* ------------------------------------------------------------------ */

/*
 * The main schema holds everything a fresh install needs. The files in
 * sql/migrations/ are the upgrade path for an installation that is already
 * running: they are applied in order and every applied file is recorded, so
 * running the installer twice does not apply anything twice.
 */

$migrationDirectory = $appRoot . '/sql/migrations';
$migrationFiles = [];
if (is_dir($migrationDirectory)) {
    $entries = scandir($migrationDirectory) ?: [];
    foreach ($entries as $entry) {
        // Every migration has a file for MySQL and a file for SQLite. The
        // SQLite one also ends with ".sql", so the driver has to be asked
        // before the suffix - otherwise the SQLite migrations are run on a
        // MySQL server and fail with a syntax error.
        if ($driver === 'sqlite') {
            if (!str_ends_with($entry, '.sqlite.sql')) {
                continue;
            }
        } elseif (!str_ends_with($entry, '.sql') || str_ends_with($entry, '.sqlite.sql')) {
            continue;
        }
        $migrationFiles[] = $entry;
    }
    sort($migrationFiles);
}

$appliedMigrations = [];
if ($migrationFiles !== []) {
    echo '2b/5 Applying the migrations ... ';
    try {
        // The table is part of the schema; this is only a safety net for an
        // installation that predates it.
        Db::pdo()->exec(
            'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `id`         INTEGER PRIMARY KEY AUTOINCREMENT,
                `name`       TEXT NOT NULL,
                `applied_at` TEXT NOT NULL
            )'
        );
    } catch (Throwable $e) {
        // MySQL needs the engine clause, so the table may already exist.
    }
    $rows = Db::all('SELECT `name` FROM `schema_migrations`', []);
    foreach ($rows as $row) {
        $appliedMigrations[(string) $row['name']] = true;
    }

    $applied = 0;
    foreach ($migrationFiles as $file) {
        if (isset($appliedMigrations[$file])) {
            continue;
        }
        $sql = (string) file_get_contents($migrationDirectory . '/' . $file);
        foreach (splitStatements($sql) as $statement) {
            if ($statement === '') {
                continue;
            }
            try {
                Db::pdo()->exec($statement);
            } catch (Throwable $e) {
                // A migration that runs twice may fail on an existing row.
                // That is not a reason to stop the installation.
                $message = $e->getMessage();
                // A statement that the current schema already satisfies is not
                // an error: the migration adds what is missing and skips what
                // is there.
                $benign = ['Duplicate', 'UNIQUE constraint', 'already exists', 'duplicate column', 'Duplicate column'];
                $harmless = false;
                foreach ($benign as $needle) {
                    if (stripos($message, $needle) !== false) {
                        $harmless = true;
                        break;
                    }
                }
                if (!$harmless) {
                    // The operator has to see the statement that the server
                    // refused: the message of the server names the position
                    // in it, but not the statement itself.
                    fwrite(STDERR, "\n   Failed in {$file}:\n");
                    fwrite(STDERR, '   ' . trim((string) preg_replace('/\s+/', ' ', $statement)) . "\n");
                    fwrite(STDERR, '   ' . $message . "\n");
                    fwrite(STDERR, "   The statement above is the one the database refused.\n");
                    exit(1);
                }
            }
        }
        Db::insert('schema_migrations', [
            'name' => $file,
            'applied_at' => Db::now(),
        ]);
        $applied++;
    }
    echo $applied > 0 ? "ok ({$applied} applied)\n" : "ok (nothing new)\n";
}

/* ------------------------------------------------------------------ */
/* The statements that waited for a migration                             */
/* ------------------------------------------------------------------ */

// The migration that adds the column has run, so the statements of the
// schema that needed it are tried again.
if ($deferred !== []) {
    $retried = 0;
    foreach ($deferred as $statement) {
        try {
            Db::pdo()->exec($statement);
            $retried++;
        } catch (Throwable $e) {
            fwrite(STDERR, "\n   Still failing:\n   " . substr($statement, 0, 200) . "\n   " . $e->getMessage() . "\n");
            exit(1);
        }
    }
    echo '   The ' . count($deferred) . ' statement(s) that waited for a migration are now in place (' . $retried . ").\n";
}

/* ------------------------------------------------------------------ */
/* 3. Seed data                                                        */
/* ------------------------------------------------------------------ */

echo '3/5 Installing default flags, settings and reference data ... ';

$seed = require $appRoot . '/sql/seed.php';

// Feature flags - insert only when missing, never overwrite an admin change.
foreach ($seed['feature_flags'] as $flag) {
    $exists = Db::exists('feature_flags', '`flag_key` = ?', [$flag['flag_key']]);
    if ($exists) {
        continue;
    }
    Db::insert('feature_flags', [
        'flag_key'      => $flag['flag_key'],
        'label'         => $flag['label'],
        'description'   => $flag['description'],
        'category'      => $flag['category'],
        'module'        => $flag['module'],
        'value_type'    => $flag['value_type'],
        'default_value' => $flag['default_value'],
        'mode'          => $flag['mode'],
        'is_premium'    => 0,
        'sort_order'    => $flag['sort_order'],
        'version'       => 1,
        'created_at'    => $now,
        'updated_at'    => $now,
        'updated_by'    => null,
    ]);
}

// Settings - same rule, an admin value always wins.
foreach ($seed['settings'] as $setting) {
    $exists = Db::exists('settings', '`setting_key` = ?', [$setting['setting_key']]);
    if ($exists) {
        continue;
    }
    Db::insert('settings', [
        'setting_key'   => $setting['setting_key'],
        'label'         => $setting['label'],
        'description'   => $setting['description'],
        'category'      => $setting['category'],
        'value_type'    => $setting['value_type'],
        'default_value' => $setting['default_value'],
        'value'         => $setting['value'],
        'scope'         => 'global',
        'min_value'     => $setting['min_value'] ?? null,
        'max_value'     => $setting['max_value'] ?? null,
        'is_secret'     => 0,
        'version'       => 1,
        'created_at'    => $now,
        'updated_at'    => $now,
        'updated_by'    => null,
    ]);
}

foreach ($seed['report_categories'] as $category) {
    if (Db::exists('report_categories', '`cat_key` = ?', [$category['cat_key']])) {
        continue;
    }
    Db::insert('report_categories', $category + ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
}

foreach ($seed['coin_packages'] as $package) {
    if (Db::count('coin_packages') > 0 && Db::exists('coin_packages', '`name` = ?', [$package['name']])) {
        continue;
    }
    Db::insert('coin_packages', $package + ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
}

foreach ($seed['subscription_plans'] as $plan) {
    if (Db::exists('subscription_plans', '`plan_key` = ?', [$plan['plan_key']])) {
        continue;
    }
    Db::insert('subscription_plans', $plan + ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
}

foreach ($seed['languages'] as $language) {
    if (Db::exists('languages', '`code` = ?', [$language['code']])) {
        continue;
    }
    Db::insert('languages', $language + ['created_at' => $now]);
}

// Provider configurations - idempotent, never overwrite admin changes.
foreach ($seed['provider_configurations'] as $provider) {
    if (Db::exists('provider_configurations', '`provider_key` = ?', [$provider['provider_key']])) {
        continue;
    }
    Db::insert('provider_configurations', [
        'provider_key'  => $provider['provider_key'],
        'display_name'  => $provider['display_name'],
        'is_active'     => $provider['is_active'],
        'priority'      => $provider['priority'],
        'config'        => $provider['config'],
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
}

// RBAC roles - idempotent.
foreach (($seed['rbac_roles'] ?? []) as $role) {
    if (Db::exists('roles', '`key` = ?', [$role['key']])) {
        continue;
    }
    Db::insert('roles', [
        'key'           => $role['key'],
        'name'          => $role['name'],
        'description'   => $role['description'],
        'scope_level'   => $role['scope_level'],
        'is_system'     => $role['is_system'],
        'is_active'     => $role['is_active'],
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
}

// Emergency event types - the catalogue the app reads from the API.
foreach (($seed['emergency_event_types'] ?? []) as $type) {
    if (Db::exists('emergency_event_types', '`type_key` = ?', [$type['type_key']])) {
        continue;
    }
    Db::insert('emergency_event_types', [
        'type_key'    => $type['type_key'],
        'label'       => $type['label'],
        'description' => $type['description'],
        'priority'    => $type['priority'],
        'is_active'   => $type['is_active'],
        'sort_order'  => $type['sort_order'],
        'created_at'  => $now,
        'updated_at'  => $now,
    ]);
}

// The first administrator holds the super administrator role in the RBAC
// table as well. Without this row the account has no permissions at all,
// because the permission check reads user_roles and not the role column of
// the users table.
$superAdminRole = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? LIMIT 1', ['super_admin']);
if ($superAdminRole !== null) {
    $hasRole = Db::exists(
        'user_roles',
        '`user_id` = ? AND `role_id` = ?',
        [$adminUserId, (int) $superAdminRole['id']]
    );
    if (!$hasRole) {
        Db::insert('user_roles', [
            'user_id'     => $adminUserId,
            'role_id'     => (int) $superAdminRole['id'],
            'scope_type'  => 'system',
            'scope_id'    => null,
            'granted_by'  => $adminUserId,
            'granted_at'  => $now,
            'expires_at'  => null,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}

// RBAC permissions - idempotent.
foreach (($seed['rbac_permissions'] ?? []) as $perm) {
    if (Db::exists('permissions', '`key` = ?', [$perm['key']])) {
        continue;
    }
    Db::insert('permissions', [
        'key'          => $perm['key'],
        'name'         => $perm['name'],
        'description'  => $perm['description'],
        'category'     => $perm['category'],
        'scope_level'  => $perm['scope_level'],
        'is_active'    => $perm['is_active'],
        'created_at'   => $now,
        'updated_at'   => $now,
    ]);
}

// RBAC role -> permission assignments.
foreach (($seed['rbac_role_permissions'] ?? []) as $rp) {
    $role = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? LIMIT 1', [$rp[0]]);
    $perm = Db::one('SELECT `id` FROM `permissions` WHERE `key` = ? LIMIT 1', [$rp[1]]);
    if ($role === null || $perm === null) {
        continue;
    }
    if (!Db::exists('role_permissions', '`role_id` = ? AND `permission_id` = ?', [(int) $role['id'], (int) $perm['id']])) {
        Db::insert('role_permissions', [
            'role_id'       => (int) $role['id'],
            'permission_id' => (int) $perm['id'],
            'created_at'    => $now,
        ]);
    }
}

// RBAC states - idempotent.
foreach (($seed['rbac_states'] ?? []) as $state) {
    if (Db::exists('states', '`code` = ?', [$state['code']])) {
        continue;
    }
    Db::insert('states', [
        'name'      => $state['name'],
        'code'      => $state['code'],
        'is_active' => $state['is_active'],
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

// RBAC LGAs - idempotent (matched by state code).
foreach (($seed['rbac_lgas'] ?? []) as $lga) {
    $state = Db::one('SELECT `id` FROM `states` WHERE `code` = ? LIMIT 1', [$lga['state_code']]);
    if ($state === null) {
        continue;
    }
    if (Db::exists('lgas', '`code` = ?', [$lga['code']])) {
        continue;
    }
    Db::insert('lgas', [
        'state_id' => (int) $state['id'],
        'name'     => $lga['name'],
        'code'     => $lga['code'],
        'is_active' => $lga['is_active'],
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

// RBAC wards - idempotent (matched by LGA code).
foreach (($seed['rbac_wards'] ?? []) as $ward) {
    $lga = Db::one('SELECT `id` FROM `lgas` WHERE `code` = ? LIMIT 1', [$ward['lga_code']]);
    if ($lga === null) {
        continue;
    }
    if (Db::exists('wards', '`code` = ?', [$ward['code']])) {
        continue;
    }
    Db::insert('wards', [
        'lga_id'   => (int) $lga['id'],
        'name'     => $ward['name'],
        'code'     => $ward['code'],
        'is_active' => $ward['is_active'],
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

// RBAC community units - idempotent (matched by ward code + name).
foreach (($seed['rbac_community_units'] ?? []) as $unit) {
    $ward = Db::one('SELECT `id` FROM `wards` WHERE `code` = ? LIMIT 1', [$unit['ward_code']]);
    if ($ward === null) {
        continue;
    }
    if (Db::exists('community_units', '`ward_id` = ? AND `name` = ?', [(int) $ward['id'], $unit['name']])) {
        continue;
    }
    Db::insert('community_units', [
        'ward_id'        => (int) $ward['id'],
        'name'           => $unit['name'],
        'type'           => $unit['type'],
        'status'         => $unit['status'],
        'requested_by'   => null,
        'approved_by'    => $unit['status'] === 'approved' ? $adminUserId : null,
        'approved_at'    => $unit['status'] === 'approved' ? $now : null,
        'rejection_reason' => null,
        'is_active'      => $unit['is_active'],
        'created_at'     => $now,
        'updated_at'     => $now,
    ]);
}

// RBAC geographic areas (recursive hierarchy) - idempotent.
// parent_ref is resolved to an actual parent_id after all areas are inserted.
$areaIds = [];
foreach (($seed['rbac_geographic_areas'] ?? []) as $area) {
    $exists = Db::exists('geographic_areas', '`code` = ?', [$area['code']]);
    if ($exists) {
        continue;
    }
    $parentId = null;
    if (!empty($area['parent_ref'])) {
        $parentId = $areaIds[$area['parent_ref']] ?? null;
    }
    $id = Db::insert('geographic_areas', [
        'parent_id'  => $parentId,
        'type'       => $area['type'],
        'name'       => $area['name'],
        'code'       => $area['code'],
        'is_active'  => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $areaIds[$area['code']] = (int) $id;
}

// Second pass: fix parent_id for areas whose parent appeared later in the list.
foreach (($seed['rbac_geographic_areas'] ?? []) as $area) {
    if (empty($area['parent_ref'])) {
        continue;
    }
    $row = Db::one('SELECT `id`, `parent_id` FROM `geographic_areas` WHERE `code` = ? LIMIT 1', [$area['code']]);
    if ($row === null) {
        continue;
    }
    $parentId = $areaIds[$area['parent_ref']] ?? null;
    if ($parentId !== null && (int) $row['parent_id'] !== $parentId) {
        Db::update('geographic_areas', ['parent_id' => $parentId, 'updated_at' => $now], '`id` = ?', [(int) $row['id']]);
    }
}

// The settings cache version must exist and must be bumped after seeding.
// Without the bump a server that cached the flag list before the install
// keeps answering with the old flags - a new flag would look unknown.
if (!Db::exists('settings_meta', '`key` = ?', ['version'])) {
    Db::insert('settings_meta', ['key' => 'version', 'value' => '1', 'updated_at' => $now]);
}
Settings::bumpVersion();

echo "ok\n";

/* ------------------------------------------------------------------ */
/* 3. Legal pages (default versions)                                   */
/* ------------------------------------------------------------------ */

echo '4/5 Installing default legal pages ... ';

require_once $appRoot . '/sql/legal_pages.php';
$legalPages = require $appRoot . '/sql/legal_pages.php';
foreach ($legalPages as $page) {
    $exists = Db::one(
            'SELECT `id` FROM `page_versions` WHERE `page_key` = ? AND `version` = ? LIMIT 1',
            [$page['page_key'], 1]
        );
    if ($exists !== null) {
        continue;
    }
    Db::insert('page_versions', [
        'page_key'     => $page['page_key'],
        'version'      => 1,
        'title'        => $page['title'],
        'body'         => $page['body'],
        'summary'      => $page['summary'] ?? null,
        'is_default'   => 1,
        'published_at' => $now,
        'created_by'   => null,
        'created_at'   => $now,
    ]);
}
echo "ok\n";

/* ------------------------------------------------------------------ */
/* 3b. The help articles                                                */
/* ------------------------------------------------------------------ */
/*
 * The guide that explains what was built and how to use it. The articles
 * are inserted only when the slug is missing, so an article that an
 * administrator has edited is never overwritten by a new installation.
 */

$helpArticles = $seed['help_articles'] ?? [];
if ($helpArticles !== []) {
    foreach ($helpArticles as $article) {
        if (Db::exists('help_articles', '`slug` = ?', [$article['slug']])) {
            continue;
        }
        Db::insert('help_articles', [
            'slug'         => $article['slug'],
            'title'        => $article['title'],
            'body'         => $article['body'],
            'category'     => $article['category'] ?? 'general',
            'sort_order'   => (int) ($article['sort_order'] ?? 100),
            'is_published' => (int) ($article['is_published'] ?? 1),
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);
    }
}

echo "\n=== Installation complete ===\n";
echo "Next steps:\n";
echo "  1. Copy .env.example to .env in the application root and fill in APP_KEY and the database details.\n";
echo "  2. Point your hosting document root at the public/ folder.\n";
echo "  3. Schedule the cron jobs described in docs/DEPLOYMENT.md.\n";
