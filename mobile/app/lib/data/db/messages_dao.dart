import 'package:sqflite/sqflite.dart';

import '../../core/formatting.dart';
import '../models.dart';
import 'app_database.dart';

/// The messages of the conversations.
class MessagesDao {
  MessagesDao(this._database);

  final AppDatabase _database;

  /// The messages of a conversation, oldest first.
  Future<List<Message>> list(int conversationId, {int limit = 50}) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'messages',
      where: 'conversation_id = ?',
      whereArgs: <Object?>[conversationId],
      orderBy: 'sort_key ASC, id ASC',
      limit: limit,
    );
    return rows.map(MessageRow.fromRow).toList();
  }

  /// The newest messages of a conversation.
  Future<List<Message>> latest(int conversationId, {int limit = 50}) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'messages',
      where: 'conversation_id = ?',
      whereArgs: <Object?>[conversationId],
      orderBy: 'sort_key DESC, id DESC',
      limit: limit,
    );
    return rows.map(MessageRow.fromRow).toList().reversed.toList();
  }

  /// Writes a message, or replaces the one with the same id.
  Future<void> upsert(Message message) async {
    final Database db = await _database.database;
    await db.insert(
      'messages',
      _row(message),
      conflictAlgorithm: ConflictAlgorithm.replace,
    );
  }

  /// Writes many messages.
  Future<void> upsertAll(List<Message> messages) async {
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Message message in messages) {
      batch.insert(
        'messages',
        _row(message),
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  /// Replaces a message of the outbox with the one the server returned.
  Future<void> replacePending(
    String clientMsgId,
    int serverId,
    DateTime? createdAt,
    String state,
  ) async {
    final Database db = await _database.database;
    await db.update(
      'messages',
      <String, dynamic>{
        'id': serverId,
        'state': state,
        'created_at': (createdAt ?? DateTime.now()).toIso8601String(),
        'sort_key': (createdAt ?? DateTime.now()).millisecondsSinceEpoch,
      },
      where: 'client_msg_id = ?',
      whereArgs: <Object?>[clientMsgId],
    );
  }

  /// Marks a message as failed for good.
  Future<void> markFailed(String clientMsgId) async {
    final Database db = await _database.database;
    await db.update(
      'messages',
      <String, dynamic>{'state': MessageState.failed},
      where: 'client_msg_id = ?',
      whereArgs: <Object?>[clientMsgId],
    );
  }

  /// Removes the messages of a conversation.
  Future<void> clear(int conversationId) async {
    final Database db = await _database.database;
    await db.delete(
      'messages',
      where: 'conversation_id = ?',
      whereArgs: <Object?>[conversationId],
    );
  }

  Map<String, dynamic> _row(Message message) {
    final DateTime created = message.createdAt ?? DateTime.now();
    return <String, dynamic>{
      'id': message.id,
      'conversation_id': message.conversationId,
      'sender_id': message.senderId,
      'type': message.type,
      'body': message.body,
      'body_ciphertext': message.bodyCiphertext,
      'nonce': message.nonce,
      'e2e': message.encrypted ? 1 : 0,
      'media_id': message.mediaId,
      'state': message.state,
      'client_msg_id': message.clientMsgId.isEmpty ? null : message.clientMsgId,
      'created_at': created.toIso8601String(),
      'deleted': message.deleted ? 1 : 0,
      'sort_key': created.millisecondsSinceEpoch,
    };
  }
}

/// The reading of a row of the messages.
extension MessageRow on Message {
  static Message fromRow(Map<String, Object?> row) {
    return Message(
      id: Json.asInt(row['id']),
      conversationId: Json.asInt(row['conversation_id']),
      senderId: Json.asInt(row['sender_id']),
      type: Json.asString(row['type'], 'text'),
      body: Json.asString(row['body']),
      bodyCiphertext: Json.asString(row['body_ciphertext']),
      nonce: Json.asString(row['nonce']),
      encrypted: Json.asInt(row['e2e']) == 1,
      mediaId: row['media_id'] == null ? null : Json.asInt(row['media_id']),
      state: Json.asString(row['state'], MessageState.sent),
      clientMsgId: Json.asString(row['client_msg_id']),
      createdAt: Fmt.parse(row['created_at']),
      deleted: Json.asInt(row['deleted']) == 1,
      pending: Json.asString(row['state']) == MessageState.sending,
    );
  }
}
