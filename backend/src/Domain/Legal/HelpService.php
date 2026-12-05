<?php
declare(strict_types=1);

namespace App\Domain\Legal;

use App\Core\Db;
use App\Core\HttpException;

/**
 * The searchable help centre and the list of enabled languages.
 */
final class HelpService
{
    /** Hard ceiling for the searches. */
    private const SCAN_LIMIT = 5000;

    /**
     * Search the help articles.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function articles(array $filters, int $limit, int $offset): array
    {
        $where = ['`is_published` = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            // Wildcards are removed so a search term cannot scan the table.
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(`title` LIKE ? OR `body` LIKE ? OR `category` LIKE ?)';
            array_push($params, $needle, $needle, $needle);
        }

        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '') {
            $where[] = '`category` = ?';
            $params[] = $category;
        }

        $clause = implode(' AND ', $where);

        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT `id` FROM `help_articles` WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT `id`, `slug`, `title`, `category`, `sort_order`, `updated_at`, `body`
                 FROM `help_articles` WHERE %s
                 ORDER BY `sort_order` ASC, `title` ASC
                 LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'category' => (string) $row['category'],
                'excerpt' => \App\Core\Str::excerpt(strip_tags((string) $row['body']), 160),
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * One article by its slug.
     *
     * @return array<string,mixed>
     */
    public static function article(string $slug): array
    {
        $row = Db::one(
            'SELECT * FROM `help_articles` WHERE `slug` = ? AND `is_published` = 1 LIMIT 1',
            [$slug]
        );
        if ($row === null) {
            throw HttpException::notFound('No such help article.');
        }

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'category' => (string) $row['category'],
            'sort_order' => (int) $row['sort_order'],
            'updated_at' => $row['updated_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * The categories that are used by the published articles.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function categories(): array
    {
        $rows = Db::all(
            'SELECT `category`, COUNT(*) AS `total` FROM `help_articles`
             WHERE `is_published` = 1 GROUP BY `category` ORDER BY `category` ASC LIMIT 100'
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = ['category' => (string) $row['category'], 'total' => (int) $row['total']];
        }
        return $out;
    }

    /**
     * The languages the app is available in.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function languages(): array
    {
        $rows = Db::all(
            'SELECT `id`, `code`, `name`, `native_name`, `is_default`, `translations`, `created_at`
             FROM `languages` ORDER BY `is_default` DESC, `name` ASC LIMIT 100'
        );

        $out = [];
        foreach ($rows as $row) {
            $translations = $row['translations'] === null ? null : json_decode((string) $row['translations'], true);
            $out[] = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'native_name' => $row['native_name'] ?? null,
                'is_default' => (bool) $row['is_default'],
                'has_translations' => is_array($translations) && $translations !== [],
            ];
        }
        return $out;
    }
}
