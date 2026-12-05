<?php
declare(strict_types=1);

/**
 * Generate docs/openapi.yaml from the live route table.
 *
 * The route table is the single source of truth, so the documentation can
 * never drift from the implementation: a new endpoint is documented by
 * registering it. Hand-written detail (summaries, request bodies, response
 * schemas) lives in docs/openapi_details.php and is merged in here.
 *
 * Usage: php scripts/generate_openapi.php
 */

use App\Core\Router;

$appRoot = dirname(__DIR__);
require_once $appRoot . '/src/bootstrap.php';

/** @var Router $router */
$router = require $appRoot . '/api/v1/routes.php';
$details = require $appRoot . '/docs/openapi_details.php';

$routes = $router->routes();

/** Turn "sendMessage" into "Send message". */
function humanise(string $method): string
{
    $spaced = preg_replace('/(?<!^)[A-Z]/', ' $0', $method) ?? $method;
    return ucfirst(strtolower($spaced));
}

/** The module a path belongs to, used as the OpenAPI tag. */
function tagFor(string $path): string
{
    $segments = array_values(array_filter(explode('/', $path)));
    $module = $segments[2] ?? 'general';
    $names = [
        'auth' => 'Authentication',
        'users' => 'Users',
        'chat' => 'Chat',
        'media' => 'Media',
        'groups' => 'Groups',
        'broadcast' => 'Broadcast',
        'status' => 'Status',
        'feed' => 'Feed',
        'calls' => 'Calls',
        'wallet' => 'Wallet',
        'premium' => 'Premium',
        'origin' => 'Origin',
        'reports' => 'Reports',
        'notifications' => 'Notifications',
        'legal' => 'Legal',
        'admin' => 'Admin',
    ];
    return $names[$module] ?? ucfirst(str_replace(['-', '_'], ' ', $module));
}

/** Extract the {placeholders} of a path. */
function pathParameters(string $path): array
{
    preg_match_all('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', $path, $matches);
    $out = [];
    foreach ($matches[1] as $name) {
        $out[] = [
            'name' => $name,
            'in' => 'path',
            'required' => true,
            'schema' => ['type' => 'string'],
        ];
    }
    return $out;
}

/** Read the handler description from the controller method doc block. */
function handlerSummary(mixed $handler): string
{
    if (!is_array($handler) || count($handler) < 2) {
        return '';
    }
    [$class, $method] = $handler;
    if (!class_exists($class)) {
        return '';
    }
    try {
        $reflection = new ReflectionMethod($class, $method);
    } catch (Throwable) {
        return '';
    }
    $doc = $reflection->getDocComment();
    if ($doc === false) {
        return '';
    }
    if (preg_match('/@summary\s+(.+)/', $doc, $m) === 1) {
        return trim($m[1]);
    }
    // Fall back to the first sentence of the doc block.
    $clean = preg_replace('#^\s*/\*\*|\*/\s*$#', '', $doc) ?? $doc;
    $clean = preg_replace('/^\s*\*\s?/m', '', $clean) ?? $clean;
    $clean = trim(preg_replace('/\n{2,}/', "\n", $clean) ?? $clean);
    $lines = explode("\n", $clean);
    $first = trim($lines[0] ?? '');
    return $first === '' ? humanise((string) $method) : $first;
}

/* ------------------------------------------------------------------ */
/* Build the document                                                   */
/* ------------------------------------------------------------------ */

$paths = [];

