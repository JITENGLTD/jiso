<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;
use App\Core\Settings;

/**
 * Legal pages and user acceptance.
 *
 * The current version of the Terms is stored in the settings registry
 * (`legal.terms_version`). When the administrator publishes a new version the
 * number changes and every user is asked to accept again before they can use
 * the app. The accepted version and timestamp are stored per user.
 */
final class Terms
{
    public const PAGE_TERMS = 'terms';

    /** Every legal page the platform publishes. */
    public const PAGE_KEYS = ['terms', 'privacy', 'guidelines', 'coins', 'encryption', 'guide'];

    /** The version of the Terms users currently have to accept. */
    public static function currentVersion(): int
    {
        return max(1, Settings::settingInt('legal.terms_version', null, 1));
    }

    /** The version a given user has accepted (null when never accepted). */
    public static function acceptedVersion(int $userId): ?int
    {
        $row = Db::one(
            'SELECT `version` FROM `page_acceptances` WHERE `user_id` = ? AND `page_key` = ? ORDER BY `version` DESC LIMIT 1',
            [$userId, self::PAGE_TERMS]
        );
        return $row === null ? null : (int) $row['version'];
    }

    /** True when the user still has to accept the current version. */
    public static function needsAcceptance(int $userId): bool
    {
        if (!Settings::settingBool('legal.require_acceptance', null, true)) {
            return false;
        }
        $accepted = self::acceptedVersion($userId);
        return $accepted === null || $accepted < self::currentVersion();
    }

    /** Record an acceptance. */
    public static function accept(int $userId, ?int $version = null): int
    {
        $version = $version ?? self::currentVersion();
        $exists = Db::exists(
            'page_acceptances',
            '`user_id` = ? AND `page_key` = ? AND `version` = ?',
            [$userId, self::PAGE_TERMS, $version]
        );
        if (!$exists) {
            Db::insert('page_acceptances', [
                'user_id'     => $userId,
                'page_key'    => self::PAGE_TERMS,
                'version'     => $version,
                'accepted_at' => Db::now(),
            ]);
        }
        return $version;
    }

    /** The published body of the current version of a page. */
    public static function page(string $pageKey, ?int $version = null): ?array
    {
        $row = $version === null
            ? Db::one('SELECT * FROM `page_versions` WHERE `page_key` = ? ORDER BY `version` DESC LIMIT 1', [$pageKey])
            : Db::one('SELECT * FROM `page_versions` WHERE `page_key` = ? AND `version` = ? LIMIT 1', [$pageKey, $version]);
        if ($row === null) {
            return null;
        }
        return [
            'key' => (string) $row['page_key'],
            'version' => (int) $row['version'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'summary' => $row['summary'] ?? null,
            'published_at' => $row['published_at'] ?? null,
        ];
    }

    /**
     * The newest published version of any legal page.
     *
     * Used by the legal module to tell the client which text it is looking
     * at, and by the admin panel to show the version history.
     */
    public static function publishedVersion(string $pageKey): int
    {
        return (int) Db::val(
            'SELECT COALESCE(MAX(`version`), 0) FROM `page_versions` WHERE `page_key` = ?',
            [$pageKey],
            0
        );
    }

    /**
     * The versions a user has accepted, per page.
     *
     * @return array<string,array{version:int,accepted_at:?string}>
     */
    public static function acceptedVersions(int $userId): array
    {
        $rows = Db::all(
            'SELECT `page_key`, MAX(`version`) AS `version`, MAX(`accepted_at`) AS `accepted_at`
             FROM `page_acceptances` WHERE `user_id` = ? GROUP BY `page_key`',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['page_key']] = [
                'version' => (int) $row['version'],
                'accepted_at' => $row['accepted_at'] === null ? null : (string) $row['accepted_at'],
            ];
        }
        return $out;
    }
}
