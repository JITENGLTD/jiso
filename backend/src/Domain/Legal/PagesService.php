<?php
declare(strict_types=1);

namespace App\Domain\Legal;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Terms;

/**
 * The legal pages (Terms, Privacy, Guidelines, ...) and their versions.
 *
 * A page is never edited in place: publishing creates a new version, so the
 * history stays intact and the users can always see what they accepted.
 * Publishing a new version of the Terms bumps `legal.terms_version`, which
 * makes every user accept the new text again before they can use the app.
 */
final class PagesService
{
    /** @var string[] */
    public const PAGE_KEYS = ['terms', 'privacy', 'guidelines', 'coins', 'encryption', 'guide'];

    /** The setting that holds the Terms version users must accept. */
    public const TERMS_VERSION_SETTING = 'legal.terms_version';

    /**
     * Every page with the version that is currently published.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function list(): array
    {
        $keys = self::pageKeys();
        $out = [];

        foreach ($keys as $key) {
            $current = self::current($key);
            $out[] = [
                'key' => $key,
                'title' => $current['title'] ?? self::defaultTitle($key),
                'version' => $current['version'] ?? 0,
                'published_at' => $current['published_at'] ?? null,
                'summary' => $current['summary'] ?? null,
                'is_default' => $current['is_default'] ?? false,
                'exists' => $current !== null,
                'requires_acceptance' => $key === Terms::PAGE_TERMS,
                'current_terms_version' => $key === Terms::PAGE_TERMS ? Terms::currentVersion() : null,
            ];
        }

        return $out;
    }

    /**
     * The published version of one page.
     *
     * @return array<string,mixed>|null
     */
    public static function current(string $key): ?array
    {
        self::assertKnownKey($key);

        $row = Db::one(
            'SELECT * FROM `page_versions` WHERE `page_key` = ? ORDER BY `version` DESC LIMIT 1',
            [$key]
        );
        if ($row === null) {
            return null;
        }

        return self::shape($row);
    }

    /**
     * The version history of one page.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function versions(string $key, int $limit, int $offset): array
    {
        self::assertKnownKey($key);

        $total = (int) Db::count('page_versions', '`page_key` = ?', [$key]);

        $rows = Db::all(
            'SELECT * FROM `page_versions` WHERE `page_key` = ? ORDER BY `version` DESC LIMIT ? OFFSET ?',
            [$key, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Publish a new version of a page.
     *
     * @return array<string,mixed>
     */
    public static function publish(string $key, string $title, string $body, ?string $summary, int $actorId): array
    {
        self::assertKnownKey($key);

        $title = trim($title);
        $body = trim($body);
        if ($title === '') {
            throw HttpException::validation(['title' => 'Give the page a title.']);
        }
        if ($body === '') {
            throw HttpException::validation(['body' => 'The page needs a body.']);
        }

        $version = self::nextVersion($key);
        $now = Db::now();

        $pageVersionId = Db::insert('page_versions', [
            'page_key' => $key,
            'version' => $version,
            'title' => mb_substr($title, 0, 200),
            'body' => $body,
            'summary' => $summary !== null && trim($summary) !== '' ? mb_substr(trim($summary), 0, 1000) : null,
            'is_default' => 0,
            'published_at' => $now,
            'created_by' => $actorId,
            'created_at' => $now,
        ]);

        // A new version of the Terms means everybody has to accept again.
        $termsBumped = false;
        if ($key === Terms::PAGE_TERMS) {
            Settings::setSetting(
                self::TERMS_VERSION_SETTING,
                $version,
                null,
                null,
                $actorId,
                'Terms version ' . $version . ' published'
            );
            $termsBumped = true;
        }

        Audit::log('admin.page_published', $actorId, 'page', $key, [
            'actor_role' => Auth::role(),
            'version' => $version,
            'title' => $title,
            'terms_version_bumped' => $termsBumped,
        ]);

        return [
            'key' => $key,
            'version' => $version,
            'id' => $pageVersionId,
            'title' => mb_substr($title, 0, 200),
            'summary' => $summary,
            'published_at' => $now,
            'terms_version_bumped' => $termsBumped,
            'current_terms_version' => $key === Terms::PAGE_TERMS ? Terms::currentVersion() : null,
        ];
    }