foreach ($routes as $route) {
    // The route table already carries the full path, e.g. /api/v1/auth/login.
    $path = $route['path'];
    $method = strtolower($route['method']);
    $options = $route['options'];

    $key = strtoupper($method) . ' ' . $path;
    $detail = $details[$key] ?? [];

    $operation = [
        'tags' => [$detail['tag'] ?? tagFor($path)],
        'summary' => $detail['summary'] ?? handlerSummary($route['handler']),
        'description' => $detail['description'] ?? '',
        'operationId' => str_replace(['/', '{', '}'], ['_', '', ''], $path) . '_' . $method,
        'parameters' => pathParameters($path),
        'responses' => [],
    ];

    if ($operation['summary'] === '') {
        $handlerMethod = is_array($route['handler']) ? (string) ($route['handler'][1] ?? '') : '';
        $operation['summary'] = $handlerMethod !== '' ? humanise($handlerMethod) : strtoupper($method) . ' ' . $path;
    }

    // Query parameters that the endpoint understands.
    foreach (($detail['query'] ?? []) as $name => $schema) {
        $operation['parameters'][] = [
            'name' => $name,
            'in' => 'query',
            'required' => false,
            'schema' => is_array($schema) ? $schema : ['type' => 'string'],
        ];
    }

    if (($options['auth'] ?? false) === true) {
        $operation['security'] = [['bearerAuth' => []]];
    }

    if (isset($detail['requestBody'])) {
        $operation['requestBody'] = $detail['requestBody'];
    } elseif (in_array($method, ['post', 'put', 'patch'], true)) {
        $operation['requestBody'] = [
            'required' => false,
            'content' => [
                'application/json' => [
                    'schema' => ['type' => 'object', 'additionalProperties' => true],
                ],
            ],
        ];
    }

    // Success response.
    $successCode = $detail['success'] ?? ($method === 'post' ? '201' : '200');
    $successType = $detail['success_content_type'] ?? 'application/json';
    $operation['responses'][$successCode] = [
        'description' => $detail['success_description'] ?? 'Success',
        'content' => [
            $successType => [
                'schema' => $detail['success_schema'] ?? ['$ref' => '#/components/schemas/Envelope'],
            ],
        ],
    ];

    // Documented error responses.
    foreach (($detail['errors'] ?? []) as $status => $description) {
        $operation['responses'][(string) $status] = [
            'description' => $description,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/ErrorEnvelope'],
                ],
            ],
        ];
    }

    // The errors every endpoint can return.
    foreach ([400, 401, 403, 429, 500] as $status) {
        if (!isset($operation['responses'][(string) $status])) {
            $operation['responses'][(string) $status] = [
                'description' => match ($status) {
                    400 => 'Bad request',
                    401 => 'Authentication required',
                    403 => 'Not allowed',
                    429 => 'Rate limit exceeded',
                    default => 'Server error',
                },
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/ErrorEnvelope'],
                    ],
                ],
            ];
        }
    }

    if (!isset($paths[$path])) {
        $paths[$path] = [];
    }
    $paths[$path][$method] = $operation;
}

ksort($paths);

$document = [
    'openapi' => '3.0.3',
    'info' => [
        'title' => 'JiSo API',
        'version' => '1.0.0',
        'description' => <<<TXT
        Versioned JSON API for the JiSo platform: accounts, 1-on-1 and group
        messaging, media, status, a social feed, WebRTC calls, a coin wallet with
        a double-entry ledger, premium content, content-origin tracking and a
        moderation back office.

        **Authentication** - send `Authorization: Bearer <access_token>` on every
        call. Access tokens are short lived JWTs; refresh them with
        `POST /api/v1/auth/refresh`. The same tokens work for the mobile app, so
        no endpoint depends on cookies.

        **Envelope** - every response is `{"ok": true, "data": ..., "meta": ...}`
        or `{"ok": false, "error": {"code", "message", "details"}}`. The HTTP
        status always matches the outcome.

        **Feature flags** - many endpoints are gated by a feature flag. When a
        feature is switched off the endpoint answers `403` with the error code
        `FEATURE_DISABLED`. The permitted feature list for the signed-in user is
        returned by `GET /api/v1/auth/features` and refreshed on every login.

        **Limits** - list endpoints are paginated with `limit` and `offset`.
        Polling endpoints use `since_id` and return a tiny body when nothing
        changed.
        TXT,
    ],
    'servers' => [
        ['url' => 'https://your-domain.com', 'description' => 'Production'],
        ['url' => 'http://localhost:8080', 'description' => 'Local development'],
    ],
    'security' => [['bearerAuth' => []]],
    'tags' => buildTags($paths),
    'paths' => $paths,
    'components' => [
        'securitySchemes' => [
            'bearerAuth' => [
                'type' => 'http',
                'scheme' => 'bearer',
                'bearerFormat' => 'JWT',
                'description' => 'Access token issued by /auth/login or /auth/register.',
            ],
        ],
        'schemas' => schemas(),
    ],
];

