# Engineering conventions

Read this before writing any code. It is the contract every module shares.

## 1. Stack

* PHP 8.1+ (no Composer packages, no build step, no Node).
* PDO with prepared statements only. MySQL/MariaDB in production, SQLite for
  tests and local development. Stay inside the portable SQL subset:
  `?` placeholders, `LIMIT ? OFFSET ?`, `NOW()` is **not** used — timestamps are
  produced by `Db::now()` (UTC).
* No long-polling, no `sleep()`, no background processes. Every endpoint
  returns immediately.

## 2. Layout

```
app root/
├── public/          document root - the only folder the browser can reach
│   ├── index.php    front controller
│   └── assets/      css + js (vanilla ES modules, no bundler)
├── api/v1/          route tables, one file per module
├── src/
│   ├── Core/        framework: Db, Router, Request, Response, Auth, Settings…
│   ├── Http/Controllers/   one controller per module
│   └── Domain/      business logic, grouped by module
├── config/          config.php + rate_limits.php (secrets live in ../.env)
├── cron/            scheduled maintenance scripts
├── sql/             schema + seed data
├── storage/         uploads, cache, logs (outside the web root)
└── docs/
```

Namespace `App\` maps to `src/`. `App\Core\Foo` → `src/Core/Foo.php`.
`App\Http\Controllers\FooController` → `src/Http/Controllers/FooController.php`.
`App\Domain\Foo\Bar` → `src/Domain/Foo/Bar.php`.

## 3. Request / response contract

Controllers extend `App\Http\Controllers\Controller` and **return a plain
array**. The router wraps it:

```json
{ "ok": true,  "data": { ... }, "meta": { ... } }
{ "ok": false, "error": { "code": "VALIDATION_ERROR", "message": "…", "details": { … } } }
```

A `_meta` key in the returned array is lifted into `meta` — use the helpers
`$this->collection()` (offset pagination) and `$this->cursor()` (`since_id`).

Errors: throw `App\Core\HttpException`. Never echo an error, never `die()`.

| Situation | Factory | HTTP |
|---|---|---|
| bad input | `HttpException::validation(['field' => 'msg'])` | 422 |
| not signed in | `HttpException::unauthorized()` | 401 |
| not allowed | `HttpException::forbidden()` | 403 |
| missing | `HttpException::notFound()` | 404 |
| conflict | `HttpException::conflict()` | 409 |
| too fast | `HttpException::tooManyRequests()` | 429 |
| feature off | `HttpException::featureDisabled('flag.key')` | 403 |

## 4. Authentication

* `Auth::user()` → the signed-in user or `null`. `Auth::id()` → int|null.
* `$this->userId()` → the current user id (throws 401 if missing).
* The mobile app sends `Authorization: Bearer <access_token>`; the web client
  uses the same token in a cookie. Never rely on a session.
* Passwords: `App\Core\Password::hash()` / `::verify()`.

## 5. Feature flags and settings — enforced server side

```php
$this->requireFeature('chat.media');            // throws 403 FEATURE_DISABLED
Settings::enabled('chat.media', $userId);        // boolean
Settings::flagInt('chat.max_group_size', $userId, 500);
Settings::settingInt('media.max_image_mb', $userId, 5);
Settings::settingBool('wallet.enabled', $userId, false);
```

* A route declares its flags in the route options: `['features' => ['chat.text']]`.
  The router checks them **before** the handler runs.
* Inside a handler use `$this->requireFeature(...)` for conditional logic.
* Flag keys and setting keys live in `sql/seed.php`. **Only add new keys there
  if the module needs a key that does not exist yet**; otherwise reuse.

## 6. Database rules

* `Db::one()`, `Db::all()`, `Db::val()`, `Db::insert()`, `Db::update()`,
  `Db::delete()`, `Db::exists()`, `Db::count()`, `Db::transaction()`.
* Always bind values. Never interpolate user input into SQL.
* Table and column names must be written with backticks: `` `groups` ``
  (reserved word in MySQL 8), `` `comments` ``, `` `users` ``.
* Every list endpoint is paginated. Never return an unbounded table.
* Index the columns you filter on (`conversation_id`, `user_id`, `created_at`).
* Timestamps: `Db::now()` for `DATETIME` columns; `gmdate('Y-m-d H:i:s', …)`
  for computed values.

## 7. Authorisation

Every read and write checks the caller explicitly:

* Only conversation members may read or post in a conversation.
* Only the owner may edit/delete their own content.
* Only group admins/moderators may manage members.
* Private media is delivered through `MediaService::deliver()`, never by
  guessing a file path.

## 8. Output escaping

* JSON responses: the encoder escapes nothing for you — never echo raw HTML
  into a JSON string field. Store and return plain text, and let the client
  escape it.
* HTML pages: `htmlspecialchars($value, ENT_QUOTES)`.

## 9. Routes

One file per module in `api/v1/`, returning a closure:

```php
<?php
use App\Core\Router;
use App\Http\Controllers\ChatController;

