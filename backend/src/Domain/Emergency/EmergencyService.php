<?php
declare(strict_types=1);

namespace App\Domain\Emergency;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Mailer;
use App\Core\Settings;
use App\Domain\Chat\ConversationService;
use App\Domain\Feed\PostService;
use App\Domain\Notifications\NotificationService;
use App\Domain\Notifications\PushService;
use App\Domain\Rbac\RbacService;
use App\Domain\Wallet\Ledger;

/**
 * Emergency SOS Network.
 *
 * One-tap emergency activation that mobilizes trusted contacts, community
 * members, and verified volunteers. Escalates through four layers when no
 * acknowledgement is received.
 *
 * Privacy-first: exact address is hidden from the public; only accepted
 * responders receive precise coordinates. Emergency data is retained per
 * policy and audited.
 */
final class EmergencyService
{
    /* ------------------------------------------------------------------ */
    /* Event types                                                        */
    /* ------------------------------------------------------------------ */

    public const TYPE_SECURITY      = 'security';
    public const TYPE_MEDICAL       = 'medical';
    public const TYPE_ACCIDENT      = 'accident';
    public const TYPE_FIRE          = 'fire';
    public const TYPE_DOMESTIC      = 'domestic_violence';
    public const TYPE_OTHER         = 'other';

    /** @var string[] */
    public const TYPES = [
        self::TYPE_SECURITY,
        self::TYPE_MEDICAL,
        self::TYPE_ACCIDENT,
        self::TYPE_FIRE,
        self::TYPE_DOMESTIC,
        self::TYPE_OTHER,
    ];

    /* Statuses */
    public const STATUS_ACTIVE        = 'active';
    public const STATUS_ACKNOWLEDGED  = 'acknowledged';
    public const STATUS_RESOLVED      = 'resolved';
    public const STATUS_CANCELLED     = 'cancelled';
    public const STATUS_FALSE_ALARM   = 'false_alarm';

