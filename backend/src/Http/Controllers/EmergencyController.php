<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Schema;
use App\Core\Settings;
use App\Domain\Emergency\EmergencyService;
use App\Domain\Notifications\NotificationService;

/**
 * Emergency SOS Network endpoints.
 *
 * One-tap emergency activation, acknowledgement, responder acceptance,
 * and coordinator dashboard for active emergencies.
 */
final class EmergencyController extends Controller
{
    /**
     * The tables the emergency service needs.
     *
     * An installation that was upgraded by copying the files but without
     * running the installer has none of them. The guard turns the "500,
     * something went wrong" into a sentence that says what to do.
     */
    private const REQUIRED_TABLES = [
        'emergency_events',
        'emergency_deliveries',
        'emergency_requests',
        'emergency_request_items',
    ];

    /** @var array<int,array<int,string>> table => [table, column] */
    private const REQUIRED_COLUMNS = [
        ['emergency_events', 'voice_streaming'],
        ['emergency_events', 'details_source'],
        ['emergency_events', 'details_added_at'],
        ['emergency_audio_streams', 'is_latest'],
    ];

    /**
     * Stop the request when the database is older than the code.
     */
    private function requireSchema(): void
    {
        Schema::guard(self::REQUIRED_TABLES, self::REQUIRED_COLUMNS);
    }

    /* ------------------------------------------------------------------ */
    /* Activation                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/activate - activate an SOS event.
     */
    public function activate(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $this->requireFeature('emergency.sos');

        $data = $this->validate($request, [
            'event_type'     => 'required|string|max:40',
            'title'          => 'nullable|string|max:160',
            'description'    => 'nullable|string|max:1000',
            'latitude'       => 'nullable|numeric',
            'longitude'      => 'nullable|numeric',
            'accuracy_meters'=> 'nullable|integer|min:0|max:10000',
            'address'        => 'nullable|string|max:500',
            'source'         => 'nullable|string|max:24',
            'alert_mode'     => 'nullable|string|max:24',
            'is_test'        => 'nullable|boolean',
            'test_label'     => 'nullable|string|max:80',
            'recipients_audience' => 'nullable|array',
        ]);

        $event = EmergencyService::activate($userId, [
            'event_type'     => (string) $data['event_type'],
            'title'          => $data['title'] ?? '',
            'description'    => $data['description'] ?? '',
            'latitude'       => isset($data['latitude'])  ? (float) $data['latitude']  : null,
            'longitude'      => isset($data['longitude']) ? (float) $data['longitude'] : null,
            'accuracy_meters'=> isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null,
            'address'        => $data['address'] ?? '',
            'source'         => $data['source'] ?? '',
            'alert_mode'     => $data['alert_mode'] ?? '',
            'is_test'        => $data['is_test'] ?? false,
            'test_label'     => $data['test_label'] ?? '',
            'recipients_audience' => $data['recipients_audience'] ?? [],
        ]);

        return ['event' => $event, '_status' => 201];
    }

    /**
     * POST /api/v1/emergency/{eventId}/location - update GPS location.
     */
    public function updateLocation(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $event = EmergencyService::find($eventId, $userId);
        if ($event === null || !$event['is_owner']) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $data = $this->validate($request, [
            'latitude'       => 'required|numeric',
            'longitude'      => 'required|numeric',
            'accuracy_meters'=> 'nullable|integer|min:0|max:10000',
        ]);

        EmergencyService::recordLocation(
            $eventId,
            (float) $data['latitude'],
            (float) $data['longitude'],
            isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null
        );

        return ['updated' => true, 'event_id' => $eventId];
    }