/**
 * Build the tag list from the paths.
 */
function buildTags(array $paths): array
{
    $tags = [];
    foreach ($paths as $operations) {
        foreach ($operations as $operation) {
            foreach ($operation['tags'] as $tag) {
                $tags[$tag] = ['name' => $tag];
            }
        }
    }
    ksort($tags);
    return array_values($tags);
}

/**
 * The shared schemas.
 */
function schemas(): array
{
    return [
        'Envelope' => [
            'type' => 'object',
            'properties' => [
                'ok' => ['type' => 'boolean', 'example' => true],
                'data' => ['type' => 'object', 'nullable' => true],
                'meta' => ['type' => 'object', 'nullable' => true],
            ],
            'required' => ['ok'],
        ],
        'ErrorEnvelope' => [
            'type' => 'object',
            'properties' => [
                'ok' => ['type' => 'boolean', 'example' => false],
                'error' => [
                    'type' => 'object',
                    'properties' => [
                        'code' => ['type' => 'string', 'example' => 'VALIDATION_ERROR'],
                        'message' => ['type' => 'string', 'example' => 'The given data was invalid.'],
                        'details' => ['type' => 'object', 'nullable' => true],
                    ],
                    'required' => ['code', 'message'],
                ],
            ],
            'required' => ['ok', 'error'],
        ],
        'ErrorCode' => [
            'type' => 'string',
            'enum' => [
                'BAD_REQUEST', 'VALIDATION_ERROR', 'UNAUTHENTICATED', 'TOKEN_EXPIRED',
                'FORBIDDEN', 'FEATURE_DISABLED', 'NOT_FOUND', 'METHOD_NOT_ALLOWED',
                'CONFLICT', 'PAYLOAD_TOO_LARGE', 'RATE_LIMITED', 'CONTENT_LOCKED',
                'TERMS_REQUIRED', 'CSRF_FAILED', 'INTERNAL_ERROR', 'SERVICE_UNAVAILABLE',
            ],
        ],
        'Tokens' => [
            'type' => 'object',
            'properties' => [
                'access_token' => ['type' => 'string'],
                'refresh_token' => ['type' => 'string'],
                'token_type' => ['type' => 'string', 'example' => 'Bearer'],
                'expires_in' => ['type' => 'integer', 'example' => 7200],
            ],
        ],
        'User' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'username' => ['type' => 'string'],
                'email' => ['type' => 'string', 'nullable' => true],
                'phone' => ['type' => 'string', 'nullable' => true],
                'role' => ['type' => 'string', 'enum' => ['user', 'moderator', 'super_admin']],
                'status' => ['type' => 'string', 'enum' => ['active', 'suspended', 'banned', 'deleted']],
                'email_verified' => ['type' => 'boolean'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'last_seen_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'profile' => ['type' => 'object', 'nullable' => true],
            ],
        ],
        'FeatureFlag' => [
            'type' => 'object',
            'properties' => [
                'key' => ['type' => 'string', 'example' => 'chat.media'],
                'label' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'category' => ['type' => 'string'],
                'module' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
                'mode' => ['type' => 'string', 'enum' => ['on', 'off', 'allowlist', 'grant', 'revoke', 'value']],
                'source' => ['type' => 'string', 'enum' => ['global', 'allowlist', 'user_override']],
                'value' => ['nullable' => true],
                'value_type' => ['type' => 'string', 'enum' => ['bool', 'int', 'float', 'string', 'json']],
                'is_premium' => ['type' => 'boolean'],
            ],
        ],
        'Conversation' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'type' => ['type' => 'string', 'enum' => ['direct', 'group', 'broadcast']],
                'title' => ['type' => 'string', 'nullable' => true],
                'avatar_url' => ['type' => 'string', 'nullable' => true],
                'last_message' => ['type' => 'object', 'nullable' => true],
                'last_activity_at' => ['type' => 'string', 'format' => 'date-time'],
                'pinned' => ['type' => 'boolean'],
                'unread_count' => ['type' => 'integer'],
            ],
        ],
        'Message' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'conversation_id' => ['type' => 'integer'],
                'sender_id' => ['type' => 'integer', 'nullable' => true],
                'type' => ['type' => 'string', 'enum' => ['text', 'image', 'video', 'audio', 'voice', 'file', 'system', 'coin_transfer']],
                'body' => ['type' => 'string', 'nullable' => true],
                'e2e' => ['type' => 'boolean'],
                'media_id' => ['type' => 'integer', 'nullable' => true],
                'reply_to_id' => ['type' => 'integer', 'nullable' => true],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'edited_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'deleted_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'reactions' => ['type' => 'array', 'items' => ['type' => 'object']],
                'similarity_warning' => ['type' => 'object', 'nullable' => true],
            ],
        ],
        'Media' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'kind' => ['type' => 'string', 'enum' => ['image', 'video', 'audio', 'voice', 'file']],
                'mime_type' => ['type' => 'string'],
                'size_bytes' => ['type' => 'integer'],
                'width' => ['type' => 'integer', 'nullable' => true],
                'height' => ['type' => 'integer', 'nullable' => true],
                'duration_ms' => ['type' => 'integer', 'nullable' => true],
                'url' => ['type' => 'string'],
                'origin' => ['type' => 'object', 'nullable' => true],
                'duplicate' => ['type' => 'boolean'],
                'first_shared_by' => ['type' => 'object', 'nullable' => true],
            ],
        ],
        'Post' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'author_id' => ['type' => 'integer'],
                'body' => ['type' => 'string', 'nullable' => true],
                'visibility' => ['type' => 'string', 'enum' => ['public', 'friends', 'private']],
                'like_count' => ['type' => 'integer'],
                'comment_count' => ['type' => 'integer'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'Group' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'description' => ['type' => 'string', 'nullable' => true],
                'privacy' => ['type' => 'string', 'enum' => ['public', 'private']],
                'who_can_post' => ['type' => 'string', 'enum' => ['all', 'admins', 'approved']],
                'is_premium' => ['type' => 'boolean'],
                'join_price_units' => ['type' => 'integer'],
                'member_count' => ['type' => 'integer'],
            ],
        ],
        'Room' => [
            'type' => 'object',
            'properties' => [
                'room_code' => ['type' => 'string', 'description' => 'At least 128 bits of entropy.'],
                'status' => ['type' => 'string', 'enum' => ['waiting', 'active', 'ended']],
                'participants' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ],
        'IceConfig' => [
            'type' => 'object',
            'properties' => [
                'iceServers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'username' => ['type' => 'string', 'nullable' => true],
                            'credential' => ['type' => 'string', 'nullable' => true],
                        ],
                    ],
                ],
                'turn_available' => ['type' => 'boolean'],
            ],
        ],
        'Wallet' => [
            'type' => 'object',
            'properties' => [
                'balance_units' => ['type' => 'integer', 'description' => 'Internal units. 1 coin = wallet.coin_subunits units.'],
                'coins' => ['type' => 'number'],
                'lifetime_earned_units' => ['type' => 'integer'],
                'lifetime_spent_units' => ['type' => 'integer'],
                'is_frozen' => ['type' => 'boolean'],
            ],
        ],
        'LedgerEntry' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'txn_id' => ['type' => 'string'],
                'direction' => ['type' => 'string', 'enum' => ['credit', 'debit']],
                'amount_units' => ['type' => 'integer'],
                'balance_after_units' => ['type' => 'integer'],
                'reference_type' => ['type' => 'string', 'nullable' => true],
                'reference_id' => ['type' => 'integer', 'nullable' => true],
                'note' => ['type' => 'string', 'nullable' => true],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'Call' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'caller_id' => ['type' => 'integer'],
                'callee_id' => ['type' => 'integer', 'nullable' => true],
                'conversation_id' => ['type' => 'integer', 'nullable' => true],
                'type' => ['type' => 'string', 'enum' => ['voice', 'video']],
                'status' => ['type' => 'string', 'enum' => ['initiated', 'ringing', 'answered', 'completed', 'missed', 'rejected', 'cancelled', 'busy', 'timed_out']],
                'direction' => ['type' => 'string', 'enum' => ['incoming', 'outgoing']],
                'is_caller' => ['type' => 'boolean'],
                'room_code' => ['type' => 'string', 'nullable' => true, 'description' => 'The unguessable code of the signalling room of this call.'],
                'peer' => ['type' => 'object', 'nullable' => true, 'description' => 'The other side of the call, as the reader sees them.'],
                'duration_seconds' => ['type' => 'integer'],
                'end_reason' => ['type' => 'string', 'nullable' => true],
                'started_at' => ['type' => 'string', 'format' => 'date-time'],
                'answered_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'ended_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'PaymentRequest' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'payment_id' => ['type' => 'integer', 'nullable' => true],
                'package_id' => ['type' => 'integer', 'nullable' => true],
                'coins' => ['type' => 'integer'],
                'amount_minor' => ['type' => 'integer', 'description' => 'The price of the package in the small units of the currency (kobo).'],
                'currency' => ['type' => 'string', 'example' => 'NGN'],
                'bank' => ['type' => 'string', 'nullable' => true],
                'account_name' => ['type' => 'string', 'nullable' => true],
                'account_number' => ['type' => 'string', 'nullable' => true],
                'reference' => ['type' => 'string', 'nullable' => true],
                'paid_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'evidence_media_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'The picture of the receipt. It has to be a file of the member who sends it.'],
                'evidence_url' => ['type' => 'string', 'nullable' => true],
                'note' => ['type' => 'string', 'nullable' => true],
                'status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected']],
                'reviewed_by' => ['type' => 'integer', 'nullable' => true],
                'reviewed_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'review_note' => ['type' => 'string', 'nullable' => true, 'description' => 'Why the request was refused. The member can read it and send better proof.'],
                'resubmissions' => ['type' => 'integer', 'description' => 'How many times the proof was sent again.'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'StatementEntry' => [
            'type' => 'object',
            'description' => 'One movement of a wallet, in words.',
            'properties' => [
                'id' => ['type' => 'integer'],
                'txn_id' => ['type' => 'string'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'direction' => ['type' => 'string', 'enum' => ['credit', 'debit']],
                'amount_units' => ['type' => 'integer'],
                'balance_after_units' => ['type' => 'integer'],
                'currency' => ['type' => 'string', 'example' => 'COIN'],
                'cause' => ['type' => 'string', 'description' => 'The group of the movement: purchase, sale, transfer, withdrawal, advertising, business, bonus.'],
                'cause_label' => ['type' => 'string', 'description' => 'What happened, in words.'],
                'reference_type' => ['type' => 'string'],
                'reference_id' => ['type' => 'integer', 'nullable' => true],
                'description' => ['type' => 'string'],
                'fee_units' => ['type' => 'integer', 'description' => 'The part that went to the platform.'],
                'net_units' => ['type' => 'integer', 'nullable' => true, 'description' => 'The part that went to the other side.'],
                'commission_percent' => ['type' => 'number', 'nullable' => true],
                'counterparty' => ['type' => 'object', 'nullable' => true],
            ],
        ],
        'PremiumItem' => [
            'type' => 'object',
            'properties' => [
                'item_type' => ['type' => 'string', 'enum' => ['profile', 'status', 'post', 'video', 'image', 'bundle', 'group', 'podcast', 'media']],
                'ref_id' => ['type' => 'integer'],
                'price_units' => ['type' => 'integer'],
                'access_mode' => ['type' => 'string', 'enum' => ['permanent', 'timed']],
                'duration_hours' => ['type' => 'integer'],
                'watermark' => ['type' => 'boolean'],
            ],
        ],
        'OriginRecord' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'content_hash' => ['type' => 'string'],
                'first_sender' => ['type' => 'object'],
                'first_shared_at' => ['type' => 'string', 'format' => 'date-time'],
                'is_disputed' => ['type' => 'boolean'],
                'links_count' => ['type' => 'integer'],
            ],
        ],
        'Report' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'target_type' => ['type' => 'string'],
                'target_id' => ['type' => 'integer'],
                'category' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['open', 'reviewing', 'resolved', 'dismissed']],
                'priority' => ['type' => 'integer'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'Notification' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string'],
                'data' => ['type' => 'object', 'nullable' => true],
                'read_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
        'Pagination' => [
            'type' => 'object',
            'properties' => [
                'total' => ['type' => 'integer'],
                'limit' => ['type' => 'integer'],
                'offset' => ['type' => 'integer'],
                'has_more' => ['type' => 'boolean'],
            ],
        ],
        'Cursor' => [
            'type' => 'object',
            'properties' => [
                'last_id' => ['type' => 'integer'],
                'count' => ['type' => 'integer'],
            ],
        ],
    ];
}

