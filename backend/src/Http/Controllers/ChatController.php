<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Chat\ConversationService;
use App\Domain\Chat\MessageService;
use App\Domain\Chat\PresenceService;
use App\Domain\Chat\ReceiptService;
use App\Domain\Chat\SearchService;
use App\Domain\Media\MediaService;

/**
 * Chat endpoints: conversations, messages, receipts, drafts and search.
 *
 * Every endpoint re-checks the membership of the caller - the route options
 * only guarantee that the caller is signed in.
 */
final class ChatController extends Controller
{
    /* ------------------------------------------------------------------ */
    /* Conversations                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/conversations
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        $archived = $this->archivedFilter($request);
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 50, 100);

        $items = ConversationService::listForUser($userId, $archived, $limit, $offset);
        $total = ConversationService::countForUser($userId, $archived);

        return $this->collection($items, $total, $limit, $offset, ['archived' => $archived]);
    }

    /**
     * POST /api/v1/conversations - open a direct chat or create a group.
     */
    public function store(Request $request): array
    {
        $userId = $this->userId();
        $type = strtolower(trim((string) $request->input('type', ConversationService::TYPE_DIRECT)));

        if ($type === ConversationService::TYPE_GROUP) {
            $this->requireFeature('groups.create');
            $data = $this->validate($request, [
                'title' => 'required|string|max:120',
            ]);

            $memberIds = $request->input('member_ids', []);
            if (is_string($memberIds)) {
                $memberIds = array_filter(array_map('trim', explode(',', $memberIds)), static fn ($v): bool => $v !== '');
            }
            if (!is_array($memberIds)) {
                throw HttpException::validation(['member_ids' => 'Send the members as a list of user ids.']);
            }

            $conversation = ConversationService::createGroup(
                $userId,
                (string) $data['title'],
                $memberIds
            );
        } else {
            $data = $this->validate($request, [
                'user_id'  => 'nullable|integer',
                'username' => 'nullable|string|max:190',
            ]);

            // Accept either a numeric user_id or a username/email string.
            $targetId = null;
            if (!empty($data['user_id'])) {
                $targetId = (int) $data['user_id'];
            } elseif (!empty($data['username'])) {
                $identifier = trim((string) $data['username']);
                $row = Db::one(
                    'SELECT `id` FROM `users` WHERE (`username` = ? OR `email` = ?) AND `deleted_at` IS NULL LIMIT 1',
                    [$identifier, $identifier]
                );
                if ($row === null) {
                    throw HttpException::notFound('No user found with that username or email.');
                }
                $targetId = (int) $row['id'];
            } else {
                throw HttpException::validation(['user_id' => 'Provide a user_id or username.']);
            }

            $conversation = ConversationService::findOrCreateDirect($userId, $targetId);
        }

        $conversation = ConversationService::details((int) $conversation['id'], $userId);
        // The endpoint spec documents 201 for a creation.
        $conversation['_status'] = 201;

        return $conversation;
    }

    /**
     * GET /api/v1/conversations/{id}
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);

        return ConversationService::details($conversationId, $userId);
    }

    /**
     * PATCH /api/v1/conversations/{id}
     */
    public function update(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $changes = [];
        if ($request->input('title') !== null) {
            $changes['title'] = (string) $request->input('title');
        }
        if ($request->input('pinned') !== null) {
            $this->requireFeature('chat.pinned_chats');
            $changes['pinned'] = $this->toBool($request->input('pinned'));
        }
        if ($request->input('archived') !== null) {
            $this->requireFeature('chat.archive');
            $changes['archived'] = $this->toBool($request->input('archived'));
        }
        if ($request->input('muted') !== null) {
            $this->requireFeature('chat.mute');
            $changes['muted'] = $this->toBool($request->input('muted'));
        }
        if ($request->input('notification_level') !== null) {
            $this->requireFeature('chat.mute');
            $changes['notification_level'] = strtolower(trim((string) $request->input('notification_level')));
        }

        if ($changes === []) {
            throw HttpException::validation(['body' => 'Send title, pinned, archived, muted or notification_level.']);
        }

        return ConversationService::update($conversationId, $userId, $changes);
    }