    /**
     * POST /api/v1/emergency/{eventId}/acknowledge - acknowledge an SOS.
     */
    public function acknowledge(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'ack_type' => 'required|string|max:32',
            'note'     => 'nullable|string|max:500',
        ]);

        $result = EmergencyService::acknowledge(
            $eventId,
            $userId,
            (string) $data['ack_type'],
            (string) ($data['note'] ?? '')
        );

        return $result;
    }

    /**
     * POST /api/v1/emergency/{eventId}/cancel - cancel an SOS (owner only).
     */
    public function cancel(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $result = EmergencyService::cancel($eventId, $userId);

        return $result;
    }

    /**
     * GET /api/v1/emergency/{eventId} - get an emergency event.
     */
    public function show(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        // The app of the person in trouble polls this endpoint, so it is
        // also the moment to move the escalation forward - the host does
        // not need a long running worker for that.
        EmergencyService::checkEscalation($eventId);

        $event = EmergencyService::find($eventId, $userId);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        return [
            'event'  => $event,
            'ladder' => EmergencyService::ladderState($eventId),
            'voice'  => EmergencyService::voiceState($eventId, $userId),
        ];
    }

    /**
     * GET /api/v1/emergency/types - the catalogue of emergencies.
     */
    public function types(Request $request): array
    {
        $this->requireSchema();

        return ['types' => EmergencyService::types()];
    }

    /**
     * POST /api/v1/emergency/{eventId}/details - add details after the SOS.
     */
    public function updateDetails(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'event_type'     => 'nullable|string|max:40',
            'title'          => 'nullable|string|max:160',
            'description'    => 'nullable|string|max:1000',
            'address'        => 'nullable|string|max:500',
            'latitude'       => 'nullable|numeric',
            'longitude'      => 'nullable|numeric',
            'accuracy_meters'=> 'nullable|integer|min:0|max:10000',
            'source'         => 'nullable|string|max:24',
        ]);

        $event = EmergencyService::addDetails($eventId, $userId, [
            'event_type'     => $data['event_type'] ?? null,
            'title'          => $data['title'] ?? null,
            'description'    => $data['description'] ?? null,
            'address'        => $data['address'] ?? null,
            'latitude'       => isset($data['latitude'])  ? (float) $data['latitude']  : null,
            'longitude'      => isset($data['longitude']) ? (float) $data['longitude'] : null,
            'accuracy_meters'=> isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null,
            'source'         => $data['source'] ?? 'text',
        ]);

        return ['event' => $event];
    }

    /**
     * GET /api/v1/emergency/{eventId}/ladder - which layers have been told.
     */
    public function ladder(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        if (EmergencyService::find($eventId, $userId) === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        return ['ladder' => EmergencyService::ladderState($eventId)];
    }

    /**
     * GET /api/v1/emergency/{eventId}/deliveries - who was told, and how.
     */
    public function deliveries(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        return ['deliveries' => EmergencyService::deliveries($eventId, $userId)];
    }

    /* ------------------------------------------------------------------ */
    /* The live voice                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/{eventId}/voice/start - the voice is running.
     */
    public function startVoice(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        return ['voice' => EmergencyService::startVoice($eventId, $userId)];
    }

    /**
     * POST /api/v1/emergency/{eventId}/voice - one chunk of the live voice.
     */
    public function voiceChunk(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'media_id'         => 'required|integer|min:1',
            'duration_seconds' => 'nullable|integer|min:0|max:600',
        ]);

        return ['voice' => EmergencyService::addVoiceChunk(
            $eventId,
            $userId,
            (int) $data['media_id'],
            isset($data['duration_seconds']) ? (int) $data['duration_seconds'] : 0
        )];
    }

    /**
     * POST /api/v1/emergency/{eventId}/voice/stop - the voice has stopped.
     */
    public function stopVoice(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        return ['voice' => EmergencyService::stopVoice($eventId, $userId)];
    }

    /**
     * GET /api/v1/emergency/{eventId}/voice - the state of the live voice.
     */
    public function voice(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        return ['voice' => EmergencyService::voiceState($eventId, $userId)];
    }

    /* ------------------------------------------------------------------ */
    /* A request for specific items                                         */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/requests - ask for something specific.
     */
    public function createRequest(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();

        $data = $this->validate($request, [
            'category'        => 'required|string|max:40',
            'title'           => 'required|string|max:160',
            'details'         => 'required|string|max:2000',
            'urgency'         => 'nullable|string|max:16',
            'items'           => 'nullable|array',
            'latitude'        => 'nullable|numeric',
            'longitude'       => 'nullable|numeric',
            'address'         => 'nullable|string|max:500',
            'contact_phone'   => 'nullable|string|max:32',
            'needed_by'       => 'nullable|string|max:40',
            'notify_contacts' => 'nullable|boolean',
            'visibility'      => 'nullable|string|max:16',
            'audience'        => 'nullable|string|max:24',
            'is_anonymous'    => 'nullable|boolean',
            'media_id'        => 'nullable|integer|min:1',
        ]);

        $request_row = EmergencyService::createRequest($userId, [
            'category'        => (string) $data['category'],
            'title'           => (string) $data['title'],
            'details'         => (string) $data['details'],
            'urgency'         => $data['urgency'] ?? 'normal',
            'items'           => $data['items'] ?? [],
            'latitude'        => isset($data['latitude'])  ? (float) $data['latitude']  : null,
            'longitude'       => isset($data['longitude']) ? (float) $data['longitude'] : null,
            'address'         => $data['address'] ?? '',
            'contact_phone'   => $data['contact_phone'] ?? '',
            'needed_by'       => $data['needed_by'] ?? '',
            'notify_contacts' => $data['notify_contacts'] ?? false,
            'visibility'      => $data['visibility'] ?? 'private',
            'audience'        => $data['audience'] ?? 'contacts',
            'is_anonymous'    => $data['is_anonymous'] ?? false,
            'media_id'        => $data['media_id'] ?? null,
        ]);

        return ['request' => $request_row, '_status' => 201];
    }

    /**
     * GET /api/v1/emergency/requests - the requests of the signed-in user.
     */
    public function listRequests(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $items = EmergencyService::listRequests($userId, $limit, $offset);

        return $this->collection($items, count($items), $limit, $offset);
    }

    /**
     * GET /api/v1/emergency/requests/nearby - the open requests of the area.
     */
    public function nearbyRequests(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $items = EmergencyService::listNearbyRequests($userId, $limit, $offset);

        return $this->collection($items, count($items), $limit, $offset);
    }

    /**
     * GET /api/v1/emergency/requests/{requestId} - one request.
     */
    public function showRequest(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $requestId = (int) ($params['requestId'] ?? 0);

        $row = EmergencyService::findRequest($requestId, $userId);
        if ($row === null) {
            throw HttpException::notFound('That request does not exist.');
        }

        return ['request' => $row];
    }

    /**
     * POST /api/v1/emergency/requests/{requestId}/respond - answer a request.
     */
    public function respondRequest(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $requestId = (int) ($params['requestId'] ?? 0);

        $data = $this->validate($request, [
            'action' => 'required|string|in:accept,fulfil,decline,cancel',
            'note'   => 'nullable|string|max:500',
        ]);

        return EmergencyService::respondToRequest(
            $requestId,
            $userId,
            (string) $data['action'],
            (string) ($data['note'] ?? '')
        );
    }

    /**
     * GET /api/v1/emergency/active - list active emergencies (coordinator dashboard).
     */
    public function active(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = EmergencyService::listActive($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * GET /api/v1/emergency/mine - list the user's own emergencies.
     */
    public function mine(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = EmergencyService::listForUser($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /* ------------------------------------------------------------------ */
    /* Emergency Contacts                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/emergency/contacts - list the user's emergency contacts.
     */
    public function contacts(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();

        $rows = Db::all(
            'SELECT * FROM `emergency_contacts`
             WHERE `user_id` = ? AND `is_active` = 1
             ORDER BY `priority` ASC',
            [$userId]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'               => (int) ($row['id'] ?? 0),
                'contact_user_id'  => $row['contact_user_id'] !== null ? (int) $row['contact_user_id'] : null,
                'name'             => (string) ($row['name'] ?? ''),
                'phone'            => $row['phone'] ?? null,
                'email'            => $row['email'] ?? null,
                'category'         => (string) ($row['category'] ?? 'family'),
                'priority'         => (int) ($row['priority'] ?? 100),
                'notify_push'      => (bool) ($row['notify_push'] ?? true),
                'notify_in_app'    => (bool) ($row['notify_in_app'] ?? true),
                'created_at'       => (string) ($row['created_at'] ?? ''),
            ];
        }

        return ['contacts' => $items];
    }

    /**
     * POST /api/v1/emergency/contacts - add an emergency contact.
     */
    public function addContact(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();

        $data = $this->validate($request, [
            'name'           => 'required|string|max:120',
            'phone'          => 'nullable|string|max:32',
            'email'          => 'nullable|string|max:190',
            'category'       => 'nullable|string|max:32',
            'priority'       => 'nullable|integer|min:1|max:1000',
            'notify_push'    => 'nullable|boolean',
            'notify_in_app'  => 'nullable|boolean',
        ]);

        $row = [
            'user_id'        => $userId,
            'name'           => (string) $data['name'],
            'phone'          => $data['phone'] ?? null,
            'email'          => $data['email'] ?? null,
            'category'       => (string) ($data['category'] ?? 'family'),
            'priority'       => isset($data['priority']) ? (int) $data['priority'] : 100,
            'notify_push'    => isset($data['notify_push']) ? ($this->toBool($data['notify_push']) ? 1 : 0) : 1,
            'notify_in_app'  => isset($data['notify_in_app']) ? ($this->toBool($data['notify_in_app']) ? 1 : 0) : 1,
            'created_at'     => Db::now(),
            'updated_at'     => Db::now(),
        ];

        // If a phone/email matches a registered user, link the contact_user_id.
        if ($row['phone'] !== null || $row['email'] !== null) {
            $conditions = [];
            $params = [];
            if ($row['phone'] !== null) {
                $conditions[] = '`phone` = ?';
                $params[] = $row['phone'];
            }
            if ($row['email'] !== null) {
                $conditions[] = '`email` = ?';
                $params[] = $row['email'];
            }
            if ($conditions !== []) {
                $match = Db::one('SELECT `id` FROM `users` WHERE ' . implode(' OR ', $conditions) . ' AND `deleted_at` IS NULL LIMIT 1', $params);
                if ($match !== null) {
                    $row['contact_user_id'] = (int) $match['id'];
                }
            }
        }

        $id = Db::insert('emergency_contacts', $row);
        $row['id'] = $id;

        return ['contact' => $row, '_status' => 201];
    }

    /**
     * DELETE /api/v1/emergency/contacts/{contactId} - remove an emergency contact.
     */
    public function removeContact(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $contactId = (int) ($params['contactId'] ?? 0);

        Db::update('emergency_contacts', ['is_active' => 0, 'updated_at' => Db::now()],
            '`id` = ? AND `user_id` = ?', [$contactId, $userId]);

        return ['removed' => true, 'contact_id' => $contactId];
    }

    /* ------------------------------------------------------------------ */
    /* Responder system                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/{eventId}/responders/invite - invite volunteers.
     */
    public function inviteResponders(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $event = EmergencyService::find($eventId, $userId);
        if ($event === null || !$event['is_owner']) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $result = EmergencyService::inviteResponders($eventId);

        return $result;
    }

    /**
     * POST /api/v1/emergency/responders/{responderId}/accept - accept a responder invitation.
     */
    public function acceptResponse(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $responderId = (int) ($params['responderId'] ?? 0);

        $result = EmergencyService::acceptResponse($responderId, $userId);

        return $result;
    }

    /**
     * GET /api/v1/emergency/{eventId}/responders - list responders for an event.
     */
    public function responders(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $event = EmergencyService::find($eventId, $userId);
        if ($event === null) {
            throw HttpException::notFound('Emergency event not found.');
        }

        $rows = Db::all(
            'SELECT er.*, u.`username`, p.`display_name`
             FROM `emergency_responders` er
             JOIN `users` u ON u.`id` = er.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = er.`user_id`
             WHERE er.`event_id` = ?
             ORDER BY er.`created_at` ASC',
            [$eventId]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'             => (int) ($row['id'] ?? 0),
                'user_id'        => (int) ($row['user_id'] ?? 0),
                'username'       => $row['username'] ?? null,
                'display_name'   => $row['display_name'] ?? null,
                'volunteer_type' => (string) ($row['volunteer_type'] ?? ''),
                'status'         => (string) ($row['status'] ?? ''),
                'distance_meters'=> $row['distance_meters'] !== null ? (int) $row['distance_meters'] : null,
                'direction'      => $row['direction'] ?? null,
                'accepted_at'    => $row['accepted_at'] ?? null,
                'arrived_at'     => $row['arrived_at'] ?? null,
                'created_at'     => (string) ($row['created_at'] ?? ''),
            ];
        }

        return ['responders' => $items];
    }

    /* ------------------------------------------------------------------ */
    /* Volunteers                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/volunteers/register - register as a volunteer responder.
     */
    public function registerVolunteer(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();

        $data = $this->validate($request, [
            'volunteer_type' => 'required|string|max:40',
            'certification'  => 'nullable|string|max:160',
            'max_radius_km'  => 'nullable|integer|min:1|max:100',
        ]);

        if (!in_array((string) $data['volunteer_type'], EmergencyService::VOLUNTEER_TYPES, true)) {
            throw HttpException::validation(['volunteer_type' => 'Invalid volunteer type.']);
        }

        $existing = Db::one('SELECT `id` FROM `emergency_volunteers` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($existing !== null) {
            throw HttpException::badRequest('You are already registered as an emergency volunteer.');
        }

        $volunteerId = Db::insert('emergency_volunteers', [
            'user_id'            => $userId,
            'volunteer_type'     => (string) $data['volunteer_type'],
            'certification'      => $data['certification'] ?? null,
            'is_verified'        => 0,
            'is_active'          => 1,
            'max_radius_km'      => isset($data['max_radius_km']) ? (int) $data['max_radius_km'] : 5,
            'reputation_score'   => 5.00,
            'total_responses'    => 0,
            'successful_responses' => 0,
            'created_at'         => Db::now(),
            'updated_at'         => Db::now(),
        ]);

        return ['registered' => true, 'id' => $volunteerId, '_status' => 201];
    }

    /**
     * GET /api/v1/emergency/volunteers - list available volunteers near an event.
     */
    public function volunteers(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = $request->query('event_id') !== null ? (int) $request->query('event_id') : 0;

        $rows = Db::all(
            'SELECT ev.*, u.`username`, p.`display_name`
             FROM `emergency_volunteers` ev
             JOIN `users` u ON u.`id` = ev.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = ev.`user_id`
             WHERE ev.`is_active` = 1 AND ev.`is_verified` = 1 AND u.`deleted_at` IS NULL
             ORDER BY ev.`reputation_score` DESC
             LIMIT 50'
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'               => (int) ($row['id'] ?? 0),
                'user_id'          => (int) ($row['user_id'] ?? 0),
                'username'         => $row['username'] ?? null,
                'display_name'     => $row['display_name'] ?? null,
                'volunteer_type'   => (string) ($row['volunteer_type'] ?? ''),
                'is_verified'      => (bool) ($row['is_verified'] ?? false),
                'is_on_duty'       => (int) ($row['is_on_duty'] ?? 0) === 1,
                'service_area'     => $row['service_area'] ?? null,
                'handled_types'    => self::splitList($row['handled_types'] ?? null),
                'reputation_score' => (float) ($row['reputation_score'] ?? 5.0),
                'total_responses'  => (int) ($row['total_responses'] ?? 0),
                'successful_responses' => (int) ($row['successful_responses'] ?? 0),
                'max_radius_km'    => (int) ($row['max_radius_km'] ?? 5),
                'is_me'            => (int) ($row['user_id'] ?? 0) === $userId,
            ];
        }

        // The record of the signed-in user: the duty switch belongs to it.
        $mine = null;
        $own = Db::one('SELECT * FROM `emergency_volunteers` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($own !== null) {
            $mine = [
                'id'               => (int) ($own['id'] ?? 0),
                'volunteer_type'   => (string) ($own['volunteer_type'] ?? ''),
                'is_verified'      => (bool) ($own['is_verified'] ?? false),
                'is_on_duty'       => (int) ($own['is_on_duty'] ?? 0) === 1,
                'service_area'     => $own['service_area'] ?? null,
                'handled_types'    => self::splitList($own['handled_types'] ?? null),
                'latitude'         => $own['latitude'] !== null ? (float) $own['latitude'] : null,
                'longitude'        => $own['longitude'] !== null ? (float) $own['longitude'] : null,
                'max_radius_km'    => (int) ($own['max_radius_km'] ?? 5),
                'reputation_score' => (float) ($own['reputation_score'] ?? 5.0),
                'total_responses'  => (int) ($own['total_responses'] ?? 0),
                'availability_updated_at' => $own['availability_updated_at'] ?? null,
            ];
        }

        return ['volunteers' => $items, 'me' => $mine];
    }

    /**
     * A comma separated list, as an array of clean strings.
     *
     * @return array<int,string>
     */
    private static function splitList(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The answer of a recipient                                         */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/emergency/{eventId}/respond - I am coming, I cannot
     * help, or I am calling them.
     */
    public function respond(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'action'      => 'required|string|in:responding,cannot_help,call',
            'note'        => 'nullable|string|max:500',
            'eta_minutes' => 'nullable|integer|min:0|max:1440',
        ]);

        return EmergencyService::respondToEvent(
            $eventId,
            $userId,
            (string) $data['action'],
            (string) ($data['note'] ?? ''),
            isset($data['eta_minutes']) ? (int) $data['eta_minutes'] : null
        );
    }

    /**
     * POST /api/v1/emergency/{eventId}/status - on the way, at the place,
     * or standing down.
     */
    public function responderStatus(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'status'      => 'required|string|in:accepted,en_route,on_scene,stood_down',
            'eta_minutes' => 'nullable|integer|min:0|max:1440',
        ]);

        return EmergencyService::updateResponderStatus(
            $eventId,
            $userId,
            (string) $data['status'],
            isset($data['eta_minutes']) ? (int) $data['eta_minutes'] : null
        );
    }

    /**
     * POST /api/v1/emergency/{eventId}/share-location - the responder says
     * where they are.
     */
    public function shareLocation(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'latitude'       => 'required|numeric',
            'longitude'      => 'required|numeric',
            'accuracy_meters'=> 'nullable|integer|min:0|max:10000',
        ]);

        return EmergencyService::shareResponderLocation(
            $eventId,
            $userId,
            (float) $data['latitude'],
            (float) $data['longitude'],
            isset($data['accuracy_meters']) ? (int) $data['accuracy_meters'] : null
        );
    }

    /**
     * POST /api/v1/emergency/{eventId}/resolve - the person says that it
     * is over.
     */
    public function resolve(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'note' => 'nullable|string|max:1000',
        ]);

        return EmergencyService::resolveEvent($eventId, $userId, (string) ($data['note'] ?? ''));
    }

    /**
     * POST /api/v1/emergency/{eventId}/false-alarm - the alert was a
     * mistake.
     */
    public function falseAlarm(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $eventId = (int) ($params['eventId'] ?? 0);

        $data = $this->validate($request, [
            'note' => 'nullable|string|max:1000',
        ]);

        return EmergencyService::reportFalseAlarm($eventId, $userId, (string) ($data['note'] ?? ''));
    }

    /**
     * GET /api/v1/emergency/thread/{conversationId} - the emergency that
     * belongs to a conversation, so the chat can pin the alert to the top
     * of the rescue thread.
     */
    public function thread(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $conversationId = (int) ($params['conversationId'] ?? 0);

        $event = EmergencyService::findByConversation($conversationId, $userId);

        // Most conversations carry no emergency. The answer is an empty
        // one and not an error: the chat asks this on every conversation
        // it opens, and a 404 would fill the log with noise.
        return ['event' => $event, 'has_emergency' => $event !== null];
    }

    /**
     * GET /api/v1/emergency/coverage - how many people are around to
     * answer, before it is needed.
     */
    public function coverage(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $latitude = $request->query('latitude');
        $longitude = $request->query('longitude');

        return [
            'coverage' => EmergencyService::coverage(
                $userId,
                $latitude !== null && $latitude !== '' ? (float) $latitude : null,
                $longitude !== null && $longitude !== '' ? (float) $longitude : null
            ),
        ];
    }

    /**
     * GET /api/v1/emergency/directory - the working numbers of the area.
     */
    public function directory(Request $request): array
    {
        $this->requireSchema();

        $area = (string) $request->query('area', '');
        $items = EmergencyService::directory($area, 100);

        return ['directory' => $items, 'count' => count($items)];
    }

    /**
     * POST /api/v1/emergency/directory/{id}/report - this number did not
     * work.
     */
    public function reportDirectory(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $id = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'reason' => 'nullable|string|max:255',
        ]);

        return EmergencyService::reportDirectoryEntry($id, $userId, (string) ($data['reason'] ?? ''));
    }

    /**
     * POST /api/v1/emergency/volunteers/duty - the responder goes on and
     * off duty, and says where they are.
     */
    public function volunteerDuty(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();

        $data = $this->validate($request, [
            'is_on_duty'     => 'nullable|boolean',
            'latitude'       => 'nullable|numeric',
            'longitude'      => 'nullable|numeric',
            'service_area'   => 'nullable|string|max:120',
            'handled_types'  => 'nullable|array',
        ]);

        return EmergencyService::setVolunteerAvailability(
            $userId,
            array_key_exists('is_on_duty', $data) ? self::toBool($data['is_on_duty']) : true,
            isset($data['latitude']) && $data['latitude'] !== '' ? (float) $data['latitude'] : null,
            isset($data['longitude']) && $data['longitude'] !== '' ? (float) $data['longitude'] : null,
            (string) ($data['service_area'] ?? ''),
            is_array($data['handled_types'] ?? null) ? $data['handled_types'] : []
        );
    }

    /**
     * GET /api/v1/emergency/volunteers/nearby - the responders around a
     * place.
     */
    public function nearbyVolunteers(Request $request): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $latitude = $request->query('latitude');
        $longitude = $request->query('longitude');

        if ($latitude === null || $latitude === '' || $longitude === null || $longitude === '') {
            throw HttpException::validation(['latitude' => 'A map position is needed to look around.']);
        }

        $radiusKm = (int) Settings::settingInt('emergency.responder_radius_km', $userId, 1);
        $items = EmergencyService::nearbyVolunteers((float) $latitude, (float) $longitude, $radiusKm, 100);

        return ['volunteers' => $items, 'radius_km' => $radiusKm, 'count' => count($items)];
    }

    /**
     * POST /api/v1/emergency/requests/{requestId}/contribute - a responder
     * helps with coins.
     */
    public function contributeToRequest(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $requestId = (int) ($params['requestId'] ?? 0);

        $data = $this->validate($request, [
            'amount_units' => 'required|integer|min:1|max:100000000',
            'note'         => 'nullable|string|max:200',
        ]);

        return EmergencyService::contributeToRequest(
            $requestId,
            $userId,
            (int) $data['amount_units'],
            (string) ($data['note'] ?? '')
        );
    }

    /**
     * POST /api/v1/emergency/requests/{requestId}/fulfil - the requester
     * closes the request and says thank you.
     */
    public function fulfilRequest(Request $request, array $params): array
    {
        $this->requireSchema();

        $userId = $this->userId();
        $requestId = (int) ($params['requestId'] ?? 0);

        $data = $this->validate($request, [
            'note'      => 'nullable|string|max:500',
            'thank_you' => 'nullable|string|max:1000',
        ]);

        return EmergencyService::fulfilRequest(
            $requestId,
            $userId,
            (string) ($data['note'] ?? ''),
            (string) ($data['thank_you'] ?? '')
        );
    }
    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value !== 0;
        }
        $s = strtolower(trim((string) $value));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }
}