    /** @var string[] */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_RESOLVED,
        self::STATUS_CANCELLED,
        self::STATUS_FALSE_ALARM,
    ];

    /* ------------------------------------------------------------------ */
    /* The escalation ladder                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The layers of the ladder, in the order they are alerted:
     *
     *   0  emergency contacts   - immediately, the people the user picked
     *   1  friends              - after 30 seconds without an answer
     *   2  community coordinators - after 60 seconds (the ward / community)
     *   3  LGA coordinators      - after 90 seconds (the local government)
     *   4  state coordinators    - after 120 seconds (the state)
     *
     * Level 4 also widens the alert to the ward and invites the verified
     * volunteer responders.
     */
    public const LAYER_CONTACTS  = 'contacts';
    public const LAYER_FRIENDS   = 'friends';
    public const LAYER_COMMUNITY = 'community';
    public const LAYER_LGA       = 'lga';
    public const LAYER_STATE     = 'state';
    public const LAYER_WARD      = 'ward';
    public const LAYER_VOLUNTEERS = 'volunteers';

    /** level => [seconds after activation, layer key, label] */
    public const LADDER = [
        1 => [30, self::LAYER_FRIENDS,   'Friends'],
        2 => [60, self::LAYER_COMMUNITY, 'Community coordinators'],
        3 => [90, self::LAYER_LGA,       'LGA coordinators'],
        4 => [120, self::LAYER_STATE,     'State coordinators'],
    ];

    /* Escalation levels (seconds after activation) */
    public const LEVEL_1_SECONDS = 30;
    public const LEVEL_2_SECONDS = 60;
    public const LEVEL_3_SECONDS = 90;
    public const LEVEL_4_SECONDS = 120;

    /** How an SOS was raised - the screen adapts to it. */
    public const SOURCE_QUICK    = 'quick';
    public const SOURCE_DETAILED = 'detailed';
    public const SOURCE_VOICE    = 'voice';

    /** The catalogue of emergencies a person may raise. */
    public const REQUEST_CATEGORIES = [
        'blood', 'medicine', 'food', 'water', 'shelter', 'transport', 'rescue_items', 'other',
    ];

    /** The minimum length of the description of a non-emergency request. */
    public const REQUEST_MIN_DETAILS = 40;

    /** The minimum number of items a non-emergency request must name. */
    public const REQUEST_MIN_ITEMS = 1;

    /** Search radius options (km) */
    public const RADIUS_1KM  = 1;
    public const RADIUS_2KM  = 2;
    public const RADIUS_5KM  = 5;
    public const RADIUS_10KM = 10;

    /* Volunteer types */
    public const VOLUNTEER_SECURITY = 'security';
    public const VOLUNTEER_FIRST_AID = 'first_aid';
    public const VOLUNTEER_MEDICAL  = 'medical';
    public const VOLUNTEER_FIRE     = 'fire';
    public const VOLUNTEER_COMMUNITY = 'community';

    /** @var string[] */
    public const VOLUNTEER_TYPES = [
        self::VOLUNTEER_SECURITY,
        self::VOLUNTEER_FIRST_AID,
        self::VOLUNTEER_MEDICAL,
        self::VOLUNTEER_FIRE,
        self::VOLUNTEER_COMMUNITY,
    ];

    /* The modes of an alert */
    public const ALERT_MODE_AUDIO      = 'audio';
    public const ALERT_MODE_TEXT       = 'text';
    public const ALERT_MODE_AUDIO_TEXT = 'audio_text';
    public const ALERT_MODE_SILENT     = 'silent';
    public const ALERT_MODES = [
        self::ALERT_MODE_AUDIO,
        self::ALERT_MODE_TEXT,
        self::ALERT_MODE_AUDIO_TEXT,
        self::ALERT_MODE_SILENT,
    ];

    /* What a recipient can answer to an alert */
    public const ACTION_RESPONDING  = 'responding';
    public const ACTION_CANNOT_HELP = 'cannot_help';
    public const ACTION_CALL        = 'call';
    public const ACTIONS = [
        self::ACTION_RESPONDING,
        self::ACTION_CANNOT_HELP,
        self::ACTION_CALL,
    ];

    /* The kinds of number the directory holds */
    public const DIRECTORY_KINDS = ['ambulance', 'hospital', 'police', 'fire', 'security', 'community'];

    /* The badge an administrator gives to a responder they have checked. */
    public const BADGE_VERIFIED_RESPONDER = 'verified_responder';

    /* Responder statuses */
    public const RESPOND_INVITED   = 'invited';
    public const RESPOND_ACCEPTED  = 'accepted';
    public const RESPOND_EN_ROUTE  = 'en_route';
    public const RESPOND_ON_SCENE  = 'on_scene';
    public const RESPOND_STOOD_DOWN = 'stood_down';

    /* ------------------------------------------------------------------ */
    /* Activate SOS                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Activate an emergency SOS event.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function activate(int $userId, array $data): array
    {
        $eventType = self::resolveType((string) ($data['event_type'] ?? ''));
        if ($eventType === null) {
            throw HttpException::validation(['event_type' => 'Pick one of the listed emergency types.']);
        }

        $source = strtolower(trim((string) ($data['source'] ?? self::SOURCE_QUICK)));
        if (!in_array($source, [self::SOURCE_QUICK, self::SOURCE_DETAILED, self::SOURCE_VOICE], true)) {
            $source = self::SOURCE_QUICK;
        }

        // The brake an administrator put on this member. The SOS is the
        // one thing on the platform that is refused for a person, so the
        // reason is given in words.
        $restriction = self::restrictionFor($userId);
        if ($restriction !== null) {
            $why = $restriction['reason'] !== '' ? $restriction['reason'] : 'Please talk to the administration.';
            throw HttpException::forbidden('The emergency service is not available on your account. ' . $why);
        }

        $alertMode = self::resolveAlertMode($data['alert_mode'] ?? null, $userId);
        $isTest = !empty($data['is_test']);
        $testLabel = mb_substr(trim((string) ($data['test_label'] ?? '')), 0, 80);
        $audience = self::audienceIds($data['recipients_audience'] ?? []);

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = self::defaultTitle($eventType);
        }
        if ($isTest) {
            // A test alert says so in every place it appears.
            $title = 'TEST ALERT' . ($testLabel !== '' ? ' - ' . $testLabel : ' - ' . $title);
        }

        $description = trim((string) ($data['description'] ?? ''));
        $latitude  = isset($data['latitude'])  ? (float) $data['latitude']  : null;
        $longitude = isset($data['longitude']) ? (float) $data['longitude'] : null;
        $accuracy  = isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null;

        // Rate limiting: no more than one active emergency per user.
        $active = Db::one(
            'SELECT `id` FROM `emergency_events`
             WHERE `user_id` = ? AND `status` = ? LIMIT 1',
            [$userId, self::STATUS_ACTIVE]
        );
        if ($active !== null) {
            throw HttpException::badRequest('You already have an active emergency event.');
        }

        $now = Db::now();
        // A test alert does not need an hour: it closes itself soon.
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($isTest ? 300 : 3600));

        // The jurisdiction of the person in trouble decides which
        // coordinator layers can be reached later on.
        $jurisdiction = RbacService::userJurisdiction($userId);

        $eventId = Db::insert('emergency_events', [
            'user_id'           => $userId,
            'event_type'        => $eventType,
            'title'             => $title,
            'description'       => $description !== '' ? $description : null,
            'status'            => self::STATUS_ACTIVE,
            'latitude'          => $latitude,
            'longitude'         => $longitude,
            'accuracy_meters'   => $accuracy,
            'address'           => isset($data['address']) && $data['address'] !== '' ? (string) $data['address'] : null,
            'approximate_location' => self::approximateLocation($latitude, $longitude),
            'ward_id'           => $jurisdiction !== null ? (int) $jurisdiction['ward_id'] : null,
            'lga_id'            => $jurisdiction !== null ? (int) $jurisdiction['lga_id'] : null,
            'state_id'          => $jurisdiction !== null ? (int) $jurisdiction['state_id'] : null,
            'escalation_level'  => 0,
            'details_source'    => $source,
            'alert_mode'        => $alertMode,
            'is_test'           => $isTest ? 1 : 0,
            'test_label'        => $testLabel !== '' ? $testLabel : null,
            'recipients_audience' => $audience !== [] ? (string) json_encode($audience) : null,
            'expires_at'        => $expiresAt,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        // The stream row exists from the start so the recipients can be told
        // that the victim is speaking even before the first chunk arrives.
        $streamId = self::startAudioStream($eventId, $userId);
        Db::update('emergency_events', ['audio_stream_id' => $streamId], '`id` = ?', [$eventId]);

        // Record initial location.
        if ($latitude !== null && $longitude !== null) {
            self::recordLocation($eventId, $latitude, $longitude, $accuracy);
        }

        // Layer 0 - the emergency contacts, immediately.
        self::notifyEmergencyContacts($userId, $eventId);

        // The groups the person chose are told in the same breath.
        if ($audience !== []) {
            self::notifyGroups($userId, $eventId, $audience);
        }

        // The responders who are on duty and nearby are called at once:
        // they have asked to be called, and they are the ones who can
        // come in the next minutes.
        self::inviteResponders($eventId, 0);

        Audit::log('emergency.activate', $userId, 'emergency_event', $eventId, [
            'event_type' => $eventType,
            'source'     => $source,
            'latitude'   => $latitude,
            'longitude'  => $longitude,
        ]);

        return self::find($eventId, $userId);
    }

    /* ------------------------------------------------------------------ */
    /* The catalogue of emergency types                                     */
    /* ------------------------------------------------------------------ */

    /**
     * The emergency types the app may offer. The rows live in the database
     * so an administrator can add or retire a type without a code change.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function types(): array
    {
        $rows = Db::all(
            'SELECT `type_key`, `label`, `description`, `priority`, `sort_order`
               FROM `emergency_event_types` WHERE `is_active` = 1 ORDER BY `sort_order` ASC'
        );

        if ($rows === []) {
            return array_map(static function (string $key): array {
                return [
                    'type_key'    => $key,
                    'label'       => self::defaultTitle($key),
                    'description' => '',
                    'priority'    => 50,
                    'sort_order'  => 100,
                ];
            }, self::TYPES);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'type_key'    => (string) $row['type_key'],
                'label'       => (string) $row['label'],
                'description' => (string) ($row['description'] ?? ''),
                'priority'    => (int) ($row['priority'] ?? 50),
                'sort_order'  => (int) ($row['sort_order'] ?? 100),
            ];
        }
        return $out;
    }

    /**
     * Check a type against the catalogue.
     */
    public static function resolveType(string $key): ?string
    {
        $key = strtolower(trim($key));
        if ($key === '') {
            return null;
        }
        foreach (self::types() as $type) {
            if ($type['type_key'] === $key) {
                return $key;
            }
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Details after the fact                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Add or change the details of an active emergency.
     *
     * Somebody who could not type when the SOS went out can add the
     * details a minute later - or dictate them, which the client sends as
     * the description with the source "voice".
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addDetails(int $eventId, int $userId, array $data): array
    {
        $event = Db::one('SELECT `user_id`, `status`, `event_type`, `title`, `description` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }
        if ((int) ($event['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the person in trouble can add details.');
        }
        if ((string) ($event['status'] ?? '') !== self::STATUS_ACTIVE) {
            throw HttpException::badRequest('This emergency is no longer active.');
        }

        $update = ['updated_at' => Db::now(), 'details_added_at' => Db::now()];

        $source = strtolower(trim((string) ($data['source'] ?? 'text')));
        $update['details_source'] = in_array($source, ['text', 'voice'], true) ? $source : 'text';

        if (isset($data['event_type']) && $data['event_type'] !== null && $data['event_type'] !== '') {
            $type = self::resolveType((string) $data['event_type']);
            if ($type === null) {
                throw HttpException::validation(['event_type' => 'Pick one of the listed emergency types.']);
            }
            $update['event_type'] = $type;
            $update['title'] = self::defaultTitle($type);
        }

        if (isset($data['title']) && trim((string) $data['title']) !== '') {
            $update['title'] = trim((string) $data['title']);
        }

        if (array_key_exists('description', $data)) {
            $description = trim((string) $data['description']);
            $update['description'] = $description !== '' ? $description : null;
        }

        if (array_key_exists('address', $data)) {
            $address = trim((string) $data['address']);
            $update['address'] = $address !== '' ? $address : null;
        }

        if (isset($data['latitude']) && isset($data['longitude'])
            && $data['latitude'] !== null && $data['longitude'] !== null) {
            $latitude = (float) $data['latitude'];
            $longitude = (float) $data['longitude'];
            $update['latitude'] = $latitude;
            $update['longitude'] = $longitude;
            $update['approximate_location'] = self::approximateLocation($latitude, $longitude);
            self::recordLocation(
                $eventId,
                $latitude,
                $longitude,
                isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null
            );
        }

        Db::update('emergency_events', $update, '`id` = ?', [$eventId]);

        Audit::log('emergency.details', $userId, 'emergency_event', $eventId, [
            'source' => $update['details_source'],
        ]);

        return self::find($eventId, $userId) ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* The live voice of the person in trouble                              */
    /* ------------------------------------------------------------------ */

    /**
     * Mark the voice of the person in trouble as running.
     */
    public static function startVoice(int $eventId, int $userId): array
    {
        self::assertOwner($eventId, $userId);

        $event = Db::one('SELECT `audio_stream_id` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        $streamId = (int) ($event['audio_stream_id'] ?? 0);

        if ($streamId <= 0) {
            $streamId = self::startAudioStream($eventId, $userId);
            Db::update('emergency_events', ['audio_stream_id' => $streamId], '`id` = ?', [$eventId]);
        } else {
            Db::update('emergency_audio_streams', [
                'is_active'  => 1,
                'ended_at'   => null,
                'started_at' => Db::now(),
            ], '`id` = ?', [$streamId]);
        }

        Db::update('emergency_events', [
            'voice_streaming'  => 1,
            'voice_started_at' => Db::now(),
            'voice_stopped_at' => null,
            'updated_at'       => Db::now(),
        ], '`id` = ?', [$eventId]);

        return self::voiceState($eventId, $userId);
    }

    /**
     * Store one chunk of the live voice. The chunk is an ordinary media
     * upload - the server never decodes it, it only hands the newest chunk
     * to whoever is listening.
     */
    public static function addVoiceChunk(int $eventId, int $userId, int $mediaId, int $durationSeconds = 0): array
    {
        self::assertOwner($eventId, $userId);

        $event = Db::one('SELECT `audio_stream_id` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        $streamId = (int) ($event['audio_stream_id'] ?? 0);
        if ($streamId <= 0) {
            $streamId = self::startAudioStream($eventId, $userId);
            Db::update('emergency_events', ['audio_stream_id' => $streamId], '`id` = ?', [$eventId]);
        }

        $sequence = (int) (Db::val('SELECT COALESCE(MAX(`sequence`), 0) FROM `emergency_audio_streams` WHERE `event_id` = ?', [$eventId], 0) ?? 0) + 1;

        Db::update('emergency_audio_streams', ['is_latest' => 0], '`event_id` = ?', [$eventId]);

        Db::insert('emergency_audio_streams', [
            'event_id'         => $eventId,
            'media_id'         => $mediaId > 0 ? $mediaId : null,
            'sequence'         => $sequence,
            'is_latest'        => 1,
            'mime_type'        => 'audio/webm',
            'duration_seconds' => $durationSeconds > 0 ? $durationSeconds : 0,
            'is_active'        => 1,
            'started_at'       => Db::now(),
            'created_at'       => Db::now(),
        ]);

        Db::update('emergency_events', [
            'voice_streaming'  => 1,
            'voice_started_at' => Db::now(),
            'updated_at'       => Db::now(),
        ], '`id` = ?', [$eventId]);

        return self::voiceState($eventId, $userId);
    }

    /**
     * Stop the live voice. The chunks stay available so the responders can
     * listen to what was said.
     */
    public static function stopVoice(int $eventId, int $userId): array
    {
        self::assertOwner($eventId, $userId);

        Db::update('emergency_events', [
            'voice_streaming'  => 0,
            'voice_stopped_at' => Db::now(),
            'updated_at'       => Db::now(),
        ], '`id` = ?', [$eventId]);

        Db::update('emergency_audio_streams', [
            'is_active' => 0,
            'ended_at'  => Db::now(),
        ], '`event_id` = ?', [$eventId]);

        return self::voiceState($eventId, $userId);
    }

    /**
     * The state of the live voice, including the newest chunk.
     *
     * @return array<string,mixed>
     */
    public static function voiceState(int $eventId, int $viewerId): array
    {
        $event = Db::one(
            'SELECT `voice_streaming`, `voice_started_at`, `voice_stopped_at` FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $chunk = Db::one(
            'SELECT `id`, `media_id`, `sequence`, `duration_seconds`, `created_at`
               FROM `emergency_audio_streams`
              WHERE `event_id` = ? AND `media_id` IS NOT NULL
              ORDER BY `sequence` DESC LIMIT 1',
            [$eventId]
        );

        return [
            'event_id'        => $eventId,
            'streaming'       => (int) ($event['voice_streaming'] ?? 0) === 1,
            'started_at'      => $event['voice_started_at'] ?? null,
            'stopped_at'      => $event['voice_stopped_at'] ?? null,
            'chunk_count'     => (int) (Db::val('SELECT COUNT(*) FROM `emergency_audio_streams` WHERE `event_id` = ? AND `media_id` IS NOT NULL', [$eventId], 0) ?? 0),
            'latest'          => $chunk === null ? null : [
                'id'                => (int) $chunk['id'],
                'media_id'          => (int) $chunk['media_id'],
                'sequence'          => (int) $chunk['sequence'],
                'duration_seconds'  => (int) $chunk['duration_seconds'],
                'created_at'        => (string) $chunk['created_at'],
            ],
        ];
    }

    /**
     * Record a location update for an active emergency.
     */
    public static function recordLocation(int $eventId, float $latitude, float $longitude, ?int $accuracy = null): void
    {
        $event = Db::one('SELECT `user_id`, `status` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null || (string) ($event['status'] ?? '') !== self::STATUS_ACTIVE) {
            return;
        }

        Db::insert('emergency_location_history', [
            'event_id'         => $eventId,
            'latitude'         => $latitude,
            'longitude'        => $longitude,
            'accuracy_meters'  => $accuracy,
            'recorded_at'      => Db::now(),
        ]);

        Db::update('emergency_events', [
            'latitude'  => $latitude,
            'longitude' => $longitude,
            'updated_at'=> Db::now(),
        ], '`id` = ?', [$eventId]);
    }

    /* ------------------------------------------------------------------ */
    /* Acknowledge                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Acknowledge an emergency event (stops escalation).
     */
    public static function acknowledge(int $eventId, int $userId, string $ackType, string $note = ''): array
    {
        $event = Db::one('SELECT * FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }
        if ((string) ($event['status'] ?? '') !== self::STATUS_ACTIVE) {
            throw HttpException::badRequest('This emergency is no longer active.');
        }

        $already = Db::exists('emergency_acknowledgements', '`event_id` = ? AND `user_id` = ? AND `ack_type` = ?',
            [$eventId, $userId, $ackType]);
        if (!$already) {
            Db::insert('emergency_acknowledgements', [
                'event_id'        => $eventId,
                'user_id'         => $userId,
                'ack_type'        => $ackType,
                'acknowledged_at' => Db::now(),
                'response_note'   => $note !== '' ? $note : null,
                'created_at'      => Db::now(),
            ]);
        }

        Db::update('emergency_events', [
            'status'             => self::STATUS_ACKNOWLEDGED,
            'acknowledged_by'    => $userId,
            'acknowledged_at'    => Db::now(),
            'acknowledge_method' => $ackType,
            'updated_at'         => Db::now(),
        ], '`id` = ?', [$eventId]);

        Audit::log('emergency.acknowledge', $userId, 'emergency_event', $eventId, [
            'ack_type' => $ackType,
        ]);

        return ['acknowledged' => true, 'event_id' => $eventId, 'ack_type' => $ackType];
    }

    /**
     * Cancel an emergency (owner only).
     */
    public static function cancel(int $eventId, int $userId): array
    {
        $event = Db::one('SELECT `user_id`, `status` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }
        if ((int) ($event['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the event owner can cancel.');
        }

        Db::update('emergency_events', [
            'status'      => self::STATUS_CANCELLED,
            'cancelled_at'=> Db::now(),
            'cancelled_by'=> $userId,
            'updated_at'  => Db::now(),
        ], '`id` = ?', [$eventId]);

        Audit::log('emergency.cancel', $userId, 'emergency_event', $eventId);

        return ['cancelled' => true, 'event_id' => $eventId];
    }

    /* ------------------------------------------------------------------ */
    /* Escalation engine                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Run the escalation check for an event. Called by the cron/worker.
     *
     * Returns the new escalation level, or null when no escalation is needed.
     */
    public static function checkEscalation(int $eventId): ?int
    {
        $event = Db::one('SELECT * FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            return null;
        }
        if ((string) ($event['status'] ?? '') !== self::STATUS_ACTIVE) {
            return null;
        }

        // A test alert never climbs the ladder: it must not wake the
        // neighbourhood to find out that the button works.
        if ((int) ($event['is_test'] ?? 0) === 1) {
            return null;
        }

        $created = strtotime((string) ($event['created_at'] ?? ''));
        if ($created === false) {
            return null;
        }

        $elapsed = time() - $created;
        $currentLevel = (int) ($event['escalation_level'] ?? 0);
        $userId = (int) ($event['user_id'] ?? 0);

        $newLevel = $currentLevel;
        foreach (self::ladderFor($userId) as $step => $info) {
            if ($elapsed >= (int) $info[0] && $currentLevel < (int) $step) {
                $newLevel = (int) $step;
            }
        }

        if ($newLevel === $currentLevel) {
            return null;
        }

        self::executeEscalation($eventId, $event, $newLevel);

        Db::update('emergency_events', ['escalation_level' => $newLevel, 'updated_at' => Db::now()], '`id` = ?', [$eventId]);

        Audit::log('emergency.escalate', $userId, 'emergency_event', $eventId, [
            'level' => $newLevel,
        ]);

        return $newLevel;
    }

    private static function executeEscalation(int $eventId, array $event, int $level): void
    {
        $userId = (int) ($event['user_id'] ?? 0);
        $actions = [];
        $notified = [];

        $ladder = self::LADDER[$level] ?? null;
        $layer = $ladder !== null ? (string) $ladder[1] : self::LAYER_COMMUNITY;

        switch ($layer) {
            case self::LAYER_FRIENDS:
                // The contacts were told already - remind them - and the
                // friends are told next.
                self::notifyEmergencyContacts($userId, $eventId, true, $level);
                $actions[] = 'repeated_contact_alerts';
                $actions[] = 'notify_friends';
                $notified = array_merge($notified, self::notifyFriends($eventId, $userId, $level));
                break;

            case self::LAYER_COMMUNITY:
                $actions[] = 'notify_community_coordinators';
                $notified = array_merge($notified, self::notifyCoordinators($eventId, $userId, self::LAYER_COMMUNITY, $level));
                // The search widens: three kilometres now.
                $actions[] = 'nearby_responders';
                $notified = array_merge($notified, self::inviteResponders($eventId, 1)['invited'] ?? []);
                break;

            case self::LAYER_LGA:
                $actions[] = 'notify_lga_coordinators';
                $notified = array_merge($notified, self::notifyCoordinators($eventId, $userId, self::LAYER_LGA, $level));
                // And wider still: five kilometres.
                $actions[] = 'nearby_responders_wider';
                $notified = array_merge($notified, self::inviteResponders($eventId, 2)['invited'] ?? []);
                break;

            case self::LAYER_STATE:
                $actions[] = 'notify_state_coordinators';
                $notified = array_merge($notified, self::notifyCoordinators($eventId, $userId, self::LAYER_STATE, $level));
                // The alert also becomes visible in the feed and reaches the
                // verified volunteers around the place.
                $actions[] = 'create_emergency_feed_post';
                self::createEmergencyFeedPost($eventId, $userId);
                $actions[] = 'ward_wide_alert';
                self::notifyWardWide($eventId, $userId, $level);
                $actions[] = 'proximity_rescue_network';
                $notified = array_merge($notified, self::notifyNearbyVolunteers($eventId, $userId, $level));
                break;
        }

        Db::insert('emergency_escalations', [
            'event_id'         => $eventId,
            'escalation_level' => $level,
            'triggered_at'     => Db::now(),
            'trigger_reason'   => 'no_acknowledgement',
            'actions_taken'    => json_encode($actions, JSON_UNESCAPED_SLASHES),
            'notified_user_ids'=> json_encode(array_values(array_unique($notified)), JSON_UNESCAPED_SLASHES),
            'created_at'       => Db::now(),
        ]);
    }

    /**
     * The ladder with the delays of this installation. An administrator can
     * change them in the settings registry - a community that needs a
     * faster escalation can have one.
     *
     * @return array<int,array{0:int,1:string,2:string}>
     */
    public static function ladderFor(int $userId): array
    {
        $steps = [];
        foreach (self::LADDER as $step => $info) {
            $seconds = Settings::settingInt(
                'emergency.escalation_level_' . $step,
                $userId,
                (int) $info[0]
            );
            if ($seconds < 1) {
                $seconds = (int) $info[0];
            }
            $steps[$step] = [$seconds, (string) $info[1], (string) $info[2]];
        }
        return $steps;
    }

    /**
     * The ladder as the app shows it: which layer has been alerted and
     * which one comes next.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function ladderState(int $eventId): array
    {
        $event = Db::one('SELECT `escalation_level`, `created_at` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            return [];
        }

        $level = (int) ($event['escalation_level'] ?? 0);
        $created = strtotime((string) ($event['created_at'] ?? ''));
        $elapsed = $created === false ? 0 : time() - $created;

        $states = [[
            'level'    => 0,
            'layer'    => self::LAYER_CONTACTS,
            'label'    => 'Emergency contacts',
            'detail'   => 'The people you chose are notified the moment you raise the SOS.',
            'alerted'  => true,
            'next_in'  => null,
        ]];

        foreach (self::ladderFor((int) ($event['user_id'] ?? 0)) as $step => $info) {
            $seconds = (int) $info[0];
            $states[] = [
                'level'   => (int) $step,
                'layer'   => (string) $info[1],
                'label'   => (string) $info[2],
                'detail'  => self::layerDetail((string) $info[1]),
                'alerted' => $level >= (int) $step,
                'next_in' => $level >= (int) $step ? null : max(0, $seconds - $elapsed),
            ];
        }

        return $states;
    }

    private static function layerDetail(string $layer): string
    {
        return match ($layer) {
            self::LAYER_FRIENDS   => 'Your friends are asked to come to you.',
            self::LAYER_COMMUNITY => 'The coordinators of your community are alerted.',
            self::LAYER_LGA       => 'The coordinators of your local government area are alerted.',
            self::LAYER_STATE     => 'The coordinators of your state are alerted.',
            default               => '',
        };
    }

    /* ------------------------------------------------------------------ */
    /* Responder system                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Invite verified volunteers to respond to an emergency.
     */
    public static function inviteResponders(int $eventId, int $level = 0): array
    {
        $event = Db::one('SELECT * FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $latitude  = $event['latitude']  !== null ? (float) $event['latitude']  : null;
        $longitude = $event['longitude'] !== null ? (float) $event['longitude'] : null;

        // A test alert never calls the neighbourhood: the button is
        // being tried, not a person.
        if ((int) ($event['is_test'] ?? 0) === 1) {
            return ['invited' => [], 'radius_km' => 0, 'reason' => 'A test alert does not call the responders.'];
        }

        $radiusKm = self::responderRadius((int) ($event['user_id'] ?? 0), $level);
        $volunteers = [];
        if ($latitude !== null && $longitude !== null) {
            // The responders who are really nearby: the box first, the
            // circle second.
            $volunteers = self::nearbyVolunteers($latitude, $longitude, $radiusKm, 50);
        } else {
            // Without a place there is no nearby: the responders who are
            // on duty are told instead.
            $volunteers = self::volunteersWithoutPlace(50);
        }

        $invited = [];
        foreach ($volunteers as $v) {
            $already = Db::exists('emergency_responders', '`event_id` = ? AND `user_id` = ?', [$eventId, (int) $v['user_id']]);
            if ($already) {
                continue;
            }

            $distance = $v['distance_meters'] ?? null;

            Db::insert('emergency_responders', [
                'event_id'      => $eventId,
                'user_id'       => (int) $v['user_id'],
                'volunteer_type'=> (string) ($v['volunteer_type'] ?? 'community'),
                'status'        => self::RESPOND_INVITED,
                'distance_meters'=> $distance !== null ? (int) $distance : null,
                'direction'     => $v['direction'] ?? null,
                'notified_at'   => Db::now(),
                'created_at'    => Db::now(),
                'updated_at'    => Db::now(),
            ]);

            NotificationService::notifyOne(
                (int) $v['user_id'],
                NotificationService::TYPE_EMERGENCY,
                'Emergency responder needed',
                (string) ($event['title'] ?? 'Emergency'),
                ['event_id' => $eventId, 'type' => 'emergency_response']
            );
            self::pushToBrowser(
                (int) $v['user_id'],
                'Emergency responder needed',
                (string) ($event['title'] ?? 'Emergency'),
                ['event_id' => $eventId, 'type' => 'emergency_response']
            );
            self::recordDelivery([
                'event_id' => $eventId,
                'escalation_level' => $level,
                'layer' => self::LAYER_VOLUNTEERS,
                'channel' => 'in_app',
                'recipient_user_id' => (int) $v['user_id'],
                'recipient_label' => 'Volunteer responder',
                'status' => 'sent',
                'detail' => 'Volunteer invited.',
            ]);

            $invited[] = (int) $v['user_id'];
        }

        return ['invited' => $invited];
    }

    /**
     * A responder accepts an emergency invitation.
     */
    public static function acceptResponse(int $eventId, int $responderId): array
    {
        $responder = Db::one(
            'SELECT * FROM `emergency_responders` WHERE `id` = ? AND `user_id` = ? LIMIT 1',
            [$eventId, $responderId]
        );
        if ($responder === null) {
            throw HttpException::notFound('Responder invitation not found.');
        }
        if ((string) ($responder['status'] ?? '') !== self::RESPOND_INVITED) {
            throw HttpException::badRequest('This invitation is no longer open.');
        }

        Db::update('emergency_responders', [
            'status'       => self::RESPOND_ACCEPTED,
            'accepted_at'  => Db::now(),
            'updated_at'   => Db::now(),
        ], '`id` = ?', [(int) ($responder['id'] ?? 0)]);

        // Acknowledge the event via this responder.
        self::acknowledge($eventId, $responderId, 'responder', 'Responder accepted the emergency.');

        // Update volunteer stats.
        $vol = Db::one('SELECT `total_responses` FROM `emergency_volunteers` WHERE `user_id` = ? LIMIT 1', [$responderId]);
        if ($vol !== null) {
            Db::update('emergency_volunteers', [
                'total_responses' => (int) ($vol['total_responses'] ?? 0) + 1,
                'updated_at'      => Db::now(),
            ], '`user_id` = ?', [$responderId]);
        }

        return ['accepted' => true, 'event_id' => $eventId];
    }

    /* ------------------------------------------------------------------ */
    /* Queries                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Was this person told about this emergency?
     *
     * The people who received the alert are the ones who answer it, so
     * the delivery log is the list of the recipients.
     */
    public static function wasNotified(int $eventId, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return Db::exists(
            'emergency_deliveries',
            'event_id = ? AND recipient_user_id = ?',
            [$eventId, $userId]
        );
    }

    /**
     * Find an emergency event by ID (with visibility check).
     */
    public static function find(int $eventId, int $viewerId): ?array
    {
        $event = Db::one(
            'SELECT ee.*, u.`username` AS `owner_username`,
                    p.`display_name` AS `owner_name`
             FROM `emergency_events` ee
             JOIN `users` u ON u.`id` = ee.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = ee.`user_id`
             WHERE ee.`id` = ? LIMIT 1',
            [$eventId]
        );
        if ($event === null) {
            return null;
        }

        $isOwner = (int) ($event['user_id'] ?? 0) === $viewerId;

        // The phone of the person in trouble is for the people who may
        // call them: the ones who were told, the responders and the
        // coordinators. It is not part of the public view.
        $ownerPhone = null;
        if (!$isOwner) {
            $mayCall = Db::exists('emergency_responders', '`event_id` = ? AND `user_id` = ?', [$eventId, $viewerId])
                || self::wasNotified($eventId, $viewerId)
                || RbacService::hasRole($viewerId, 'community_coordinator')
                || RbacService::hasRole($viewerId, 'lga_coordinator')
                || RbacService::hasRole($viewerId, 'state_coordinator')
                || RbacService::hasRole($viewerId, 'admin');
            if ($mayCall) {
                $ownerPhone = (string) (Db::val('SELECT `phone` FROM `users` WHERE `id` = ?', [(int) $event['user_id']]) ?? '');
            }
        }

        if (!$isOwner) {
            // Public viewers: only acknowledged/resolved events, approximate location.
            $status = (string) ($event['status'] ?? '');
            if (!in_array($status, [self::STATUS_ACKNOWLEDGED, self::STATUS_RESOLVED], true)) {
                // Only responders/coordinators can see active events.
                $isResponder = Db::exists('emergency_responders', '`event_id` = ? AND `user_id` = ?', [$eventId, $viewerId]);
                // Somebody who was told about this emergency may answer it.
                // Without this the person who received the alert could not
                // say that they are coming - which is the whole point of
                // the three answers.
                $isRecipient = self::wasNotified($eventId, $viewerId);
                $isCoordinator = RbacService::hasRole($viewerId, 'community_coordinator')
                    || RbacService::hasRole($viewerId, 'lga_coordinator')
                    || RbacService::hasRole($viewerId, 'state_coordinator')
                    || RbacService::hasRole($viewerId, 'admin');
                if (!$isResponder && !$isCoordinator && !$isRecipient) {
                    return null;
                }
            }
            // Hide exact address from non-owners.
            $event['address'] = null;
            $event['approximate_location'] = $event['approximate_location'] ?? null;
        }

        return [
            'id'                   => (int) ($event['id'] ?? 0),
            'user_id'              => (int) ($event['user_id'] ?? 0),
            'owner_username'       => $event['owner_username'] ?? null,
            'owner_name'           => $event['owner_name'] ?? null,
            'event_type'           => (string) ($event['event_type'] ?? ''),
            'title'                => (string) ($event['title'] ?? ''),
            'description'          => $event['description'] ?? null,
            'status'               => (string) ($event['status'] ?? ''),
            'latitude'             => $isOwner ? $event['latitude'] : null,
            'longitude'            => $isOwner ? $event['longitude'] : null,
            'approximate_location' => $event['approximate_location'] ?? null,
            'ward_id'              => $event['ward_id'] !== null ? (int) $event['ward_id'] : null,
            'lga_id'               => $event['lga_id'] !== null ? (int) $event['lga_id'] : null,
            'state_id'             => $event['state_id'] !== null ? (int) $event['state_id'] : null,
            'escalation_level'     => (int) ($event['escalation_level'] ?? 0),
            'acknowledged_by'      => $event['acknowledged_by'] !== null ? (int) $event['acknowledged_by'] : null,
            'acknowledged_at'      => $event['acknowledged_at'] ?? null,
            'acknowledge_method'   => $event['acknowledge_method'] ?? null,
            'audio_stream_id'      => $event['audio_stream_id'] !== null ? (int) $event['audio_stream_id'] : null,
            'voice_streaming'      => (int) ($event['voice_streaming'] ?? 0) === 1,
            'voice_started_at'     => $event['voice_started_at'] ?? null,
            'voice_stopped_at'     => $event['voice_stopped_at'] ?? null,
            'details_added_at'     => $event['details_added_at'] ?? null,
            'details_source'       => $event['details_source'] ?? null,
            'alert_mode'           => (string) ($event['alert_mode'] ?? self::ALERT_MODE_AUDIO_TEXT),
            'is_test'              => (int) ($event['is_test'] ?? 0) === 1,
            'test_label'           => $event['test_label'] ?? null,
            'conversation_id'      => $event['conversation_id'] !== null ? (int) $event['conversation_id'] : null,
            'outcome_note'         => $event['outcome_note'] ?? null,
            'follow_up_sent_at'    => $event['follow_up_sent_at'] ?? null,
            'reported_false_alarm_at' => $event['reported_false_alarm_at'] ?? null,
            'responders'           => self::respondersOf($eventId),
            'expires_at'           => $event['expires_at'] ?? null,
            'created_at'           => (string) ($event['created_at'] ?? ''),
            'updated_at'           => (string) ($event['updated_at'] ?? ''),
            'owner_phone'          => $ownerPhone,
            'is_owner'             => $isOwner,
        ];
    }

    /**
     * List active emergencies visible to a viewer (for coordinator dashboard).
     */
    public static function listActive(int $viewerId, int $limit, int $offset): array
    {
        $isCoordinator = RbacService::hasRole($viewerId, 'community_coordinator')
            || RbacService::hasRole($viewerId, 'lga_coordinator')
            || RbacService::hasRole($viewerId, 'state_coordinator')
            || RbacService::hasRole($viewerId, 'admin');

        $jurisdiction = RbacService::userJurisdiction($viewerId);

        $where = ['ee.`status` = ?'];
        $params = [self::STATUS_ACTIVE];

        if ($isCoordinator && $jurisdiction !== null) {
            $where[] = '(ee.`ward_id` = ? OR ee.`lga_id` = ? OR ee.`state_id` = ?)';
            $params = array_merge($params, [
                (int) $jurisdiction['ward_id'],
                (int) $jurisdiction['lga_id'],
                (int) $jurisdiction['state_id'],
            ]);
        }

        $sql = 'SELECT ee.*, u.`username` AS `owner_username`
                 FROM `emergency_events` ee
                 JOIN `users` u ON u.`id` = ee.`user_id`
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY ee.`escalation_level` DESC, ee.`created_at` DESC
                 LIMIT ? OFFSET ?';

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all($sql, $params);
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shapePublic($row, $viewerId);
        }

        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * Get emergencies owned by a user.
     */
    public static function listForUser(int $userId, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT * FROM `emergency_events`
             WHERE `user_id` = ?
             ORDER BY `created_at` DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shapePublic($row, $userId);
        }
        return ['items' => $items, 'total' => count($items)];
    }

    /* ------------------------------------------------------------------ */
    /* A request for specific items - not an emergency                      */
    /* ------------------------------------------------------------------ */

    /**
     * Create a request for specific items.
     *
     * This is the calm path of the emergency service: somebody who needs
     * blood, medicine, food or a lift. It is NOT an SOS, so it does not
     * wake anybody up at night - but it must be well described, otherwise
     * nobody can act on it. The server therefore insists on:
     *
     *   - a category,
     *   - at least one item with a quantity,
     *   - a description of at least REQUEST_MIN_DETAILS characters,
     *   - a place (coordinates or an address),
     *   - a phone number somebody can call back.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createRequest(int $userId, array $data): array
    {
        $category = strtolower(trim((string) ($data['category'] ?? '')));
        if (!in_array($category, self::REQUEST_CATEGORIES, true)) {
            throw HttpException::validation([
                'category' => 'Pick what you need: ' . implode(', ', self::REQUEST_CATEGORIES) . '.',
            ]);
        }

        $title = trim((string) ($data['title'] ?? ''));
        if (mb_strlen($title) < 5) {
            throw HttpException::validation(['title' => 'Give the request a short title (at least 5 characters).']);
        }

        $details = trim((string) ($data['details'] ?? ''));
        if (mb_strlen($details) < self::REQUEST_MIN_DETAILS) {
            throw HttpException::validation([
                'details' => 'This is not an emergency, so the request must be described in detail - at least '
                    . self::REQUEST_MIN_DETAILS . ' characters. Say who needs it, what happened and where you are.',
            ]);
        }

        $rawItems = $data['items'] ?? [];
        if (!is_array($rawItems)) {
            $rawItems = [];
        }
        $items = [];
        foreach ($rawItems as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $quantity = (int) ($raw['quantity'] ?? 1);
            if ($quantity < 1) {
                $quantity = 1;
            }
            if ($quantity > 100000) {
                throw HttpException::validation(['items' => 'A quantity of more than 100000 does not make sense.']);
            }
            $items[] = [
                'name'     => mb_substr($name, 0, 120),
                'quantity' => $quantity,
                'unit'     => trim((string) ($raw['unit'] ?? '')) !== '' ? mb_substr(trim((string) $raw['unit']), 0, 32) : null,
                'notes'    => trim((string) ($raw['notes'] ?? '')) !== '' ? mb_substr(trim((string) $raw['notes']), 0, 255) : null,
            ];
        }

        if (count($items) < self::REQUEST_MIN_ITEMS) {
            throw HttpException::validation([
                'items' => 'List at least one item you need, with the quantity (for example "2 units of blood type O+").',
            ]);
        }

        $latitude  = isset($data['latitude'])  && $data['latitude']  !== null ? (float) $data['latitude']  : null;
        $longitude = isset($data['longitude']) && $data['longitude'] !== null ? (float) $data['longitude'] : null;
        $address = trim((string) ($data['address'] ?? ''));
        if (($latitude === null || $longitude === null) && $address === '') {
            throw HttpException::validation([
                'address' => 'Say where you are - a map position or at least the address.',
            ]);
        }

        $phone = trim((string) ($data['contact_phone'] ?? ''));
        if ($phone === '') {
            $profile = Db::one('SELECT `phone` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
            $phone = (string) ($profile['phone'] ?? '');
        }
        if ($phone === '') {
            throw HttpException::validation([
                'contact_phone' => 'Leave a phone number so the person who helps you can call you back.',
            ]);
        }

        $urgency = strtolower(trim((string) ($data['urgency'] ?? 'normal')));
        if (!in_array($urgency, ['low', 'normal', 'high'], true)) {
            $urgency = 'normal';
        }

        $neededBy = trim((string) ($data['needed_by'] ?? ''));

        // Who may see the request: the contacts, chosen groups or the
        // community feed; and whether the name of the person stays out of
        // it.
        $audience = strtolower(trim((string) ($data['audience'] ?? 'contacts')));
        if (!in_array($audience, ['contacts', 'groups', 'community'], true)) {
            $audience = 'contacts';
        }
        $visibility = strtolower(trim((string) ($data['visibility'] ?? 'private')));
        if (!in_array($visibility, ['private', 'public'], true)) {
            $visibility = 'private';
        }
        $isAnonymous = $visibility === 'public' && !empty($data['is_anonymous']);
        $mediaId = isset($data['media_id']) && (int) $data['media_id'] > 0 ? (int) $data['media_id'] : null;

        $now = Db::now();

        $summary = implode(', ', array_map(static function (array $item): string {
            return $item['quantity'] . ' ' . ($item['unit'] ?? 'x') . ' ' . $item['name'];
        }, $items));

        $requestId = Db::insert('emergency_requests', [
            'user_id'           => $userId,
            'category'          => $category,
            'title'             => mb_substr($title, 0, 160),
            'details'           => $details,
            'urgency'           => $urgency,
            'quantity_summary'  => mb_substr($summary, 0, 255),
            'latitude'          => $latitude,
            'longitude'         => $longitude,
            'address'           => $address !== '' ? $address : null,
            'contact_phone'     => $phone,
            'needed_by'         => $neededBy !== '' ? $neededBy : null,
            'status'            => 'open',
            'notified_contacts' => 0,
            'visibility'        => $visibility,
            'audience'          => $audience,
            'is_anonymous'      => $isAnonymous ? 1 : 0,
            'media_id'          => $mediaId,
            'is_approved'       => 1,
            'contributed_units' => 0,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        foreach ($items as $item) {
            Db::insert('emergency_request_items', [
                'request_id' => $requestId,
                'name'       => $item['name'],
                'quantity'   => $item['quantity'],
                'unit'       => $item['unit'],
                'notes'      => $item['notes'],
                'created_at' => $now,
            ]);
        }

        // A request reaches the coordinators of the area. It never wakes the
        // emergency contacts unless the person explicitly asks for it.
        $notifiedContacts = !empty($data['notify_contacts']);
        if ($notifiedContacts) {
            self::notifyRequestContacts($userId, $requestId, $title, $category);
        }
        self::notifyRequestCoordinators($userId, $requestId, $title, $category, $urgency);

        // The community audience puts the request in the feed, where
        // anybody may answer it.
        if ($audience === 'community') {
            self::publishRequestToFeed($userId, $requestId, $title, $details, $summary, $urgency, $isAnonymous, $mediaId);
        }

        Audit::log('emergency.request', $userId, 'emergency_request', $requestId, [
            'category' => $category,
            'urgency'  => $urgency,
            'items'    => count($items),
        ]);

        return self::findRequest($requestId, $userId) ?? [];
    }

    /**
     * The requests of the signed-in user.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listRequests(int $userId, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT r.*, p.`display_name` AS `owner_name`, u.`username` AS `owner_username`,
                    m.`kind` AS `media_kind`
               FROM `emergency_requests` r
               JOIN `users` u ON u.`id` = r.`user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = r.`user_id`
               LEFT JOIN `media` m ON m.`id` = r.`media_id`
              WHERE r.`user_id` = ?
              ORDER BY r.`created_at` DESC
              LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shapeRequest($row, $userId);
        }
        return $out;
    }

    /**
     * The open requests of the area of the signed-in user - the list a
     * helper sees.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listNearbyRequests(int $userId, int $limit, int $offset): array
    {
        $jurisdiction = RbacService::userJurisdiction($userId);

        $where = ['r.`status` = ?', 'r.`user_id` <> ?'];
        $params = ['open', $userId];

        if ($jurisdiction !== null) {
            $where[] = '(r.`lga_id` IS NULL OR r.`lga_id` = ? OR r.`ward_id` IS NULL OR r.`ward_id` = ?)';
            $params[] = (int) $jurisdiction['lga_id'];
            $params[] = (int) $jurisdiction['ward_id'];
        }

        $rows = Db::all(
            'SELECT r.*, p.`display_name` AS `owner_name`, u.`username` AS `owner_username`,
                    m.`kind` AS `media_kind`
               FROM `emergency_requests` r
               JOIN `users` u ON u.`id` = r.`user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = r.`user_id`
               LEFT JOIN `media` m ON m.`id` = r.`media_id`
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY CASE r.`urgency` WHEN \'high\' THEN 0 WHEN \'normal\' THEN 1 ELSE 2 END,
                       r.`created_at` DESC
              LIMIT ? OFFSET ?',
            array_merge($params, [$limit, $offset])
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shapeRequest($row, $userId);
        }
        return $out;
    }

    /**
     * One request with its items.
     *
     * @return array<string,mixed>|null
     */
    public static function findRequest(int $requestId, int $viewerId): ?array
    {
        $row = Db::one(
            'SELECT r.*, p.`display_name` AS `owner_name`, u.`username` AS `owner_username`,
                    m.`kind` AS `media_kind`
               FROM `emergency_requests` r
               JOIN `users` u ON u.`id` = r.`user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = r.`user_id`
               LEFT JOIN `media` m ON m.`id` = r.`media_id`
              WHERE r.`id` = ? LIMIT 1',
            [$requestId]
        );
        if ($row === null) {
            return null;
        }

        $isOwner = (int) ($row['user_id'] ?? 0) === $viewerId;
        if (!$isOwner) {
            // A helper sees the request but not the exact coordinates of
            // somebody who did not ask to be helped.
            $row['latitude'] = null;
            $row['longitude'] = null;
            $row['contact_phone'] = null;
        }

        $out = self::shapeRequest($row, $viewerId);
        $out['items'] = Db::all(
            'SELECT `id`, `name`, `quantity`, `unit`, `notes` FROM `emergency_request_items` WHERE `request_id` = ? ORDER BY `id` ASC',
            [$requestId]
        );
        return $out;
    }

    /**
     * Answer a request: accept it, fulfil it or decline it.
     *
     * @return array<string,mixed>
     */
    public static function respondToRequest(int $requestId, int $userId, string $action, string $note = ''): array
    {
        $row = Db::one('SELECT `user_id`, `status` FROM `emergency_requests` WHERE `id` = ? LIMIT 1', [$requestId]);
        if ($row === null) {
            throw HttpException::notFound('That request does not exist.');
        }

        $status = match ($action) {
            'accept'   => 'accepted',
            'fulfil'   => 'fulfilled',
            'decline'  => 'declined',
            'cancel'   => 'cancelled',
            default    => throw HttpException::validation(['action' => 'Choose accept, fulfil, decline or cancel.']),
        };

        if ($status === 'cancelled' && (int) ($row['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the person who made the request can cancel it.');
        }
        if ($status !== 'cancelled' && (int) ($row['user_id'] ?? 0) === $userId) {
            throw HttpException::badRequest('You cannot answer your own request.');
        }

        Db::update('emergency_requests', [
            'status'        => $status,
            'responded_by'  => $userId,
            'responded_at'  => Db::now(),
            'response_note' => $note !== '' ? mb_substr($note, 0, 500) : null,
            'updated_at'    => Db::now(),
        ], '`id` = ?', [$requestId]);

        // Tell the person who asked.
        NotificationService::notifyOne(
            (int) $row['user_id'],
            NotificationService::TYPE_SYSTEM,
            'Your request was updated',
            $note !== '' ? $note : 'Status: ' . $status,
            ['request_id' => $requestId, 'type' => 'emergency_request', 'status' => $status]
        );

        Audit::log('emergency.request.respond', $userId, 'emergency_request', $requestId, ['status' => $status]);

        return ['request_id' => $requestId, 'status' => $status];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeRequest(array $row, int $viewerId): array
    {
        $isOwner = (int) ($row['user_id'] ?? 0) === $viewerId;
        $anonymous = (int) ($row['is_anonymous'] ?? 0) === 1;

        return [
            'id'             => (int) ($row['id'] ?? 0),
            'user_id'        => $isOwner ? (int) ($row['user_id'] ?? 0) : 0,
            'owner_name'     => $isOwner || !$anonymous ? ($row['owner_name'] ?? null) : 'Anonymous',
            'owner_username' => $isOwner || !$anonymous ? ($row['owner_username'] ?? null) : null,
            'category'       => (string) ($row['category'] ?? 'other'),
            'title'          => (string) ($row['title'] ?? ''),
            'details'        => (string) ($row['details'] ?? ''),
            'urgency'        => (string) ($row['urgency'] ?? 'normal'),
            'quantity_summary' => $row['quantity_summary'] ?? null,
            'latitude'       => $isOwner ? ($row['latitude'] === null ? null : (float) $row['latitude']) : null,
            'longitude'      => $isOwner ? ($row['longitude'] === null ? null : (float) $row['longitude']) : null,
            'address'        => $row['address'] ?? null,
            'contact_phone'  => $isOwner ? ($row['contact_phone'] ?? null) : null,
            'needed_by'      => $row['needed_by'] ?? null,
            'status'         => (string) ($row['status'] ?? 'open'),
            'visibility'     => (string) ($row['visibility'] ?? 'private'),
            'audience'       => (string) ($row['audience'] ?? 'contacts'),
            'is_anonymous'   => (int) ($row['is_anonymous'] ?? 0) === 1,
            'media_id'       => $row['media_id'] !== null ? (int) $row['media_id'] : null,
            'media_kind'     => $row['media_kind'] ?? null,
            'fulfilled_at'   => $row['fulfilled_at'] ?? null,
            'thank_you'      => $row['thank_you'] ?? null,
            'contributed_units' => (int) ($row['contributed_units'] ?? 0),
            'responded_by'   => $row['responded_by'] !== null ? (int) $row['responded_by'] : null,
            'responded_at'   => $row['responded_at'] ?? null,
            'response_note'  => $row['response_note'] ?? null,
            'created_at'     => (string) ($row['created_at'] ?? ''),
            'updated_at'     => (string) ($row['updated_at'] ?? ''),
            'is_owner'       => $isOwner,
        ];
    }

    /**
     * The emergency contacts, when the person behind a request asks for
     * them to be told as well.
     */
    private static function notifyRequestContacts(int $userId, int $requestId, string $title, string $category): void
    {
        $contacts = Db::all(
            'SELECT * FROM `emergency_contacts` WHERE `user_id` = ? AND `is_active` = 1 ORDER BY `priority` ASC LIMIT 10',
            [$userId]
        );

        foreach ($contacts as $c) {
            $contactId = $c['contact_user_id'] !== null ? (int) $c['contact_user_id'] : 0;
            $name = (string) ($c['name'] ?? '');
            $phone = $c['phone'] !== null ? (string) $c['phone'] : null;
            $email = $c['email'] !== null ? (string) $c['email'] : null;

            if ($contactId > 0) {
                NotificationService::notifyOne(
                    $contactId,
                    NotificationService::TYPE_SYSTEM,
                    'A request for help - ' . $title,
                    'This is not an emergency, but ' . $name . ' asked for help with ' . $category . '.',
                    ['request_id' => $requestId, 'type' => 'emergency_request']
                );
                self::recordDelivery([
                    'request_id' => $requestId,
                    'layer' => self::LAYER_CONTACTS,
                    'channel' => 'in_app',
                    'recipient_user_id' => $contactId,
                    'recipient_label' => $name,
                    'recipient_phone' => $phone,
                    'status' => 'sent',
                    'detail' => 'Notified in the app.',
                ]);
                continue;
            }

            if ($email !== null && $email !== '') {
                $sent = Mailer::send(
                    $email,
                    'A request for help - ' . $title,
                    Mailer::template(
                        'A request for help',
                        '<p>' . htmlspecialchars($name) . ', ' . htmlspecialchars($title)
                            . ' is asking for help with ' . htmlspecialchars($category) . '. '
                            . 'This is not an emergency - open the app to read the details and to answer.</p>'
                    )
                );
                self::recordDelivery([
                    'request_id' => $requestId,
                    'layer' => self::LAYER_CONTACTS,
                    'channel' => 'email',
                    'recipient_label' => $name,
                    'recipient_phone' => $phone,
                    'status' => $sent ? 'sent' : 'failed',
                    'detail' => $sent ? 'Sent by email.' : 'The email could not be sent.',
                ]);
            }
        }

        Db::update('emergency_requests', ['notified_contacts' => 1], '`id` = ?', [$requestId]);
    }

    /**
     * The coordinators of the area are told about a request - it does not
     * wake anybody up, it is a call for help with something specific.
     */
    private static function notifyRequestCoordinators(int $userId, int $requestId, string $title, string $category, string $urgency): void
    {
        $jurisdiction = RbacService::userJurisdiction($userId);
        if ($jurisdiction === null) {
            return;
        }

        $rows = Db::all(
            'SELECT DISTINCT u.`id`, u.`username`, ur.`scope_type`, ur.`scope_id`
               FROM `user_roles` ur
               JOIN `roles` r ON r.`id` = ur.`role_id`
               JOIN `users` u ON u.`id` = ur.`user_id`
              WHERE r.`key` IN (?, ?, ?) AND r.`is_active` = 1
                AND u.`deleted_at` IS NULL AND u.`status` = ?
                AND (ur.`expires_at` IS NULL OR ur.`expires_at` >= ?)',
            ['community_coordinator', 'lga_coordinator', 'state_coordinator', 'active', Db::now()]
        );

        foreach ($rows as $row) {
            $scopeType = (string) ($row['scope_type'] ?? '');
            if (!self::scopeCovers($scopeType, $row['scope_id'] ?? null, $jurisdiction, self::LAYER_COMMUNITY)
                && !self::scopeCovers($scopeType, $row['scope_id'] ?? null, $jurisdiction, self::LAYER_LGA)
                && !self::scopeCovers($scopeType, $row['scope_id'] ?? null, $jurisdiction, self::LAYER_STATE)) {
                continue;
            }

            $coordinatorId = (int) ($row['id'] ?? 0);
            NotificationService::notifyOne(
                $coordinatorId,
                NotificationService::TYPE_SYSTEM,
                'A request for ' . $category . ' - ' . $title,
                'Somebody in your area is asking for help. Urgency: ' . $urgency . '.',
                ['request_id' => $requestId, 'type' => 'emergency_request']
            );
            self::recordDelivery([
                'request_id' => $requestId,
                'layer' => self::LAYER_COMMUNITY,
                'channel' => 'in_app',
                'recipient_user_id' => $coordinatorId,
                'recipient_label' => (string) ($row['username'] ?? 'Coordinator'),
                'status' => 'sent',
                'detail' => 'Coordinator told about the request.',
            ]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                            */
    /* ------------------------------------------------------------------ */

    private static function startAudioStream(int $eventId, int $userId): int
    {
        $now = Db::now();
        return (int) Db::insert('emergency_audio_streams', [
            'event_id'     => $eventId,
            'stream_url'   => null,
            'mime_type'    => 'audio/webm',
            'duration_seconds' => 0,
            'is_active'    => 1,
            'started_at'   => $now,
            'ended_at'     => null,
            'created_at'   => $now,
        ]);
    }

    /**
     * Layer 0 and the reminder of layer 1: the emergency contacts.
     *
     * A contact who has an account in the app is notified inside the app
     * (and by push when the browser allows it). A contact who is only a
     * phone number is contacted by email - a text message needs an SMS
     * gateway, and when there is none the delivery log says so instead of
     * pretending it worked.
     *
     * @return int[] the users that were notified in the app
     */
    private static function notifyEmergencyContacts(int $userId, int $eventId, bool $repeat = false, int $level = 0): array
    {
        $contacts = Db::all(
            'SELECT * FROM `emergency_contacts`
             WHERE `user_id` = ? AND `is_active` = 1
             ORDER BY `priority` ASC LIMIT 10',
            [$userId]
        );

        $event = Db::one(
            'SELECT `title`, `event_type`, `approximate_location`, `latitude`, `longitude`, `address`
               FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        $title = (string) ($event['title'] ?? 'Emergency');
        $notified = [];

        foreach ($contacts as $c) {
            $contactId = isset($c['contact_user_id']) && $c['contact_user_id'] !== null ? (int) $c['contact_user_id'] : 0;
            $name = (string) ($c['name'] ?? '');
            $phone = $c['phone'] !== null ? (string) $c['phone'] : null;
            $email = $c['email'] !== null ? (string) $c['email'] : null;

            if ($contactId > 0) {
                NotificationService::notifyOne(
                    $contactId,
                    NotificationService::TYPE_EMERGENCY,
                    $repeat ? 'Still no answer - Emergency SOS' : 'Emergency SOS',
                    self::alertBody($event, $name),
                    [
                        'event_id' => $eventId,
                        'type' => 'emergency_sos',
                        'repeat' => $repeat,
                        'layer' => self::LAYER_CONTACTS,
                    ]
                );
                self::pushToBrowser(
                    $contactId,
                    $repeat ? 'Still no answer - Emergency SOS' : 'Emergency SOS',
                    self::alertBody($event, $name),
                    ['event_id' => $eventId, 'type' => 'emergency_sos']
                );
                self::recordDelivery([
                    'event_id' => $eventId,
                    'escalation_level' => $level,
                    'layer' => self::LAYER_CONTACTS,
                    'channel' => 'in_app',
                    'recipient_user_id' => $contactId,
                    'recipient_label' => $name,
                    'recipient_phone' => $phone,
                    'status' => 'sent',
                    'detail' => $repeat ? 'Reminder sent in the app.' : 'Notified in the app.',
                ]);
                $notified[] = $contactId;
                continue;
            }

            // No account: use the channels we really have.
            if ($email !== null && $email !== '') {
                $sent = Mailer::send(
                    $email,
                    'Emergency SOS - ' . $title,
                    Mailer::template(
                        'Emergency SOS',
                        '<p>' . htmlspecialchars($name) . ', ' . htmlspecialchars(self::alertBody($event, $name)) . '</p>'
                            . '<p><strong>Open the app to hear the live voice and to see the location.</strong></p>'
                    )
                );
                self::recordDelivery([
                    'event_id' => $eventId,
                    'escalation_level' => $level,
                    'layer' => self::LAYER_CONTACTS,
                    'channel' => 'email',
                    'recipient_label' => $name,
                    'recipient_phone' => $phone,
                    'status' => $sent ? 'sent' : 'failed',
                    'detail' => $sent ? 'Alerted by email.' : 'The email could not be sent.',
                ]);
            }

            if ($phone !== null && $phone !== '') {
                // No SMS gateway is configured on shared hosting: the log
                // keeps the truth so the app can tell the user.
                self::recordDelivery([
                    'event_id' => $eventId,
                    'escalation_level' => $level,
                    'layer' => self::LAYER_CONTACTS,
                    'channel' => 'sms',
                    'recipient_label' => $name,
                    'recipient_phone' => $phone,
                    'status' => 'skipped',
                    'detail' => 'No SMS gateway is configured - call this number.',
                ]);
            }
        }

        return $notified;
    }

    /**
     * Layer 1: the friends of the person in trouble.
     *
     * @return int[]
     */
    private static function notifyFriends(int $eventId, int $userId, int $level): array
    {
        $rows = Db::all(
            'SELECT `contact_id` AS `friend_id` FROM `contacts`
              WHERE `owner_id` = ? AND `status` = ?
             UNION
             SELECT `owner_id` AS `friend_id` FROM `contacts`
              WHERE `contact_id` = ? AND `status` = ?',
            [$userId, 'accepted', $userId, 'accepted']
        );

        $event = Db::one(
            'SELECT `title`, `event_type`, `approximate_location`, `latitude`, `longitude`, `address`
               FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        $title = (string) ($event['title'] ?? 'Emergency');

        $notified = [];
        foreach ($rows as $row) {
            $friendId = (int) ($row['friend_id'] ?? 0);
            if ($friendId <= 0 || $friendId === $userId) {
                continue;
            }
            NotificationService::notifyOne(
                $friendId,
                NotificationService::TYPE_CALL,
                'A friend needs help - Emergency SOS',
                self::alertBody($event, ''),
                [
                    'event_id' => $eventId,
                    'type' => 'emergency_sos',
                    'layer' => self::LAYER_FRIENDS,
                ]
            );
            self::recordDelivery([
                'event_id' => $eventId,
                'escalation_level' => $level,
                'layer' => self::LAYER_FRIENDS,
                'channel' => 'in_app',
                'recipient_user_id' => $friendId,
                'recipient_label' => 'Friend',
                'status' => 'sent',
                'detail' => 'Notified in the app.',
            ]);
            $notified[] = $friendId;
        }

        return $notified;
    }

    /**
     * Layers 2, 3 and 4: the community, LGA and state coordinators.
     *
     * Only the people who really hold the role for the area of the person in
     * trouble are contacted - not every user of the ward.
     *
     * @return int[]
     */
    private static function notifyCoordinators(int $eventId, int $userId, string $layer, int $level = 0): array
    {
        $roleKey = match ($layer) {
            self::LAYER_COMMUNITY => 'community_coordinator',
            self::LAYER_LGA       => 'lga_coordinator',
            self::LAYER_STATE     => 'state_coordinator',
            default               => null,
        };
        if ($roleKey === null) {
            return [];
        }

        $jurisdiction = RbacService::userJurisdiction($userId);
        if ($jurisdiction === null) {
            return [];
        }

        $rows = Db::all(
            'SELECT DISTINCT u.`id`, u.`username`, u.`phone`, u.`email`, ur.`scope_type`, ur.`scope_id`
               FROM `user_roles` ur
               JOIN `roles` r ON r.`id` = ur.`role_id`
               JOIN `users` u ON u.`id` = ur.`user_id`
              WHERE r.`key` = ? AND r.`is_active` = 1
                AND u.`deleted_at` IS NULL AND u.`status` = ?
                AND (ur.`expires_at` IS NULL OR ur.`expires_at` >= ?)',
            [$roleKey, 'active', Db::now()]
        );

        $event = Db::one(
            'SELECT `title`, `event_type`, `approximate_location`, `latitude`, `longitude`, `address`
               FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        $title = (string) ($event['title'] ?? 'Emergency');

        $notified = [];
        foreach ($rows as $row) {
            if (!self::scopeCovers((string) ($row['scope_type'] ?? ''), $row['scope_id'], $jurisdiction, $layer)) {
                continue;
            }
            $coordinatorId = (int) ($row['id'] ?? 0);
            NotificationService::notifyOne(
                $coordinatorId,
                NotificationService::TYPE_CALL,
                'Emergency in your jurisdiction - ' . $title,
                self::alertBody($event, ''),
                [
                    'event_id' => $eventId,
                    'type' => 'emergency_escalation',
                    'layer' => $layer,
                ]
            );
            self::recordDelivery([
                'event_id' => $eventId,
                'escalation_level' => $level,
                'layer' => $layer,
                'channel' => 'in_app',
                'recipient_user_id' => $coordinatorId,
                'recipient_label' => (string) ($row['username'] ?? 'Coordinator'),
                'recipient_phone' => $row['phone'] ?? null,
                'status' => 'sent',
                'detail' => 'Coordinator alerted.',
            ]);
            $notified[] = $coordinatorId;
        }

        return $notified;
    }

    /**
     * Does the scope of a coordinator cover the place of the person in
     * trouble?
     */
    private static function scopeCovers(string $scopeType, mixed $scopeId, array $jurisdiction, string $layer): bool
    {
        if ($scopeId === null) {
            return false;
        }
        $scopeId = (int) $scopeId;

        $layerType = match ($layer) {
            self::LAYER_COMMUNITY => 'community',
            self::LAYER_LGA       => 'lga',
            self::LAYER_STATE     => 'state',
            default               => 'ward',
        };

        if ($scopeType === $layerType) {
            return $scopeId === self::layerScopeId($layerType, $jurisdiction);
        }

        // A broader scope (a state coordinator acting for a community, for
        // example) covers everything below it.
        $rank = ['group' => 0, 'community_unit' => 1, 'community' => 1, 'ward' => 2, 'lga' => 3, 'state' => 4, 'system' => 5];
        if (($rank[$scopeType] ?? -1) <= ($rank[$layerType] ?? 99)) {
            return false;
        }

        return match ($scopeType) {
            'system' => true,
            'state'  => $scopeId === (int) $jurisdiction['state_id'],
            'lga'    => $scopeId === (int) $jurisdiction['lga_id'],
            'ward'   => $scopeId === (int) $jurisdiction['ward_id'],
            'community', 'community_unit' => $scopeId === (int) ($jurisdiction['community_unit_id'] ?? 0),
            default  => false,
        };
    }

    private static function layerScopeId(string $layerType, array $jurisdiction): int
    {
        return match ($layerType) {
            'community' => (int) ($jurisdiction['community_unit_id'] ?? $jurisdiction['ward_id'] ?? 0),
            'lga'       => (int) ($jurisdiction['lga_id'] ?? 0),
            'state'     => (int) ($jurisdiction['state_id'] ?? 0),
            default     => (int) ($jurisdiction['ward_id'] ?? 0),
        };
    }

    /**
     * The text of an alert: what happened and where.
     */
    private static function alertBody(?array $event, string $name): string
    {
        $event = $event ?? [];
        $title = (string) ($event['title'] ?? 'Emergency');
        $where = $event['approximate_location'] ?? null;
        if (($where === null || $where === '') && !empty($event['address'])) {
            $where = (string) $event['address'];
        }

        $body = $title;
        if ($where !== null && $where !== '') {
            $body .= ' - near ' . $where;
        }
        if ($name !== '') {
            $body = 'Your contact ' . $name . ' needs help. ' . $body;
        }
        return $body;
    }

    /**
     * Keep one line per alert we tried to send.
     *
     * @param array<string,mixed> $row
     */
    private static function recordDelivery(array $row): void
    {
        try {
            Db::insert('emergency_deliveries', [
                'event_id'          => $row['event_id'] ?? null,
                'request_id'        => $row['request_id'] ?? null,
                'escalation_level'  => (int) ($row['escalation_level'] ?? 0),
                'layer'             => (string) ($row['layer'] ?? self::LAYER_CONTACTS),
                'channel'           => (string) ($row['channel'] ?? 'in_app'),
                'recipient_user_id' => $row['recipient_user_id'] ?? null,
                'recipient_label'   => (string) ($row['recipient_label'] ?? ''),
                'recipient_phone'   => $row['recipient_phone'] ?? null,
                'status'            => (string) ($row['status'] ?? 'sent'),
                'detail'            => isset($row['detail']) ? (string) $row['detail'] : null,
                'payload'           => isset($row['payload']) ? json_encode($row['payload'], JSON_UNESCAPED_SLASHES) : null,
                'created_at'        => Db::now(),
            ]);
        } catch (\Throwable $error) {
            // The delivery log must never break an alert - but the failure is
            // written to the log so it can be found.
            Logger::error('emergency delivery log failed', ['error' => $error->getMessage()]);
        }
    }

    /**
     * The delivery log of an event - who was told, and how.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function deliveries(int $eventId, int $viewerId): array
    {
        $event = self::find($eventId, $viewerId);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $rows = Db::all(
            'SELECT * FROM `emergency_deliveries` WHERE `event_id` = ? ORDER BY `id` ASC',
            [$eventId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'                => (int) ($row['id'] ?? 0),
                'layer'             => (string) ($row['layer'] ?? ''),
                'channel'           => (string) ($row['channel'] ?? ''),
                'recipient_user_id' => $row['recipient_user_id'] !== null ? (int) $row['recipient_user_id'] : null,
                'recipient_label'   => (string) ($row['recipient_label'] ?? ''),
                'recipient_phone'   => $row['recipient_phone'] ?? null,
                'status'            => (string) ($row['status'] ?? ''),
                'detail'            => $row['detail'] ?? null,
                'created_at'        => (string) ($row['created_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * The owner of an event - used by the details and the voice.
     */
    private static function assertOwner(int $eventId, int $userId): array
    {
        $event = Db::one('SELECT `user_id`, `status` FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }
        if ((int) ($event['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the person in trouble can do this.');
        }
        if ((string) ($event['status'] ?? '') !== self::STATUS_ACTIVE) {
            throw HttpException::badRequest('This emergency is no longer active.');
        }
        return $event;
    }

    private static function createEmergencyFeedPost(int $eventId, int $userId): void
    {
        // Creates a feed post visible to friends + coordinators.
        // The feed module handles the actual post creation; here we record intent.
        Audit::log('emergency.feed_post', $userId, 'emergency_event', $eventId, [
            'action' => 'create_emergency_feed_post',
        ]);
    }

    private static function notifyWardWide(int $eventId, int $userId, int $level = 0): void
    {
        $jurisdiction = RbacService::userJurisdiction($userId);
        if ($jurisdiction === null) {
            return;
        }
        $wardId = (int) ($jurisdiction['ward_id'] ?? 0);
        if ($wardId <= 0) {
            return;
        }

        $users = Db::all(
            'SELECT uj.`user_id` FROM `user_jurisdictions` uj
             WHERE uj.`ward_id` = ? AND uj.`is_current` = 1',
            [$wardId]
        );
        foreach ($users as $u) {
            NotificationService::notifyOne(
                (int) $u['user_id'],
                NotificationService::TYPE_CALL,
                'Emergency nearby',
                'An emergency has been reported in your ward.',
                ['event_id' => $eventId, 'type' => 'emergency_ward_alert']
            );
            self::recordDelivery([
                'event_id' => $eventId,
                'escalation_level' => $level,
                'layer' => self::LAYER_WARD,
                'channel' => 'in_app',
                'recipient_user_id' => (int) $u['user_id'],
                'recipient_label' => 'Neighbour',
                'status' => 'sent',
                'detail' => 'Ward wide alert sent.',
            ]);
        }
    }

    private static function notifyNearbyVolunteers(int $eventId, int $userId, int $level = 0): void
    {
        self::inviteResponders($eventId, $level);
    }

    private static function defaultTitle(string $type): string
    {
        return match ($type) {
            self::TYPE_SECURITY      => 'Security Emergency',
            self::TYPE_MEDICAL       => 'Medical Emergency',
            self::TYPE_ACCIDENT      => 'Accident',
            self::TYPE_FIRE          => 'Fire Outbreak',
            self::TYPE_DOMESTIC      => 'Domestic Violence',
            self::TYPE_OTHER         => 'Emergency Distress',
            default                  => 'Emergency',
        };
    }

    private static function approximateLocation(?float $lat, ?float $lon): ?string
    {
        if ($lat === null || $lon === null) {
            return null;
        }
        // Round to ~1km granularity for public display.
        return round($lat, 2) . ', ' . round($lon, 2);
    }

    private static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $R = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return $R * (2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    /* ------------------------------------------------------------------ */
    /* The response network                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The brake an administrator put on one member.
     *
     * @return array<string,mixed>|null
     */
    public static function restrictionFor(int $userId): ?array
    {
        $row = Db::one('SELECT * FROM `emergency_restrictions` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($row === null || (int) ($row['is_active'] ?? 0) !== 1) {
            return null;
        }
        return [
            'reason'     => (string) ($row['reason'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * Put the brake on a member, or take it off.
     *
     * @return array<string,mixed>
     */
    public static function setRestriction(int $userId, bool $active, string $reason, int $adminId): array
    {
        $now = Db::now();
        $existing = Db::one('SELECT `id` FROM `emergency_restrictions` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($existing === null) {
            Db::insert('emergency_restrictions', [
                'user_id'    => $userId,
                'is_active'  => $active ? 1 : 0,
                'reason'     => mb_substr($reason, 0, 500),
                'created_by' => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            Db::update('emergency_restrictions', [
                'is_active'  => $active ? 1 : 0,
                'reason'     => mb_substr($reason, 0, 500),
                'created_by' => $adminId,
                'updated_at' => $now,
            ], '`id` = ?', [(int) $existing['id']]);
        }

        Audit::log('emergency.restriction', $adminId, 'user', $userId, [
            'active' => $active,
            'reason' => $reason,
        ]);

        return ['user_id' => $userId, 'is_active' => $active, 'reason' => $reason];
    }

    /**
     * The mode of an alert.
     *
     * The person may choose one; otherwise the installation decides.
     */
    public static function resolveAlertMode(mixed $mode, int $userId): string
    {
        $mode = strtolower(trim((string) (is_string($mode) ? $mode : '')));
        if ($mode === '') {
            $mode = strtolower(Settings::settingString('emergency.default_alert_mode', $userId, self::ALERT_MODE_AUDIO_TEXT));
        }
        if (!in_array($mode, self::ALERT_MODES, true)) {
            $mode = self::ALERT_MODE_AUDIO_TEXT;
        }
        return $mode;
    }

    /**
     * The groups the person chose.
     *
     * @return int[]
     */
    private static function audienceIds(mixed $audience): array
    {
        if (!is_array($audience)) {
            return [];
        }
        $ids = [];
        foreach ($audience as $value) {
            $id = (int) $value;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return array_slice($ids, 0, 10);
    }

    /**
     * The groups the person chose are told in the same breath as the
     * contacts, and the conversation of the group carries the card that
     * the app pins to the top of the chat.
     *
     * @param int[] $groupIds
     * @return int[] the members that were told
     */
    private static function notifyGroups(int $userId, int $eventId, array $groupIds): array
    {
        $event = Db::one(
            'SELECT `title`, `event_type`, `approximate_location` FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        if ($event === null) {
            return [];
        }

        $notified = [];
        foreach ($groupIds as $groupId) {
            $group = Db::one('SELECT `id`, `title`, `conversation_id` FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
            if ($group === null) {
                continue;
            }

            $conversationId = $group['conversation_id'] !== null ? (int) $group['conversation_id'] : null;
            $members = Db::all(
                'SELECT `user_id` FROM `group_members` WHERE `group_id` = ? AND `status` = ? LIMIT 200',
                [$groupId, 'active']
            );

            foreach ($members as $member) {
                $memberId = (int) $member['user_id'];
                if ($memberId <= 0 || $memberId === $userId) {
                    continue;
                }
                NotificationService::notifyOne(
                    $memberId,
                    NotificationService::TYPE_EMERGENCY,
                    'Emergency SOS - ' . (string) ($event['title'] ?? 'Emergency'),
                    self::alertBody($event, ''),
                    [
                        'event_id'       => $eventId,
                        'type'           => 'emergency_sos',
                        'group_id'       => $groupId,
                        'conversation_id' => $conversationId,
                        'layer'          => 'groups',
                    ]
                );
                self::pushToBrowser($memberId, 'Emergency SOS', self::alertBody($event, ''), [
                    'event_id' => $eventId,
                    'type'     => 'emergency_sos',
                ]);
                self::recordDelivery([
                    'event_id'         => $eventId,
                    'layer'            => 'groups',
                    'channel'          => 'in_app',
                    'recipient_user_id'=> $memberId,
                    'recipient_label'  => (string) ($group['title'] ?? 'Group'),
                    'status'           => 'sent',
                    'detail'           => 'The group was told.',
                ]);
                $notified[] = $memberId;
            }
        }

        return $notified;
    }

    /**
     * The responders who are really nearby.
     *
     * The bounding box comes first, so the query stays cheap on shared
     * hosting, and the exact distance comes second: a responder inside
     * the box but outside the circle is not nearby.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function nearbyVolunteers(float $lat, float $lon, int $radiusKm, int $limit = 50): array
    {
        $radiusKm = max(1, min(50, $radiusKm));
        $limit = max(1, min(200, $limit));

        // One degree of latitude is about 111 km; the same for the
        // longitude is 111 km multiplied by the cosine of the latitude.
        $dLat = $radiusKm / 111.0;
        $dLon = $radiusKm / max(0.01, 111.0 * cos(deg2rad($lat)));

        $rows = Db::all(
            'SELECT ev.`id`, ev.`user_id`, ev.`volunteer_type`, ev.`max_radius_km`,
                    ev.`latitude`, ev.`longitude`, ev.`reputation_score`, u.`username`
               FROM `emergency_volunteers` ev
               JOIN `users` u ON u.`id` = ev.`user_id`
              WHERE ev.`is_active` = 1
                AND ev.`is_verified` = 1
                AND ev.`is_on_duty` = 1
                AND ev.`latitude` IS NOT NULL
                AND ev.`longitude` IS NOT NULL
                AND ev.`latitude` BETWEEN ? AND ?
                AND ev.`longitude` BETWEEN ? AND ?
              ORDER BY ev.`reputation_score` DESC
              LIMIT ?',
            [
                $lat - $dLat, $lat + $dLat,
                $lon - $dLon, $lon + $dLon,
                $limit,
            ]
        );

        $out = [];
        foreach ($rows as $row) {
            $distance = self::haversineKm(
                $lat,
                $lon,
                (float) $row['latitude'],
                (float) $row['longitude']
            );
            if ($distance > $radiusKm) {
                continue;
            }
            $out[] = [
                'id'              => (int) $row['id'],
                'user_id'         => (int) $row['user_id'],
                'username'        => (string) ($row['username'] ?? ''),
                'volunteer_type'  => (string) ($row['volunteer_type'] ?? 'community'),
                'distance_meters' => (int) round($distance * 1000),
                'distance_km'     => round($distance, 2),
                'direction'       => self::bearing($lat, $lon, (float) $row['latitude'], (float) $row['longitude']),
            ];
        }

        return $out;
    }

    /**
     * The direction from one point to another, in words.
     */
    private static function bearing(float $lat1, float $lon1, float $lat2, float $lon2): string
    {
        $y = sin(deg2rad($lon2 - $lon1)) * cos(deg2rad($lat2));
        $x = cos(deg2rad($lat1)) * sin(deg2rad($lat2))
            - sin(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($lon2 - $lon1));
        $degrees = fmod(rad2deg(atan2($y, $x)) + 360, 360);

        return match (true) {
            $degrees < 45 || $degrees >= 315 => 'north',
            $degrees < 135 => 'east',
            $degrees < 225 => 'south',
            default => 'west',
        };
    }

    /**
     * The responders of one event, with what they are doing.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function respondersOf(int $eventId): array
    {
        $rows = Db::all(
            'SELECT er.*, u.`username` FROM `emergency_responders` er
               JOIN `users` u ON u.`id` = er.`user_id`
              WHERE er.`event_id` = ? ORDER BY er.`id` ASC LIMIT 100',
            [$eventId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'               => (int) $row['id'],
                'user_id'          => (int) $row['user_id'],
                'username'         => (string) ($row['username'] ?? ''),
                'volunteer_type'   => (string) ($row['volunteer_type'] ?? 'community'),
                'status'           => (string) ($row['status'] ?? 'invited'),
                'distance_meters'  => $row['distance_meters'] !== null ? (int) $row['distance_meters'] : null,
                'direction'        => $row['direction'] ?? null,
                'eta_minutes'      => $row['eta_minutes'] !== null ? (int) $row['eta_minutes'] : null,
                'cannot_help_note' => $row['cannot_help_note'] ?? null,
                'shared_location'  => (int) ($row['shared_location'] ?? 0) === 1,
                'latitude'         => $row['latitude'] !== null ? (float) $row['latitude'] : null,
                'longitude'        => $row['longitude'] !== null ? (float) $row['longitude'] : null,
                'accepted_at'      => $row['accepted_at'] ?? null,
                'en_route_at'      => $row['en_route_at'] ?? null,
                'on_scene_at'      => $row['on_scene_at'] ?? null,
                'stood_down_at'    => $row['stood_down_at'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * A recipient answers an alert: I am coming, I cannot help, or I am
     * calling them.
     *
     * @return array<string,mixed>
     */
    public static function respondToEvent(int $eventId, int $userId, string $action, string $note = '', ?int $etaMinutes = null): array
    {
        $event = self::find($eventId, $userId);
        if ($event === null) {
            throw HttpException::notFound('That emergency does not exist.');
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw HttpException::validation(['action' => 'Say whether you are coming, cannot help, or will call.']);
        }

        $ownerId = (int) ($event['user_id'] ?? 0);
        $now = Db::now();
        $threadId = null;

        if ($action === self::ACTION_CANNOT_HELP) {
            Db::insert('emergency_acknowledgements', [
                'event_id'         => $eventId,
                'user_id'          => $userId,
                'ack_type'         => 'cannot_help',
                'acknowledged_at'  => $now,
                'response_note'    => mb_substr($note, 0, 500),
                'created_at'       => $now,
            ]);
            self::recordResponderNote($eventId, $userId, 'cannot_help', $note);
        } else {
            $status = $action === self::ACTION_RESPONDING ? self::RESPOND_ACCEPTED : self::RESPOND_INVITED;
            self::ensureResponder($eventId, $userId, $status);
            Db::insert('emergency_acknowledgements', [
                'event_id'         => $eventId,
                'user_id'          => $userId,
                'ack_type'         => $action,
                'acknowledged_at'  => $now,
                'response_note'    => mb_substr($note, 0, 500),
                'created_at'       => $now,
            ]);
        }

        if ($action === self::ACTION_RESPONDING) {
            // The event is no longer unattended: the ladder stops here.
            Db::update('emergency_events', [
                'status'            => self::STATUS_ACKNOWLEDGED,
                'acknowledged_by'   => $userId,
                'acknowledged_at'   => $now,
                'acknowledge_method'=> $action,
                'updated_at'        => $now,
            ], '`id` = ?', [$eventId]);

            $threadId = self::ensureSosThread($eventId);
            self::notifyOne($ownerId, 'Someone is coming', (string) ($event['owner_username'] ?? 'The person in trouble') . ': ' . self::whoIs($userId) . ' is responding.', [
                'event_id' => $eventId,
                'type'     => 'emergency_response',
            ]);
        } elseif ($action === self::ACTION_CANNOT_HELP) {
            self::notifyOne($ownerId, 'One person cannot help', self::whoIs($userId) . ' cannot come right now.', [
                'event_id' => $eventId,
                'type'     => 'emergency_response',
            ]);
        }

        Audit::log('emergency.respond', $userId, 'emergency_event', $eventId, ['action' => $action]);

        return [
            'event_id'   => $eventId,
            'action'     => $action,
            'conversation_id' => $threadId,
            'responders' => self::respondersOf($eventId),
            'status'     => (string) (self::find($eventId, $userId)['status'] ?? ''),
        ];
    }

    /**
     * The responder says where they are: on the way, at the place, or
     * standing down.
     *
     * @return array<string,mixed>
     */
    public static function updateResponderStatus(int $eventId, int $userId, string $status, ?int $etaMinutes = null): array
    {
        $allowed = [self::RESPOND_ACCEPTED, self::RESPOND_EN_ROUTE, self::RESPOND_ON_SCENE, self::RESPOND_STOOD_DOWN];
        if (!in_array($status, $allowed, true)) {
            throw HttpException::validation(['status' => 'Say whether you are on the way, at the place, or standing down.']);
        }

        $event = self::find($eventId, $userId);
        if ($event === null) {
            throw HttpException::notFound('That emergency does not exist.');
        }

        self::ensureResponder($eventId, $userId, $status);

        $now = Db::now();
        $changes = ['status' => $status, 'updated_at' => $now];
        if ($etaMinutes !== null && $etaMinutes >= 0) {
            $changes['eta_minutes'] = $etaMinutes;
        }
        if ($status === self::RESPOND_EN_ROUTE) {
            $changes['en_route_at'] = $now;
        }
        if ($status === self::RESPOND_ON_SCENE) {
            $changes['on_scene_at'] = $now;
        }
        if ($status === self::RESPOND_STOOD_DOWN) {
            $changes['stood_down_at'] = $now;
        }

        Db::update('emergency_responders', $changes, '`event_id` = ? AND `user_id` = ?', [$eventId, $userId]);

        $ownerId = (int) ($event['user_id'] ?? 0);
        $words = match ($status) {
            self::RESPOND_EN_ROUTE   => 'is on the way',
            self::RESPOND_ON_SCENE   => 'has arrived',
            self::RESPOND_STOOD_DOWN => 'cannot come any more',
            default                  => 'is responding',
        };
        $body = self::whoIs($userId) . ' ' . $words . '.';
        if ($etaMinutes !== null && $etaMinutes >= 0) {
            $body .= ' About ' . $etaMinutes . ' minutes.';
        }
        self::notifyOne($ownerId, 'The rescue is on its way', $body, [
            'event_id' => $eventId,
            'type'     => 'emergency_response',
        ]);

        Audit::log('emergency.responder.status', $userId, 'emergency_event', $eventId, ['status' => $status]);

        return ['event_id' => $eventId, 'responders' => self::respondersOf($eventId)];
    }

    /**
     * The responder shares the place they are.
     *
     * @return array<string,mixed>
     */
    public static function shareResponderLocation(int $eventId, int $userId, float $lat, float $lon, ?int $accuracy = null): array
    {
        $event = self::find($eventId, $userId);
        if ($event === null) {
            throw HttpException::notFound('That emergency does not exist.');
        }

        self::ensureResponder($eventId, $userId, self::RESPOND_EN_ROUTE);

        Db::update('emergency_responders', [
            'latitude'            => $lat,
            'longitude'           => $lon,
            'accuracy_meters'     => $accuracy,
            'location_updated_at' => Db::now(),
            'shared_location'     => 1,
            'updated_at'          => Db::now(),
        ], '`event_id` = ? AND `user_id` = ?', [$eventId, $userId]);

        $ownerId = (int) ($event['user_id'] ?? 0);
        self::notifyOne($ownerId, 'A responder is sharing their place', self::whoIs($userId) . ' is sharing where they are.', [
            'event_id' => $eventId,
            'type'     => 'emergency_response',
        ]);

        return ['event_id' => $eventId, 'responders' => self::respondersOf($eventId)];
    }

    /**
     * Put a responder on the list of an event if they are not on it yet.
     */
    private static function ensureResponder(int $eventId, int $userId, string $status): void
    {
        $existing = Db::one(
            'SELECT `id`, `status` FROM `emergency_responders` WHERE `event_id` = ? AND `user_id` = ? LIMIT 1',
            [$eventId, $userId]
        );
        $now = Db::now();
        if ($existing !== null) {
            // The person is already on the list: their state moves on.
            $changes = ['updated_at' => $now];
            if ((string) $existing['status'] === self::RESPOND_INVITED && $status !== self::RESPOND_INVITED) {
                $changes['status'] = $status;
                if ($status === self::RESPOND_ACCEPTED) {
                    $changes['accepted_at'] = $now;
                }
            }
            Db::update('emergency_responders', $changes, '`id` = ?', [(int) $existing['id']]);
            return;
        }

        $type = 'community';
        $volunteer = Db::one('SELECT `volunteer_type` FROM `emergency_volunteers` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($volunteer !== null) {
            $type = (string) ($volunteer['volunteer_type'] ?? 'community');
        }

        Db::insert('emergency_responders', [
            'event_id'       => $eventId,
            'user_id'        => $userId,
            'volunteer_type' => $type,
            'status'         => $status,
            'notified_at'    => $now,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
    }

    /**
     * A note on the responder row.
     */
    private static function recordResponderNote(int $eventId, int $userId, string $note, string $text): void
    {
        self::ensureResponder($eventId, $userId, self::RESPOND_STOOD_DOWN);
        Db::update('emergency_responders', [
            'cannot_help_note' => mb_substr($text, 0, 500),
            'status'           => self::RESPOND_STOOD_DOWN,
            'stood_down_at'    => Db::now(),
            'updated_at'       => Db::now(),
        ], '`event_id` = ? AND `user_id` = ?', [$eventId, $userId]);
    }

    /**
     * The name of a member, in one word.
     */
    private static function whoIs(int $userId): string
    {
        $row = Db::one(
            'SELECT COALESCE(p.`display_name`, u.`username`) AS `name` FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id` WHERE u.`id` = ? LIMIT 1',
            [$userId]
        );
        return (string) ($row['name'] ?? 'Someone');
    }

    /**
     * Tell one member something, in the way an emergency does.
     *
     * @param array<string,mixed> $data
     */
    private static function notifyOne(int $userId, string $title, string $body, array $data = []): void
    {
        if ($userId <= 0) {
            return;
        }
        NotificationService::notifyOne($userId, NotificationService::TYPE_EMERGENCY, $title, $body, $data);
        self::pushToBrowser($userId, $title, $body, $data);
    }

    /**
     * Push an alert to the browsers of a member, when the server can.
     *
     * @param array<string,mixed> $data
     */
    private static function pushToBrowser(int $userId, string $title, string $body, array $data = []): void
    {
        try {
            if (!Settings::settingBool('emergency.web_push_enabled', $userId, true)) {
                return;
            }
            PushService::sendWebPush($userId, $title, $body, $data + ['type' => 'emergency']);
        } catch (\Throwable $e) {
            // A push that fails must never stop the alert itself.
            Logger::warning('The emergency push could not be sent', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
    /* ------------------------------------------------------------------ */
    /* The rescue thread and the outcome                                  */
    /* ------------------------------------------------------------------ */

    /**
     * The thread where the people who are coming can talk to each other.
     *
     * The group chat module already knows how to make a group, so the
     * thread is made there and not in a second messaging system.
     */
    private static function ensureSosThread(int $eventId): ?int
    {
        $event = Db::one(
            'SELECT `user_id`, `conversation_id`, `title` FROM `emergency_events` WHERE `id` = ? LIMIT 1',
            [$eventId]
        );
        if ($event === null) {
            return null;
        }
        if ($event['conversation_id'] !== null) {
            return (int) $event['conversation_id'];
        }

        $ownerId = (int) ($event['user_id'] ?? 0);
        $responders = Db::all(
            'SELECT `user_id` FROM `emergency_responders` WHERE `event_id` = ? AND `status` IN (?, ?) LIMIT 20',
            [$eventId, self::RESPOND_ACCEPTED, self::RESPOND_EN_ROUTE]
        );
        $members = [];
        foreach ($responders as $responder) {
            $members[] = (int) $responder['user_id'];
        }
        if ($members === []) {
            return null;
        }

        try {
            $conversation = ConversationService::createGroup(
                $ownerId,
                'Rescue: ' . mb_substr((string) ($event['title'] ?? 'Emergency'), 0, 100),
                $members
            );
            $conversationId = (int) ($conversation['id'] ?? 0);
            if ($conversationId > 0) {
                Db::update('emergency_events', [
                    'conversation_id' => $conversationId,
                    'updated_at'      => Db::now(),
                ], '`id` = ?', [$eventId]);

                foreach ($members as $memberId) {
                    self::notifyOne(
                        $memberId,
                        'The rescue thread is open',
                        'You can talk to each other in the rescue thread of this emergency.',
                        ['event_id' => $eventId, 'conversation_id' => $conversationId, 'type' => 'emergency_thread']
                    );
                }
                return $conversationId;
            }
        } catch (\Throwable $e) {
            Logger::warning('The rescue thread could not be made', [
                'event_id' => $eventId,
                'error'    => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * The emergency that belongs to a conversation.
     *
     * The rescue thread of an emergency carries the alert itself, so the
     * chat can pin it to the top of the conversation. Only the person in
     * trouble and the responders of the emergency may see it.
     *
     * @return array<string,mixed>|null
     */
    public static function findByConversation(int $conversationId, int $viewerId): ?array
    {
        $row = Db::one(
            'SELECT `id` FROM `emergency_events`
              WHERE `conversation_id` = ?
                AND `status` NOT IN (?, ?, ?)
              ORDER BY `id` DESC LIMIT 1',
            [$conversationId, self::STATUS_RESOLVED, self::STATUS_CANCELLED, self::STATUS_FALSE_ALARM]
        );
        if ($row === null) {
            return null;
        }

        $event = self::find((int) $row['id'], $viewerId);
        if ($event === null) {
            return null;
        }

        // The alert of a thread belongs to the people of the thread: the
        // one in trouble, the responders and the coordinators. The public
        // rule of find() - an acknowledged emergency may be seen by
        // everybody - does not apply here, because the rescue thread is a
        // private place.
        $isOwner = (int) ($event['user_id'] ?? 0) === $viewerId;
        $isResponder = Db::exists(
            'emergency_responders',
            'event_id = ? AND user_id = ?',
            [(int) $row['id'], $viewerId]
        );
        $isCoordinator = RbacService::hasRole($viewerId, 'community_coordinator')
            || RbacService::hasRole($viewerId, 'lga_coordinator')
            || RbacService::hasRole($viewerId, 'state_coordinator')
            || RbacService::hasRole($viewerId, 'admin');
        if (!$isOwner && !$isResponder && !$isCoordinator) {
            return null;
        }

        return $event;
    }

    /**
     * The person in trouble says that it is over.
     *
     * @return array<string,mixed>
     */
    public static function resolveEvent(int $eventId, int $userId, string $note = ''): array
    {
        $event = self::ownerOf($eventId, $userId);
        if ((int) ($event['is_test'] ?? 0) === 1) {
            throw HttpException::badRequest('A test alert is closed by itself.');
        }
        if (in_array((string) ($event['status'] ?? ''), [self::STATUS_CANCELLED, self::STATUS_RESOLVED], true)) {
            throw HttpException::badRequest('This emergency is already closed.');
        }

        $now = Db::now();
        Db::update('emergency_events', [
            'status'       => self::STATUS_RESOLVED,
            'resolved_at'  => $now,
            'resolved_by'  => $userId,
            'outcome_note' => mb_substr($note, 0, 1000),
            'updated_at'   => $now,
        ], '`id` = ?', [$eventId]);

        foreach (self::respondersOf($eventId) as $responder) {
            self::notifyOne(
                (int) $responder['user_id'],
                'The emergency is over',
                'The person who raised the alarm says that it is over. Thank you for answering.',
                ['event_id' => $eventId, 'type' => 'emergency_resolved']
            );
        }

        Audit::log('emergency.resolve', $userId, 'emergency_event', $eventId, []);

        return ['event_id' => $eventId, 'status' => self::STATUS_RESOLVED];
    }

    /**
     * The alert was a mistake.
     *
     * @return array<string,mixed>
     */
    public static function reportFalseAlarm(int $eventId, int $userId, string $note = ''): array
    {
        $event = self::ownerOf($eventId, $userId);

        $now = Db::now();
        Db::update('emergency_events', [
            'status'                  => self::STATUS_FALSE_ALARM,
            'reported_false_alarm_at' => $now,
            'outcome_note'            => mb_substr($note, 0, 1000),
            'updated_at'              => $now,
        ], '`id` = ?', [$eventId]);

        Audit::log('emergency.false_alarm', $userId, 'emergency_event', $eventId, ['note' => $note]);

        return ['event_id' => $eventId, 'status' => self::STATUS_FALSE_ALARM];
    }
    /**
     * The follow-up of the day after.
     *
     * An emergency that was never answered deserves a word the next day.
     *
     * @return int[] the events that were followed up
     */
    public static function sendFollowUps(int $limit = 100): array
    {
        $rows = Db::all(
            'SELECT `id`, `user_id` FROM `emergency_events` WHERE `status` IN (?, ?, ?) AND `follow_up_sent_at` IS NULL AND `created_at` <= ? ORDER BY `created_at` ASC LIMIT ?',
            [self::STATUS_ACTIVE, self::STATUS_ACKNOWLEDGED, self::STATUS_RESOLVED, gmdate('Y-m-d H:i:s', time() - 86400), max(1, min(500, $limit))]
        );

        $sent = [];
        foreach ($rows as $row) {
            $eventId = (int) $row['id'];
            self::notifyOne(
                (int) $row['user_id'],
                'How did it end?',
                'Yesterday you raised an alarm. Please tell us how it ended, so the next person knows what to expect.',
                ['event_id' => $eventId, 'type' => 'emergency_follow_up']
            );
            Db::update('emergency_events', [
                'follow_up_sent_at' => Db::now(),
                'updated_at'        => Db::now(),
            ], '`id` = ?', [$eventId]);
            $sent[] = $eventId;
        }

        return $sent;
    }

    /**
     * How many people are around to answer, before it is needed.
     *
     * @return array<string,mixed>
     */
    public static function coverage(int $userId, ?float $lat = null, ?float $lon = null): array
    {
        $onDuty = (int) Db::val(
            'SELECT COUNT(*) FROM `emergency_volunteers` WHERE `is_active` = 1 AND `is_on_duty` = 1'
        );
        $verified = (int) Db::val(
            'SELECT COUNT(*) FROM `emergency_volunteers` WHERE `is_active` = 1 AND `is_verified` = 1 AND `is_on_duty` = 1'
        );

        $radiusKm = (int) Settings::settingInt('emergency.responder_radius_km', $userId, 1);
        $nearby = 0;
        if ($lat !== null && $lon !== null) {
            $nearby = count(self::nearbyVolunteers($lat, $lon, $radiusKm, 100));
        }

        return [
            'on_duty'   => $onDuty,
            'verified'  => $verified,
            'nearby'    => $nearby,
            'radius_km' => $radiusKm,
            'message'   => $nearby > 0
                ? 'There are ' . $nearby . ' responders on duty around you.'
                : 'Nobody on this platform is on duty near you yet. Add trusted contacts while you can.',
        ];
    }

    /**
     * The directory of the working numbers of the area.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function directory(string $area = '', int $limit = 50): array
    {
        $rows = Db::all(
            'SELECT * FROM `emergency_directory` WHERE `is_active` = 1 ORDER BY `kind` ASC, `name` ASC LIMIT ?',
            [max(1, min(200, $limit))]
        );

        $area = trim($area);
        $out = [];
        foreach ($rows as $row) {
            $entryArea = (string) ($row['area'] ?? '');
            if ($area !== '' && $entryArea !== '' && stripos($entryArea, $area) === false) {
                continue;
            }
            $out[] = [
                'id'               => (int) $row['id'],
                'name'             => (string) $row['name'],
                'kind'             => (string) $row['kind'],
                'phone'            => (string) $row['phone'],
                'whatsapp'         => $row['whatsapp'] ?? null,
                'area'             => $row['area'] ?? null,
                'address'          => $row['address'] ?? null,
                'notes'            => $row['notes'] ?? null,
                'last_verified_at' => $row['last_verified_at'] ?? null,
                'report_count'     => (int) ($row['report_count'] ?? 0),
            ];
        }

        return $out;
    }
    /**
     * The report that keeps the directory honest.
     *
     * @return array<string,mixed>
     */
    public static function reportDirectoryEntry(int $id, int $userId, string $reason = ''): array
    {
        $entry = Db::one('SELECT `id`, `report_count` FROM `emergency_directory` WHERE `id` = ? LIMIT 1', [$id]);
        if ($entry === null) {
            throw HttpException::notFound('That number is not in the directory.');
        }

        Db::insert('emergency_directory_reports', [
            'directory_id' => $id,
            'user_id'      => $userId,
            'reason'       => mb_substr($reason, 0, 255),
            'created_at'   => Db::now(),
        ]);

        $count = (int) ($entry['report_count'] ?? 0) + 1;
        Db::update('emergency_directory', [
            'report_count' => $count,
            'is_active'    => $count >= 3 ? 0 : 1,
            'updated_at'   => Db::now(),
        ], '`id` = ?', [$id]);

        Audit::log('emergency.directory.report', $userId, 'emergency_directory', $id, ['reason' => $reason]);

        return ['id' => $id, 'report_count' => $count, 'is_active' => $count >= 3 ? 0 : 1];
    }

    /**
     * Add a number to the directory.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createDirectoryEntry(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        if ($name === '' || $phone === '') {
            throw HttpException::validation(['name' => 'A name and a phone number are needed.']);
        }

        $kind = strtolower(trim((string) ($data['kind'] ?? 'ambulance')));
        if (!in_array($kind, self::DIRECTORY_KINDS, true)) {
            $kind = 'ambulance';
        }

        $now = Db::now();
        $id = Db::insert('emergency_directory', [
            'name'             => mb_substr($name, 0, 160),
            'kind'             => $kind,
            'phone'            => mb_substr($phone, 0, 32),
            'whatsapp'         => $data['whatsapp'] ?? null,
            'area'             => $data['area'] ?? null,
            'address'          => $data['address'] ?? null,
            'notes'            => $data['notes'] ?? null,
            'last_verified_at' => $data['last_verified_at'] ?? $now,
            'is_active'        => 1,
            'report_count'     => 0,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);

        return ['id' => $id, 'name' => $name, 'kind' => $kind, 'phone' => $phone];
    }

    /**
     * The administrator changes a number of the directory.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateDirectoryEntry(int $id, array $data): array
    {
        $entry = Db::one('SELECT `id` FROM `emergency_directory` WHERE `id` = ? LIMIT 1', [$id]);
        if ($entry === null) {
            throw HttpException::notFound('That number is not in the directory.');
        }

        $changes = ['updated_at' => Db::now()];
        foreach (['name', 'phone', 'whatsapp', 'area', 'address', 'notes', 'last_verified_at'] as $key) {
            if (array_key_exists($key, $data)) {
                $changes[$key] = $data[$key] === null ? null : mb_substr((string) $data[$key], 0, 500);
            }
        }
        if (isset($data['kind'])) {
            $kind = strtolower((string) $data['kind']);
            $changes['kind'] = in_array($kind, self::DIRECTORY_KINDS, true) ? $kind : 'ambulance';
        }
        if (isset($data['is_active'])) {
            $changes['is_active'] = $data['is_active'] ? 1 : 0;
        }

        Db::update('emergency_directory', $changes, '`id` = ?', [$id]);

        return ['id' => $id, 'updated' => true];
    }

    /**
     * Take a number out of the directory.
     *
     * @return array<string,mixed>
     */
    public static function removeDirectoryEntry(int $id): array
    {
        $removed = Db::delete('emergency_directory', '`id` = ?', [$id]);
        return ['id' => $id, 'removed' => $removed > 0];
    }

    /**
     * The administrator verifies a responder, or takes the badge away.
     *
     * @return array<string,mixed>
     */
    public static function verifyVolunteer(int $volunteerId, int $adminId, bool $verified, string $note = ''): array
    {
        $volunteer = Db::one('SELECT `id`, `user_id` FROM `emergency_volunteers` WHERE `id` = ? LIMIT 1', [$volunteerId]);
        if ($volunteer === null) {
            throw HttpException::notFound('That responder does not exist.');
        }

        $now = Db::now();
        Db::update('emergency_volunteers', [
            'is_verified'      => $verified ? 1 : 0,
            'verified_by'      => $adminId,
            'verified_at'      => $verified ? $now : null,
            'verified_note'    => mb_substr($note, 0, 500),
            'updated_at'       => $now,
        ], '`id` = ?', [$volunteerId]);

        $userId = (int) $volunteer['user_id'];
        if ($verified) {
            // The responder badge is a badge of its own. The badge_colour
            // of the user belongs to the identity verification and is never
            // touched here: a responder who is not verified as a person
            // keeps the state of the identity.
            $already = Db::exists(
                'user_badges',
                'user_id = ? AND badge_key = ?',
                [$userId, self::BADGE_VERIFIED_RESPONDER]
            );
            if (!$already) {
                Db::insert('user_badges', [
                    'user_id'    => $userId,
                    'badge_key'  => self::BADGE_VERIFIED_RESPONDER,
                    'granted_by' => $adminId,
                    'created_at' => $now,
                ]);
            }
        }

        Audit::log('emergency.volunteer.verify', $adminId, 'emergency_volunteer', $volunteerId, ['verified' => $verified]);

        return ['id' => $volunteerId, 'user_id' => $userId, 'is_verified' => $verified];
    }

    /**
     * The responder goes on and off duty, and says where they are.
     *
     * @param string[] $handledTypes
     * @return array<string,mixed>
     */
    public static function setVolunteerAvailability(int $userId, bool $onDuty, ?float $lat = null, ?float $lon = null, string $serviceArea = '', array $handledTypes = []): array
    {
        $volunteer = Db::one('SELECT `id` FROM `emergency_volunteers` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($volunteer === null) {
            throw HttpException::notFound('You are not a responder yet. Register as one first.');
        }

        $now = Db::now();
        Db::update('emergency_volunteers', [
            'is_on_duty'               => $onDuty ? 1 : 0,
            'latitude'                 => $lat,
            'longitude'                => $lon,
            'accuracy_meters'          => null,
            'service_area'             => mb_substr($serviceArea, 0, 120),
            'handled_types'            => mb_substr(implode(',', array_slice(array_map('strval', $handledTypes), 0, 10)), 0, 255),
            'availability_updated_at'  => $now,
            'updated_at'               => $now,
        ], '`id` = ?', [(int) $volunteer['id']]);

        return [
            'is_on_duty'    => $onDuty,
            'latitude'      => $lat,
            'longitude'     => $lon,
            'service_area'  => mb_substr($serviceArea, 0, 120),
            'handled_types' => array_slice(array_map('strval', $handledTypes), 0, 10),
        ];
    }
    /**
     * The radius of the search, widened with every step of the ladder.
     */
    private static function responderRadius(int $userId, int $level): int
    {
        $first = (int) Settings::settingInt('emergency.responder_radius_km', $userId, 1);
        $second = (int) Settings::settingInt('emergency.responder_radius_km_2', $userId, 3);
        $third = (int) Settings::settingInt('emergency.responder_radius_km_3', $userId, 5);

        return match (true) {
            $level <= 0 => $first,
            $level === 1 => $second,
            default => $third,
        };
    }

    /**
     * The responders who are on duty but have not said where they are.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function volunteersWithoutPlace(int $limit = 50): array
    {
        $rows = Db::all(
            'SELECT ev.`id`, ev.`user_id`, ev.`volunteer_type`, u.`username` FROM `emergency_volunteers` ev JOIN `users` u ON u.`id` = ev.`user_id` WHERE ev.`is_active` = 1 AND ev.`is_verified` = 1 AND ev.`is_on_duty` = 1 AND u.`deleted_at` IS NULL ORDER BY ev.`reputation_score` DESC LIMIT ?',
            [max(1, min(200, $limit))]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'              => (int) $row['id'],
                'user_id'         => (int) $row['user_id'],
                'username'        => (string) ($row['username'] ?? ''),
                'volunteer_type'  => (string) ($row['volunteer_type'] ?? 'community'),
                'distance_meters' => null,
                'direction'       => null,
            ];
        }

        return $out;
    }
    /**
     * What the platform answered, per area.
     *
     * The administration needs to see where the help is thin: the alerts
     * that nobody answered, the time it took to get an answer, and the
     * number of alerts in every area.
     *
     * @return array<string,mixed>
     */
    public static function adminReport(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $since = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

        $total = (int) Db::val('SELECT COUNT(*) FROM `emergency_events` WHERE `created_at` >= ?', [$since]);
        $answered = (int) Db::val(
            'SELECT COUNT(*) FROM `emergency_events` WHERE `created_at` >= ? AND `status` <> ?',
            [$since, self::STATUS_ACTIVE]
        );
        $unanswered = (int) Db::val(
            'SELECT COUNT(*) FROM `emergency_events` WHERE `created_at` >= ? AND `status` = ?',
            [$since, self::STATUS_ACTIVE]
        );
        $falseAlarms = (int) Db::val(
            'SELECT COUNT(*) FROM `emergency_events` WHERE `created_at` >= ? AND `status` = ?',
            [$since, self::STATUS_FALSE_ALARM]
        );

        $answeredRows = Db::all(
            'SELECT `created_at`, `acknowledged_at` FROM `emergency_events` WHERE `created_at` >= ? AND `acknowledged_at` IS NOT NULL LIMIT 500',
            [$since]
        );
        $seconds = [];
        foreach ($answeredRows as $row) {
            $created = strtotime((string) $row['created_at']);
            $acked = strtotime((string) $row['acknowledged_at']);
            if ($created !== false && $acked !== false && $acked >= $created) {
                $seconds[] = $acked - $created;
            }
        }
        $average = $seconds === [] ? null : (int) round(array_sum($seconds) / count($seconds));
        $byArea = Db::all(
            'SELECT ee.`state_id`, s.`name` AS `state_name`, ee.`lga_id`, l.`name` AS `lga_name`, COUNT(*) AS `alerts`, SUM(CASE WHEN ee.`status` = ? THEN 1 ELSE 0 END) AS `unanswered` FROM `emergency_events` ee LEFT JOIN `states` s ON s.`id` = ee.`state_id` LEFT JOIN `lgas` l ON l.`id` = ee.`lga_id` WHERE ee.`created_at` >= ? GROUP BY ee.`state_id`, s.`name`, ee.`lga_id`, l.`name` ORDER BY `alerts` DESC LIMIT 50',
            [self::STATUS_ACTIVE, $since]
        );

        $areas = [];
        foreach ($byArea as $row) {
            $areas[] = [
                'state_id'   => $row['state_id'] !== null ? (int) $row['state_id'] : null,
                'state_name' => $row['state_name'] ?? null,
                'lga_id'     => $row['lga_id'] !== null ? (int) $row['lga_id'] : null,
                'lga_name'   => $row['lga_name'] ?? null,
                'alerts'     => (int) $row['alerts'],
                'unanswered' => (int) $row['unanswered'],
            ];
        }

        return [
            'days'             => $days,
            'alerts'           => $total,
            'answered'        => $answered,
            'unanswered'      => $unanswered,
            'false_alarms'    => $falseAlarms,
            'ack_rate'        => $total > 0 ? round($answered / $total, 3) : 0.0,
            'avg_ack_seconds' => $average,
            'areas'            => $areas,
        ];
    }
    /**
     * A request for help reaches the community feed.
     *
     * An anonymous request is not published there: the feed always names
     * the author, so the name would come back.
     */
    private static function publishRequestToFeed(int $userId, int $requestId, string $title, string $details, string $summary, string $urgency, bool $anonymous, ?int $mediaId): void
    {
        if ($anonymous) {
            // The feed always names the author, so an anonymous request is
            // not published there. The coordinators still see it.
            Logger::info('An anonymous request was not published to the feed', ['request_id' => $requestId]);
            return;
        }

        try {
            $body = 'Request for help: ' . $title . "\n\n" . $summary . "\n\n" . $details;
            PostService::create($userId, [
                'body'       => mb_substr($body, 0, 4000),
                'visibility' => 'public',
                'media_ids'  => $mediaId !== null ? [$mediaId] : [],
            ]);

            Db::update('emergency_requests', ['updated_at' => Db::now()], '`id` = ?', [$requestId]);
        } catch (\Throwable $e) {
            Logger::warning('The request could not be published', [
                'request_id' => $requestId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * A responder helps with coins.
     *
     * The money moves through the same double entry ledger as every
     * other movement of the platform, so both sides are written.
     *
     * @return array<string,mixed>
     */
    public static function contributeToRequest(int $requestId, int $userId, int $amountUnits, string $note = ''): array
    {
        $row = Db::one('SELECT `id`, `user_id`, `title` FROM `emergency_requests` WHERE `id` = ? LIMIT 1', [$requestId]);
        if ($row === null) {
            throw HttpException::notFound('That request does not exist.');
        }

        $ownerId = (int) ($row['user_id'] ?? 0);
        if ($ownerId === $userId) {
            throw HttpException::badRequest('You cannot send coins to yourself.');
        }
        if ($amountUnits <= 0) {
            throw HttpException::validation(['amount' => 'Choose how many coins to send.']);
        }

        $balance = Ledger::balance($userId);
        if ($balance < $amountUnits) {
            throw HttpException::badRequest('You do not have enough coins to help with this.', [
                'balance_units'  => $balance,
                'required_units' => $amountUnits,
            ]);
        }

        $txnId = Ledger::transfer(
            $userId,
            $ownerId,
            $amountUnits,
            'emergency_request',
            $requestId,
            $note !== '' ? mb_substr($note, 0, 200) : 'Help with a request'
        );

        $contributed = (int) Db::val('SELECT `contributed_units` FROM `emergency_requests` WHERE `id` = ?', [$requestId]) + $amountUnits;
        Db::update('emergency_requests', [
            'contributed_units' => $contributed,
            'updated_at'        => Db::now(),
        ], '`id` = ?', [$requestId]);

        NotificationService::notifyOne(
            $ownerId,
            NotificationService::TYPE_PAYMENT,
            'Someone helped with your request',
            'Coins were sent to you for the request: ' . (string) ($row['title'] ?? 'your request'),
            ['request_id' => $requestId, 'type' => 'emergency_request']
        );

        Audit::log('emergency.request.contribute', $userId, 'emergency_request', $requestId, [
            'units' => $amountUnits,
            'txn'   => $txnId,
        ]);

        return ['request_id' => $requestId, 'contributed_units' => $contributed, 'txn_id' => $txnId];
    }
    /**
     * The person who asked says that it is fulfilled, and says thank you.
     *
     * @return array<string,mixed>
     */
    public static function fulfilRequest(int $requestId, int $userId, string $note = '', string $thankYou = ''): array
    {
        $row = Db::one('SELECT `id`, `user_id`, `title`, `responded_by` FROM `emergency_requests` WHERE `id` = ? LIMIT 1', [$requestId]);
        if ($row === null) {
            throw HttpException::notFound('That request does not exist.');
        }
        if ((int) ($row['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the person who made the request can close it.');
        }

        $now = Db::now();
        Db::update('emergency_requests', [
            'status'        => 'fulfilled',
            'fulfilled_at'  => $now,
            'response_note' => mb_substr($note, 0, 500),
            'thank_you'     => mb_substr($thankYou, 0, 1000),
            'updated_at'    => $now,
        ], '`id` = ?', [$requestId]);

        $responderId = $row['responded_by'] !== null ? (int) $row['responded_by'] : 0;
        if ($responderId > 0 && $thankYou !== '') {
            NotificationService::notifyOne(
                $responderId,
                NotificationService::TYPE_SYSTEM,
                'Thank you',
                mb_substr($thankYou, 0, 500),
                ['request_id' => $requestId, 'type' => 'emergency_request']
            );
        }

        Audit::log('emergency.request.fulfil', $userId, 'emergency_request', $requestId, []);

        return ['request_id' => $requestId, 'status' => 'fulfilled'];
    }
    /**
     * The person who raised the alarm, whatever state the alert is in.
     *
     * @return array<string,mixed>
     */
    private static function ownerOf(int $eventId, int $userId): array
    {
        $event = Db::one('SELECT * FROM `emergency_events` WHERE `id` = ? LIMIT 1', [$eventId]);
        if ($event === null) {
            throw HttpException::notFound('That emergency does not exist.');
        }
        if ((int) ($event['user_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('Only the person in trouble can do this.');
        }
        return $event;
    }
    public static function shapePublic(array $row, int $viewerId): array
    {
        $isOwner = (int) ($row['user_id'] ?? 0) === $viewerId;
        return [
            'id'                   => (int) ($row['id'] ?? 0),
            'user_id'              => (int) ($row['user_id'] ?? 0),
            'owner_username'       => $row['owner_username'] ?? null,
            'event_type'           => (string) ($row['event_type'] ?? ''),
            'title'                => (string) ($row['title'] ?? ''),
            'status'               => (string) ($row['status'] ?? ''),
            'approximate_location' => $row['approximate_location'] ?? null,
            'escalation_level'     => (int) ($row['escalation_level'] ?? 0),
            'created_at'           => (string) ($row['created_at'] ?? ''),
            'is_owner'             => $isOwner,
        ];
    }
}