    /**
     * POST /api/v1/conversations/{id}/pin - pin or unpin the conversation.
     *
     * Pinning is per member: the same conversation can be pinned by one
     * person and not by another.
     */
    public function pinConversation(Request $request, array $params): array
    {
        $this->requireFeature('chat.pinned_chats');
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $pinned = $request->input('pinned');
        if ($pinned === null) {
            throw HttpException::validation(['pinned' => 'Send pinned: true or pinned: false.']);
        }

        return ConversationService::update($conversationId, $userId, ['pinned' => $this->toBool($pinned)]);
    }

    /**
     * POST /api/v1/conversations/{id}/archive - archive or restore the chat.
     */
    public function archiveConversation(Request $request, array $params): array
    {
        $this->requireFeature('chat.archive');
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $archived = $request->input('archived');
        if ($archived === null) {
            throw HttpException::validation(['archived' => 'Send archived: true or archived: false.']);
        }

        return ConversationService::update($conversationId, $userId, ['archived' => $this->toBool($archived)]);
    }

    /**
     * POST /api/v1/conversations/{id}/mute - mute or unmute the chat.
     */
    public function muteConversation(Request $request, array $params): array
    {
        $this->requireFeature('chat.mute');
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $changes = [];
        $muted = $request->input('muted');
        if ($muted !== null) {
            $changes['muted'] = $this->toBool($muted);
        }
        $level = $request->input('notification_level');
        if ($level !== null) {
            $changes['notification_level'] = strtolower(trim((string) $level));
        }
        if ($changes === []) {
            throw HttpException::validation(['muted' => 'Send muted or notification_level.']);
        }

        return ConversationService::update($conversationId, $userId, $changes);
    }

    /**
     * DELETE /api/v1/conversations/{id} - leave the conversation.
     */
    public function destroy(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);
        ConversationService::leave($conversationId, $userId);
        // Nobody is typing in a chat the caller just left.
        PresenceService::clear($conversationId);