    /**
     * Restore the shipped default text of a page by publishing it again as
     * the newest version - the history is never rewritten.
     *
     * @return array<string,mixed>
     */
    public static function restoreDefault(string $key, int $actorId): array
    {
        self::assertKnownKey($key);

        $default = Db::one(
            'SELECT * FROM `page_versions` WHERE `page_key` = ? AND `is_default` = 1 ORDER BY `version` ASC LIMIT 1',
            [$key]
        );
        if ($default === null) {
            throw HttpException::notFound('This page has no default version to restore.');
        }

        $result = self::publish(
            $key,
            (string) $default['title'],
            (string) $default['body'],
            $default['summary'] === null ? null : (string) $default['summary'],
            $actorId
        );

        // Exactly one row carries the default flag, so the next restore
        // always finds the shipped text again.
        Db::update('page_versions', ['is_default' => 0], '`page_key` = ? AND `is_default` = 1', [$key]);
        Db::update('page_versions', ['is_default' => 1], '`page_key` = ? AND `version` = ?', [$key, (int) $result['version']]);

        Audit::log('admin.page_restored_default', $actorId, 'page', $key, [
            'actor_role' => Auth::role(),
            'version' => (int) $result['version'],
            'restored_from_version' => (int) $default['version'],
        ]);

        $result['restored_from_version'] = (int) $default['version'];
        return $result;
    }

    /**
     * What the given user has accepted, per page.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function acceptance(int $userId): array
    {
        $accepted = [];
        $rows = Db::all(
            'SELECT `page_key`, MAX(`version`) AS `version`, MAX(`accepted_at`) AS `accepted_at`
             FROM `page_acceptances` WHERE `user_id` = ? GROUP BY `page_key`',
            [$userId]
        );
        foreach ($rows as $row) {
            $accepted[(string) $row['page_key']] = [
                'version' => (int) $row['version'],
                'accepted_at' => $row['accepted_at'] ?? null,
            ];
        }

        $out = [];
        foreach (self::pageKeys() as $key) {
            $current = self::current($key);
            $currentVersion = $current['version'] ?? 0;
            $entry = $accepted[$key] ?? null;

            $out[] = [
                'page_key' => $key,
                'title' => $current['title'] ?? self::defaultTitle($key),
                'current_version' => $currentVersion,
                'accepted_version' => $entry['version'] ?? null,
                'accepted_at' => $entry['accepted_at'] ?? null,
                'needs_acceptance' => $key === Terms::PAGE_TERMS
                    ? Terms::needsAcceptance($userId)
                    : ($currentVersion > 0 && ($entry['version'] ?? 0) < $currentVersion),
            ];
        }

        return $out;
    }

    /**
     * The keys of every page that exists.
     *
     * @return string[]
     */
    public static function pageKeys(): array
    {
        $keys = self::PAGE_KEYS;
        try {
            $rows = Db::all('SELECT DISTINCT `page_key` FROM `page_versions` ORDER BY `page_key` ASC');
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($rows as $row) {
            $key = (string) $row['page_key'];
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * The next free version number of a page.
     */
    private static function nextVersion(string $key): int
    {
        $max = (int) Db::val('SELECT COALESCE(MAX(`version`), 0) FROM `page_versions` WHERE `page_key` = ?', [$key], 0);
        return $max + 1;
    }

    private static function assertKnownKey(string $key): void
    {
        if (!in_array($key, self::pageKeys(), true)) {
            throw HttpException::notFound('Unknown page: ' . $key);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shape(array $row): array
    {
        return [
            'key' => (string) $row['page_key'],
            'version' => (int) $row['version'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'summary' => $row['summary'] ?? null,
            'is_default' => (bool) ($row['is_default'] ?? false),
            'published_at' => $row['published_at'] ?? null,
            'created_by' => $row['created_by'] === null ? null : (int) $row['created_by'],
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    private static function defaultTitle(string $key): string
    {
        return match ($key) {
            'terms' => 'Terms and Conditions',
            'privacy' => 'Privacy Policy',
            'guidelines' => 'Community Guidelines',
            'coins' => 'Coin and Wallet Terms',
            'encryption' => 'Encryption Notice',
            'guide' => 'User Guide',
            default => ucfirst($key),
        };
    }
}