/* ------------------------------------------------------------------ */
/* Emit                                                                 */
/* ------------------------------------------------------------------ */

function yamlEscape(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * True when a string cannot be written as a plain YAML scalar.
 *
 * A plain scalar ends at ": " and a " #" starts a comment, so any text
 * containing them has to be quoted or the document does not parse.
 */
function yamlNeedsQuotes(string $text): bool
{
    if ($text === '' || $text !== trim($text)) {
        return true;
    }
    // A plain scalar may not start with an indicator character.
    if (preg_match('/^[-?:,\[\]{}#&*!|>\'"%@`]/', $text) === 1) {
        return true;
    }
    // "- " at the start would be read as a sequence entry.
    if (str_starts_with($text, '- ')) {
        return true;
    }
    // ": " ends the scalar, a trailing ":" does too.
    if (str_contains($text, ': ') || str_ends_with($text, ':')) {
        return true;
    }
    // " #" starts a comment.
    if (str_contains($text, ' #')) {
        return true;
    }
    // Control characters are not allowed in a plain scalar.
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1) {
        return true;
    }
    // A plain scalar that reads as a number, a boolean or null changes type.
    if (preg_match('/^(true|false|null|yes|no|on|off|~)$/i', $text) === 1) {
        return true;
    }
    if (preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $text) === 1) {
        return true;
    }
    return false;
}