return function (Router $router): void {
    $router->get('/api/v1/conversations', [ChatController::class, 'index'], ['auth' => true]);
};
```

`api/v1/routes.php` includes every module file automatically — add your file
name to the list there **only if** it is not already listed.

Route options: `auth`, `features`, `roles`, `rate`, `csrf`, `terms`.

## 10. Rate limits

Use the existing buckets from `config/rate_limits.php`
(`login`, `register`, `chat`, `media`, `post`, `comment`, `signal`, `search`,
`poll`, `wallet`, `payment`, `transfer`, `report`, `admin`, `api`).
Add a new bucket in that file only if none fits.

## 11. Shared contracts (do not change the signatures)

```php
// App\Domain\Media\MediaService
MediaService::store(int $ownerId, array $file, array $options = []): array
MediaService::deliver(int $mediaId, int $viewerId): array   // ['path','mime','name','size']
MediaService::signedUrl(int $mediaId, int $viewerId, int $ttl = 300): string
MediaService::delete(int $mediaId, int $ownerId): void
MediaService::quotaUsed(int $ownerId): int

// App\Domain\Origin\OriginService
OriginService::findExactMatch(string $sha256): ?array
OriginService::findSimilarMedia(string $phash): array
OriginService::registerMedia(int $mediaId, string $sha256, ?string $phash, int $senderId): array
OriginService::linkReshare(int $originId, ?int $messageId, ?int $mediaId, ?int $postId, int $userId, string $linkType): void
OriginService::checkText(int $userId, string $text, ?int $messageId): ?array
OriginService::recordQuote(int $messageId, int $originalMessageId, ?int $originId, string $quotedText): void
OriginService::searchQuotable(string $query, int $userId, int $limit = 10): array

// App\Domain\Wallet\Ledger   (already implemented - do not modify)
Ledger::credit(int $userId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
Ledger::debit(int $userId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
Ledger::transfer(int $fromUserId, int $toUserId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
Ledger::splitSale(int $buyerId, int $creatorId, int $grossUnits, string $saleType, ?int $referenceId = null, string $note = ''): array
Ledger::balance(int $userId): int

// App\Domain\Premium\PremiumService
PremiumService::itemFor(string $itemType, int $refId): ?array
PremiumService::hasAccess(int $userId, string $itemType, int $refId): bool
PremiumService::priceInfo(int $userId, string $itemType, int $refId): array
PremiumService::unlock(int $userId, string $itemType, int $refId): array
```

If a contract class does not exist yet, create it with exactly those
signatures. If it already exists, use it as-is.

## 12. Style

* PHP 8.1 syntax, `declare(strict_types=1);`, typed properties and returns.
* Short doc-blocks explaining **why**, not what.
* No magic strings for feature flags, setting keys or reference types —
  use class constants.
* Keep endpoints fast: no unbounded queries, no `sleep`, no loops over
  thousands of rows.
