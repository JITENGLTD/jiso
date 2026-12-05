import 'dart:async';

import '../../core/formatting.dart';
import '../../crypto/encryption_service.dart';
import '../../data/api/chat_api.dart';
import '../../data/api/api_exception.dart';
import '../../data/db/app_database.dart';
import '../../data/db/messages_dao.dart';
import '../../data/models.dart';
import '../../features/outbox/outbox.dart';
import 'package:sqflite/sqflite.dart';

/// The conversations of the account.
///
/// The list is read from the server and kept in the local database, so
/// that the app opens with something to show even when the network is
/// slow. The messages of a conversation are read the same way.
class ChatRepository {
  ChatRepository({
    required ChatApi api,
    required AppDatabase database,
    required EncryptionService encryption,
    required Outbox outbox,
  })  : _api = api,
        _database = database,
        _encryption = encryption,
        _outbox = outbox;

  final ChatApi _api;
  final AppDatabase _database;
  final EncryptionService _encryption;
  final Outbox _outbox;

  /// The conversations of this account.
  Future<List<Conversation>> conversations({
    bool archived = false,
    bool useCache = true,
  }) async {
    if (useCache) {
      final List<Conversation> cached = await cachedConversations(archived: archived);
      if (cached.isNotEmpty) return cached;
    }
    final List<Conversation> fresh = await _api.conversations(archived: archived);
    await storeConversations(fresh);
    return fresh;
  }

  /// The conversations of the local database.
  Future<List<Conversation>> cachedConversations({bool archived = false}) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'conversations',
      where: 'archived = ?',
      whereArgs: <Object?>[archived ? 1 : 0],
      orderBy: 'pinned DESC, last_message_at DESC',
    );
    return rows.map(_conversationFromRow).toList();
  }

  /// Writes the conversations into the local database.
  Future<void> storeConversations(List<Conversation> conversations) async {
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Conversation conversation in conversations) {
      batch.insert(
        'conversations',
        conversation.toMap(),
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  /// The messages of a conversation.
  Future<List<Message>> messages(
    int conversationId, {
    int? sinceId,
    bool useCache = true,
  }) async {
    if (useCache && sinceId == null) {
      final List<Message> cached = await MessagesDao(_database).latest(conversationId);
      if (cached.isNotEmpty) return cached;
    }
    final List<Message> fresh =
        await _api.messages(conversationId, sinceId: sinceId);
    if (sinceId == null) {
      await MessagesDao(_database).clear(conversationId);
    }
    await MessagesDao(_database).upsertAll(fresh);
    return fresh;
  }

  /// The messages that arrived since the last call.
  Future<List<Message>> newMessages(int conversationId, {required int lastId}) async {
    final List<Message> fresh =
        await _api.messages(conversationId, sinceId: lastId);
    await MessagesDao(_database).upsertAll(fresh);
    return fresh;
  }

  /// Sends a text.
  ///
  /// The message goes into the outbox first, so that it is shown right
  /// away and is sent as soon as the network is there. A contact that has
  /// published a key gets an encrypted message.
  Future<Message> sendText({
    required int conversationId,
    required int peerId,
    required String text,
    required int senderId,
  }) async {
    return _outbox.enqueueText(
      conversationId: conversationId,
      peerId: peerId,
      text: text,
      senderId: senderId,
    );
  }

  /// Sends a message that is not encrypted, for example to a group.
  Future<Message> sendPlain({
    required int conversationId,
    required String text,
    required int senderId,
    String type = 'text',
  }) async {
    final String clientMsgId = _outbox.newClientMessageId();
    final int now = DateTime.now().millisecondsSinceEpoch;
    final Message local = Message(
      id: -now,
      conversationId: conversationId,
      senderId: senderId,
      type: type,
      body: text,
      state: MessageState.sending,
      clientMsgId: clientMsgId,
      createdAt: DateTime.fromMillisecondsSinceEpoch(now),
      pending: true,
    );
    await MessagesDao(_database).upsert(local);
    unawaited(_sendDirect(conversationId, clientMsgId, text, type));
    return local;
  }

  Future<void> _sendDirect(
    int conversationId,
    String clientMsgId,
    String text,
    String type,
  ) async {
    try {
      final Message stored = await _api.send(
        conversationId,
        <String, dynamic>{
          'type': type,
          'body': text,
          'client_msg_id': clientMsgId,
        },
      );
      await MessagesDao(_database).replacePending(
        clientMsgId,
        stored.id,
        stored.createdAt,
        MessageState.sent,
      );
    } on ApiException {
      await MessagesDao(_database).markFailed(clientMsgId);
    }
  }

  /// Tells the server that the messages were read.
  Future<void> markRead(int conversationId, int messageId) async {
    try {
      await _api.markRead(conversationId, messageId);
    } on ApiException {
      // The unread count is corrected by the next synchronisation.
    }
  }

  /// Pins or unpins a conversation.
  Future<void> pin(int conversationId, bool pinned) async {
    await _api.pin(conversationId, pinned);
    await _updateConversation(conversationId, 'pinned', pinned ? 1 : 0);
  }

  /// Archives a conversation or brings it back.
  Future<void> archive(int conversationId, bool archived) async {
    await _api.archive(conversationId, archived);
    await _updateConversation(conversationId, 'archived', archived ? 1 : 0);
  }

  /// Searches in the messages.
  Future<List<Message>> search(String query) => _api.search(query);

  /// Opens a conversation with a contact.
  Future<Conversation> openWith(int userId) async {
    final Conversation conversation = await _api.openConversation(userId: userId);
    await storeConversations(<Conversation>[conversation]);
    return conversation;
  }

  /// The safety number of a contact.
  Future<String> safetyNumber(int peerId) => _encryption.safetyNumber(peerId);

  /// The text of a message, decrypted when it is encrypted.
  Future<String> readBody(Message message, int peerId) async {
    if (!message.isEncrypted) return message.body;
    if (peerId <= 0) return '';
    final String? text =
        await _encryption.decryptMessage(peerId, message.toMap());
    return text ?? '';
  }

  Future<void> _updateConversation(int id, String column, Object value) async {
    final Database db = await _database.database;
    await db.update(
      'conversations',
      <String, dynamic>{column: value},
      where: 'id = ?',
      whereArgs: <Object?>[id],
    );
  }

  Conversation _conversationFromRow(Map<String, Object?> row) {
    return Conversation(
      id: Json.asInt(row['id']),
      title: Json.asString(row['title']),
      type: Json.asString(row['type'], 'direct'),
      avatarUrl: Json.asString(row['avatar_url']),
      peerId: Json.asInt(row['peer_id']),
      lastMessage: Json.asString(row['last_message']),
      lastMessageAt: Fmt.parse(row['last_message_at']),
      unreadCount: Json.asInt(row['unread_count']),
      pinned: Json.asInt(row['pinned']) == 1,
      archived: Json.asInt(row['archived']) == 1,
      encrypted: Json.asInt(row['e2e']) == 1,
      isOnline: Json.asInt(row['is_online']) == 1,
    );
  }
}