/**
 * Very small YAML emitter for the structures used above.
 */
function yamlDump(mixed $value, int $indent = 0): string
{
    $pad = str_repeat('  ', $indent);

    if (is_array($value) && $value !== [] && array_is_list($value)) {
        $out = '';
        foreach ($value as $item) {
            $rendered = rtrim(yamlDump($item, $indent + 1), "\n");
            $out .= $pad . '- ' . ltrim($rendered, ' ') . "\n";
        }
        return $out;
    }

    if (is_array($value)) {
        $out = '';
        foreach ($value as $key => $item) {
            $label = is_int($key) ? (string) $key : $key;
            // Numeric-looking keys (HTTP status codes) must stay strings.
            if (preg_match('/^[0-9]+$/', $label) === 1) {
                $label = "'" . $label . "'";
            } elseif (yamlNeedsQuotes($label)) {
                $label = yamlEscape($label);
            }
            if (is_array($item) && $item !== []) {
                $out .= $pad . $label . ":\n" . yamlDump($item, $indent + 1);
                continue;
            }
            if (is_array($item)) {
                $out .= $pad . $label . ": {}\n";
                continue;
            }
            $out .= $pad . $label . ': ' . yamlScalar($item) . "\n";
        }
        return $out;
    }

    return $pad . yamlScalar($value) . "\n";
}

function yamlScalar(mixed $value): string
{
    if ($value === null) {
        return 'null';
    }
    if ($value === '') {
        return "''";
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    $text = (string) $value;
    if (str_contains($text, "\n") || yamlNeedsQuotes($text)) {
        return yamlEscape($text);
    }
    return $text;
}

$yaml = "# ---------------------------------------------------------------------\n"
    . "#  JiSo API - generated by scripts/generate_openapi.php\n"
    . "#  Do not edit by hand: the route table is the source of truth.\n"
    . "#  Re-run: php scripts/generate_openapi.php\n"
    . "# ---------------------------------------------------------------------\n"
    . yamlDump($document);

file_put_contents($appRoot . '/docs/openapi.yaml', $yaml);

$endpointCount = 0;
foreach ($paths as $operations) {
    $endpointCount += count($operations);
}

printf("Wrote docs/openapi.yaml (%d paths, %d operations)\n", count($paths), $endpointCount);
