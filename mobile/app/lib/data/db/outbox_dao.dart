import 'package:sqflite/sqflite.dart';

import '../models.dart';
import 'app_database.dart';

/// One message that waits in the outbox.
class OutboxEntry {
  const OutboxEntry({
    required this.id,
    required this.clientMsgId,
    required this.conversationId,
    required this.peerId,
    required this.type,
    required this.body,
    required this.bodyCiphertext,
    required this.nonce,
    required this.attempts,
    required this.nextAttemptAt,
    required this.state,
    required this.createdAt,
    this.mediaId,
    this.lastError = '',
  });

  final int id;
  final String clientMsgId;
  final int conversationId;
  final int peerId;
  final String type;
  final String body;
  final String bodyCiphertext;
  final String nonce;
  final int attempts;
  final int nextAttemptAt;
  final String state;
  final int createdAt;
  final int? mediaId;
  final String lastError;

  bool get isEncrypted => bodyCiphertext.isNotEmpty;
}

/// The queue of the messages that still have to reach the server.
class OutboxDao {
  OutboxDao(this._database);

  final AppDatabase _database;

  /// Puts a message in the queue.
  Future<int> insert(OutboxEntry entry) async {
    final Database db = await _database.database;
    return db.insert('outbox', <String, dynamic>{
      'client_msg_id': entry.clientMsgId,
      'conversation_id': entry.conversationId,
      'peer_id': entry.peerId,
      'type': entry.type,
      'body': entry.body,
      'body_ciphertext': entry.bodyCiphertext,
      'nonce': entry.nonce,
      'media_id': entry.mediaId,
      'attempts': entry.attempts,
      'next_attempt_at': entry.nextAttemptAt,
      'state': entry.state,
      'last_error': entry.lastError,
      'created_at': entry.createdAt,
    });
  }

  /// The messages that are waiting, oldest first.
  Future<List<OutboxEntry>> pending({int limit = 25}) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'outbox',
      where: "state = 'pending' AND next_attempt_at <= ?",
      whereArgs: <Object?>[DateTime.now().millisecondsSinceEpoch],
      orderBy: 'id ASC',
      limit: limit,
    );
    return rows.map(OutboxEntryRow.fromRow).toList();
  }

  /// Every message of the queue, including the ones that failed.
  Future<List<OutboxEntry>> all({int limit = 100}) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'outbox',
      orderBy: 'id ASC',
      limit: limit,
    );
    return rows.map(OutboxEntryRow.fromRow).toList();
  }

  /// How many messages are still waiting.
  Future<int> count() async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.rawQuery(
      "SELECT COUNT(*) AS total FROM outbox WHERE state = 'pending'",
    );
    if (rows.isEmpty) return 0;
    return Json.asInt(rows.first['total']);
  }

  /// Removes a message that the server has accepted.
  Future<void> remove(int id) async {
    final Database db = await _database.database;
    await db.delete('outbox', where: 'id = ?', whereArgs: <Object?>[id]);
  }

  /// Remembers that a message could not be sent yet.
  Future<void> postpone(int id, int attempts, int nextAttemptAt, String error) async {
    final Database db = await _database.database;
    await db.update(
      'outbox',
      <String, dynamic>{
        'attempts': attempts,
        'next_attempt_at': nextAttemptAt,
        'last_error': error,
      },
      where: 'id = ?',
      whereArgs: <Object?>[id],
    );
  }

  /// Marks a message as failed for good.
  Future<void> fail(int id, int attempts, String error) async {
    final Database db = await _database.database;
    await db.update(
      'outbox',
      <String, dynamic>{
        'attempts': attempts,
        'state': 'failed',
        'last_error': error,
      },
      where: 'id = ?',
      whereArgs: <Object?>[id],
    );
  }
}

/// The reading of a row of the outbox.
extension OutboxEntryRow on OutboxEntry {
  static OutboxEntry fromRow(Map<String, Object?> row) {
    return OutboxEntry(
      id: Json.asInt(row['id']),
      clientMsgId: Json.asString(row['client_msg_id']),
      conversationId: Json.asInt(row['conversation_id']),
      peerId: Json.asInt(row['peer_id']),
      type: Json.asString(row['type'], 'text'),
      body: Json.asString(row['body']),
      bodyCiphertext: Json.asString(row['body_ciphertext']),
      nonce: Json.asString(row['nonce']),
      attempts: Json.asInt(row['attempts']),
      nextAttemptAt: Json.asInt(row['next_attempt_at']),
      state: Json.asString(row['state'], 'pending'),
      createdAt: Json.asInt(row['created_at']),
      mediaId: row['media_id'] == null ? null : Json.asInt(row['media_id']),
      lastError: Json.asString(row['last_error']),
    );
  }
}