        return ['left' => true, 'conversation_id' => $conversationId];
    }

    /* ------------------------------------------------------------------ */
    /* Messages                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/conversations/{id}/messages - poll for new messages.
     */
    public function messages(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $sinceId = $this->sinceId($request);
        $beforeId = $this->beforeId($request);
        $limit = $this->messageLimit($request, $userId);

        $result = MessageService::listForConversation($conversationId, $sinceId, $limit, $this->userId(), $beforeId);

        return $this->cursor($result['items'], $result['last_id']);
    }

    /**
     * POST /api/v1/conversations/{id}/messages - send a message.
     */
    public function sendMessage(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $input = $request->all();
        $type = strtolower(trim((string) ($input['type'] ?? MessageService::TYPE_TEXT)));

        if (in_array($type, [MessageService::TYPE_IMAGE, MessageService::TYPE_VIDEO, MessageService::TYPE_AUDIO, MessageService::TYPE_FILE], true)) {
            $this->requireFeature('chat.media');
        }
        if ($type === MessageService::TYPE_VOICE) {
            $this->requireFeature('chat.voice_notes');
        }
        if (!empty($input['reply_to_id'])) {
            $this->requireFeature('chat.replies');
        }
        if ($this->toBool($input['e2e'] ?? false)) {
            $this->requireFeature('chat.e2e');
        }

        $message = MessageService::send($conversationId, $userId, $input);

        // The origin module may find a text that closely matches an existing
        // one; the client asks the sender to rephrase or to quote it.
        $warning = MessageService::similarityWarning(
            $userId,
            isset($input['body']) && is_string($input['body']) ? $input['body'] : null,
            (int) $message['id']
        );

        return ['message' => $message, 'similarity_warning' => $warning, '_status' => 201];
    }

    /**
     * PATCH /api/v1/messages/{messageId} - edit your own message.
     */
    public function editMessage(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);

        return ['message' => MessageService::edit($messageId, $userId, $request->all())];
    }

    /**
     * DELETE /api/v1/messages/{messageId} - delete your own message.
     */
    public function deleteMessage(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        MessageService::softDelete($messageId, $userId);

        return ['deleted' => true, 'message_id' => $messageId];
    }

    /**
     * POST /api/v1/messages/{messageId}/delete-for-everyone
     */
    public function deleteForEveryone(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);

        return ['message' => MessageService::deleteForEveryone($messageId, $userId)];
    }

    /**
     * POST /api/v1/messages/{messageId}/reactions - add or remove a reaction.
     */
    public function react(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);

        $data = $this->validate($request, [
            'reaction' => 'required|string|max:16',
        ]);

        $reactions = MessageService::toggleReaction($messageId, $userId, (string) $data['reaction']);

        return ['message_id' => $messageId, 'reactions' => $reactions];
    }

    /**
     * DELETE /api/v1/messages/{messageId}/reactions
     */
    public function unreact(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);

        $reactions = MessageService::removeReaction($messageId, $userId);

        return ['message_id' => $messageId, 'reactions' => $reactions];
    }

    /**
     * POST /api/v1/messages/{messageId}/star
     */
    public function star(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        MessageService::star($messageId, $userId);

        return ['starred' => true, 'message_id' => $messageId];
    }

    /**
     * DELETE /api/v1/messages/{messageId}/star
     */
    public function unstar(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        MessageService::unstar($messageId, $userId);

        return ['starred' => false, 'message_id' => $messageId];
    }

    /**
     * POST /api/v1/messages/{messageId}/pin
     */
    public function pin(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        MessageService::pin($messageId, $userId);

        return ['pinned' => true, 'message_id' => $messageId];
    }

    /**
     * DELETE /api/v1/messages/{messageId}/pin
     */
    public function unpin(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);

        $message = MessageService::findOrFail($messageId, $this->userId());
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        MessageService::unpin($messageId, $userId);

        return ['pinned' => false, 'message_id' => $messageId];
    }

    /**
     * POST /api/v1/conversations/{id}/read - mark the chat as read.
     */
    public function markRead(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $messageId = $request->input('message_id') !== null
            ? (int) $request->input('message_id')
            : null;

        $counts = ReceiptService::markRead($conversationId, $userId, $messageId);

        return [
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'receipts' => $counts,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Presence                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/conversations/{id}/typing
     */
    public function typing(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $typing = $this->toBool($request->input('typing', false));
        $user = Auth::user();
        $name = (string) ($user['profile']['name'] ?? '');

        PresenceService::setTyping($conversationId, $userId, $typing, $name);

        return [
            'typing' => $typing,
            'expires_in' => PresenceService::TYPING_TTL_SECONDS,
        ];
    }

    /**
     * GET /api/v1/conversations/{id}/typing - who is typing right now.
     */
    public function typingUsers(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        return ['typing' => PresenceService::typingUsers($conversationId, $userId)];
    }

    /* ------------------------------------------------------------------ */
    /* Search                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/messages/search
     */
    public function searchMessages(Request $request): array
    {
        $userId = $this->userId();
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            throw HttpException::validation(['q' => 'Type something to search for.']);
        }
        if (mb_strlen($query) < 2) {
            throw HttpException::validation(['q' => 'Type at least 2 characters.']);
        }

        $conversationId = $request->query('conversation_id') !== null
            ? $request->intQuery('conversation_id', 0)
            : null;
        if ($conversationId !== null && $conversationId > 0) {
            ConversationService::assertMember($conversationId, $userId);
        }

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $items = SearchService::search($userId, $query, $conversationId, $limit, $offset);
        $total = SearchService::count($userId, $query, $conversationId);

        return $this->collection($items, $total, $limit, $offset, ['query' => $query]);
    }

    /**
     * GET /api/v1/messages/starred
     */
    public function starredMessages(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $items = SearchService::starred($userId, $limit, $offset);
        $total = SearchService::starredCount($userId);

        return $this->collection($items, $total, $limit, $offset);
    }

    /**
     * GET /api/v1/messages/{messageId}/thread
     */
    public function threadMessages(Request $request, array $params): array
    {
        $userId = $this->userId();
        $messageId = (int) ($params['messageId'] ?? 0);
        if ($messageId <= 0) {
            throw HttpException::notFound('That message does not exist.');
        }
        $message = MessageService::findOrFail($messageId, $this->userId());
        $conversationId = (int) $message['conversation_id'];
        ConversationService::assertMember($conversationId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $items = MessageService::getThread($messageId, $limit, $this->userId());

        return $this->collection($items, count($items), $limit, $offset);
    }

    /* ------------------------------------------------------------------ */
    /* Export, drafts, scheduled messages and media                          */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/conversations/{id}/export - the transcript as JSON.
     */
    public function export(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $conversation = ConversationService::details($conversationId, $userId);
        $messages = MessageService::exportTranscript($conversationId, 5000, $this->userId());

        return [
            'conversation' => $conversation,
            'messages' => $messages,
            'message_count' => count($messages),
            'truncated' => count($messages) >= 5000,
            'exported_at' => Db::now(),
        ];
    }

    /**
     * GET /api/v1/conversations/{id}/draft
     */
    public function getDraft(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $draft = Db::one(
            'SELECT `body`, `updated_at` FROM `message_drafts` WHERE `user_id` = ? AND `conversation_id` = ? LIMIT 1',
            [$userId, $conversationId]
        );

        return ['draft' => $draft === null ? null : [
            'body' => (string) ($draft['body'] ?? ''),
            'updated_at' => (string) $draft['updated_at'],
        ]];
    }

    /**
     * PUT /api/v1/conversations/{id}/draft
     */
    public function putDraft(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $data = $this->validate($request, [
            'body' => 'required|string|max:4096',
        ]);
        $body = (string) $data['body'];

        if (trim($body) === '') {
            Db::delete('message_drafts', '`user_id` = ? AND `conversation_id` = ?', [$userId, $conversationId]);
            return ['draft' => null];
        }

        $now = Db::now();
        $existing = Db::one(
            'SELECT `id` FROM `message_drafts` WHERE `user_id` = ? AND `conversation_id` = ? LIMIT 1',
            [$userId, $conversationId]
        );
        if ($existing === null) {
            Db::insert('message_drafts', [
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'body' => $body,
                'updated_at' => $now,
            ]);
        } else {
            Db::update(
                'message_drafts',
                ['body' => $body, 'updated_at' => $now],
                '`id` = ?',
                [(int) $existing['id']]
            );
        }

        return ['draft' => [
            'body' => $body,
            'updated_at' => $now,
        ]];
    }

    /**
     * DELETE /api/v1/conversations/{id}/draft
     */
    public function deleteDraft(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        Db::delete('message_drafts', '`user_id` = ? AND `conversation_id` = ?', [$userId, $conversationId]);

        return ['draft' => null];
    }

    /**
     * GET /api/v1/conversations/{id}/scheduled-messages
     */
    public function listScheduled(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $items = Db::all(
            'SELECT * FROM `scheduled_messages`
             WHERE `user_id` = ? AND `conversation_id` = ? AND `status` = ?
             ORDER BY `send_at` ASC LIMIT ?',
            [$userId, $conversationId, 'pending', 100]
        );

        return ['items' => array_map(static fn (array $row): array => self::shapeScheduled($row), $items)];
    }

    /**
     * POST /api/v1/conversations/{id}/scheduled-messages
     */
    public function createScheduled(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $data = $this->validate($request, [
            'body' => 'required|string|max:4096',
            'type' => 'nullable|string|in:text,image,video,audio,voice,file',
            'media_id' => 'nullable|integer',
            'send_at' => 'required|string',
        ]);

        $sendAt = trim((string) $data['send_at']);
        $timestamp = strtotime($sendAt);
        if ($timestamp === false) {
            throw HttpException::validation(['send_at' => 'Use a valid date and time.']);
        }
        if ($timestamp <= time()) {
            throw HttpException::validation(['send_at' => 'Pick a time in the future.']);
        }

        $id = Db::insert('scheduled_messages', [
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'body' => (string) $data['body'],
            'type' => (string) ($data['type'] ?? MessageService::TYPE_TEXT),
            'media_id' => isset($data['media_id']) && $data['media_id'] !== '' ? (int) $data['media_id'] : null,
            'send_at' => gmdate('Y-m-d H:i:s', $timestamp),
            'status' => 'pending',
            'created_at' => Db::now(),
        ]);

        $row = Db::one('SELECT * FROM `scheduled_messages` WHERE `id` = ? LIMIT 1', [$id]);

        return ['scheduled_message' => $row === null ? null : self::shapeScheduled($row)];
    }

    /**
     * DELETE /api/v1/conversations/{id}/scheduled-messages/{scheduledId}
     */
    public function deleteScheduled(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $scheduledId = (int) ($params['scheduledId'] ?? 0);
        if ($scheduledId <= 0) {
            $scheduledId = (int) ($request->input('id', 0));
        }
        if ($scheduledId <= 0) {
            throw HttpException::validation(['id' => 'Which scheduled message should be removed?']);
        }

        $deleted = Db::delete(
            'scheduled_messages',
            '`id` = ? AND `user_id` = ? AND `conversation_id` = ? AND `status` = ?',
            [$scheduledId, $userId, $conversationId, 'pending']
        );

        return ['deleted' => $deleted > 0, 'id' => $scheduledId];
    }

    /**
     * GET /api/v1/conversations/{id}/media - the shared media of a chat.
     */
    public function sharedMedia(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 50, 200);

        $rows = Db::all(
            'SELECT mm.`id`, mm.`media_id`, mm.`position`, m.`id` AS `message_id`, m.`sender_id`,
                    m.`created_at` AS `message_created_at`, md.`kind`, md.`original_name`, md.`mime_type`,
                    md.`size_bytes`, md.`width`, md.`height`, md.`duration_ms`, md.`visibility`,
                    md.`created_at` AS `media_created_at`
             FROM `message_media` mm
             INNER JOIN `messages` m ON m.`id` = mm.`message_id`
             INNER JOIN `media` md ON md.`id` = mm.`media_id`
             WHERE m.`conversation_id` = ? AND m.`deleted_at` IS NULL AND md.`deleted_at` IS NULL
             ORDER BY m.`id` DESC, mm.`position` ASC
             LIMIT ? OFFSET ?',
            [$conversationId, $limit, $offset]
        );

        $total = (int) Db::val(
            'SELECT COUNT(*)
             FROM `message_media` mm
             INNER JOIN `messages` m ON m.`id` = mm.`message_id`
             INNER JOIN `media` md ON md.`id` = mm.`media_id`
             WHERE m.`conversation_id` = ? AND m.`deleted_at` IS NULL AND md.`deleted_at` IS NULL',
            [$conversationId],
            0
        );

        return $this->collection(array_map(static fn (array $row): array => self::shapeMedia($row), $rows), $total, $limit, $offset);
    }

    /**
     * POST /api/v1/conversations/{id}/forward
     */
    public function forward(Request $request, array $params): array
    {
        $userId = $this->userId();
        $conversationId = (int) ($params['id'] ?? 0);
        ConversationService::assertMember($conversationId, $userId);

        $data = $this->validate($request, [
            'message_id' => 'required|integer',
        ]);

        $message = MessageService::forward(
            $conversationId,
            $userId,
            (int) $data['message_id'],
            $request->all()
        );

        return ['message' => $message];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /** The archived filter of the conversation list. */
    private function archivedFilter(Request $request): bool
    {
        $value = $request->query('archived');
        if ($value === null || $value === '') {
            return false;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Page size of the polling endpoint: the setting is the default, 200 the
     * hard maximum.
     */
    private function messageLimit(Request $request, int $userId): int
    {
        $default = max(1, Settings::settingInt('chat.history_page_size', $userId, 50));
        $limit = $request->intQuery('limit', $default);
        return max(1, min($limit, 200));
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeScheduled(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'conversation_id' => (int) $row['conversation_id'],
            'type' => (string) $row['type'],
            'body' => $row['body'] === null ? null : (string) $row['body'],
            'media_id' => $row['media_id'] === null ? null : (int) $row['media_id'],
            'send_at' => (string) $row['send_at'],
            'status' => (string) $row['status'],
            'sent_message_id' => $row['sent_message_id'] === null ? null : (int) $row['sent_message_id'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeMedia(array $row): array
    {
        $media = MediaService::find((int) $row['media_id']);
        $shape = $media === null ? [] : MediaService::publicShape($media);

        return [
            'id' => (int) $row['id'],
            'media_id' => (int) $row['media_id'],
            'message_id' => (int) $row['message_id'],
            'sender_id' => $row['sender_id'] === null ? null : (int) $row['sender_id'],
            'position' => (int) $row['position'],
            'kind' => (string) $row['kind'],
            'original_name' => (string) $row['original_name'],
            'mime_type' => (string) $row['mime_type'],
            'size_bytes' => (int) $row['size_bytes'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
            'duration_ms' => $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
            'visibility' => (string) $row['visibility'],
            'created_at' => (string) $row['media_created_at'],
            // The media module owns the delivery URLs.
            'url' => $shape['url'] ?? null,
            'thumb_url' => $shape['thumb_url'] ?? null,
        ];
    }
}
