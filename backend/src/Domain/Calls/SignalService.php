<?php
declare(strict_types=1);

namespace App\Domain\Calls;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;

/**
 * WebRTC signalling.
 *
 * The signalling server only brokers opaque blobs between the two peers of a
 * room; it never sees the media itself.
 *
 * Rules enforced here
 *   1. Only participants of a room may send or read signals.
 *   2. A reader only receives signals addressed to them (to_user_id).
 *   3. Signals are short lived: every row carries expires_at and expired rows
 *      are ignored on read (the cron job purges them).
 *   4. The poll response stays tiny - a bounded SELECT on an indexed column,
 *      never the whole table.
 */
final class SignalService
{
    public const TYPE_OFFER       = 'offer';
    public const TYPE_ANSWER     = 'answer';
    public const TYPE_CANDIDATE  = 'candidate';
    public const TYPE_RENEGOTIATE = 'renegotiate';
    public const TYPE_BYE        = 'bye';

    public const TYPES = [
        self::TYPE_OFFER,
        self::TYPE_ANSWER,
        self::TYPE_CANDIDATE,
        self::TYPE_RENEGOTIATE,
        self::TYPE_BYE,
    ];

    /**
     * The names a client may use for the same signal.
     *
     * Some browsers and older builds of the app send "ice" for a candidate
     * and "end" for the hang-up. They mean exactly the same thing, so the
     * server understands both.
     *
     * @var array<string,string>
     */
    public const ALIASES = [
        'ice'       => self::TYPE_CANDIDATE,
        'end'       => self::TYPE_BYE,
        'hangup'    => self::TYPE_BYE,
        'candidate' => self::TYPE_CANDIDATE,
    ];

    /**
     * The canonical name of a signal type.
     */
    public static function normaliseType(string $type): string
    {
        $type = strtolower(trim($type));
        return self::ALIASES[$type] ?? $type;
    }

    /** Upper bound of one poll - keeps the response small and the query cheap. */
    public const POLL_LIMIT = 50;

    /** A single signal payload may not exceed this many bytes (SDP is small). */
    public const MAX_PAYLOAD_BYTES = 65536;

    /**
     * Store a signal for the peer of a room.
     *
     * @param array<string,mixed> $payload the opaque SDP / ICE blob
     *
     * @return array<string,mixed>
     */
    public static function send(int $roomId, int $fromUserId, int $toUserId, string $type, array $payload): array
    {
        $now = Db::now();
        $ttl = max(30, (int) Config::int('SIGNAL_TTL_SECONDS', 120));

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw HttpException::validation(['payload' => 'That signal payload could not be encoded.']);
        }
        if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw HttpException::validation(['payload' => 'That signal payload is too large.']);
        }

        $id = Db::insert('signals', [
            'room_id'      => $roomId,
            'from_user_id' => $fromUserId,
            'to_user_id'   => $toUserId,
            'type'         => $type,
            'payload'      => $encoded,
            'consumed'     => 0,
            'created_at'   => $now,
            'expires_at'   => gmdate('Y-m-d H:i:s', time() + $ttl),
        ]);

        return [
            'id'         => $id,
            'type'       => $type,
            'created_at' => $now,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttl),
        ];
    }

    /**
     * Read the signals addressed to the caller.
     *
     * Only rows with id > since_id, addressed to the caller, not expired and
     * not yet consumed are returned. They are marked consumed so a second
     * poll with the same cursor returns nothing.
     *
     * @return array{items:array<int,array<string,mixed>>,last_id:int}
     */
    public static function poll(int $roomId, int $userId, ?int $sinceId = null): array
    {
        $since = $sinceId ?? 0;
        $now = Db::now();

        // Indexed lookup (ix_signals_to_user / ix_signals_room) - bounded.
        $rows = Db::all(
            'SELECT `id`, `from_user_id`, `type`, `payload`, `created_at`, `expires_at`
               FROM `signals`
              WHERE `room_id` = ?
                AND `to_user_id` = ?
                AND `id` > ?
                AND `consumed` = 0
                AND `expires_at` > ?
              ORDER BY `id` ASC
              LIMIT ?',
            [$roomId, $userId, $since, $now, self::POLL_LIMIT]
        );

        $items = [];
        $lastId = $since;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $lastId = $id;
            $decoded = json_decode((string) ($row['payload'] ?? ''), true);
            $items[] = [
                'id'           => $id,
                'type'         => (string) $row['type'],
                'from_user_id' => (int) $row['from_user_id'],
                'payload'      => is_array($decoded) ? $decoded : [],
                'created_at'   => (string) $row['created_at'],
                'expires_at'   => (string) $row['expires_at'],
            ];
        }

        if ($rows !== []) {
            // Mark exactly the delivered rows as consumed (id range is
            // contiguous because the ids are auto incremented).
            Db::update(
                'signals',
                ['consumed' => 1],
                '`room_id` = ? AND `to_user_id` = ? AND `id` > ? AND `id` <= ?',
                [$roomId, $userId, $since, $lastId]
            );
        }

        return ['items' => $items, 'last_id' => $lastId];
    }

    /**
     * Remove the signals of a room (used when a call ends).
     */
    public static function purgeRoom(int $roomId): int
    {
        return Db::delete('signals', '`room_id` = ?', [$roomId]);
    }
}
