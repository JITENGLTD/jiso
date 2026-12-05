import 'dart:async';

import '../../data/api/api_exception.dart';
import '../../data/api/sync_api.dart';
import '../../data/db/app_database.dart';
import '../../data/db/messages_dao.dart';
import '../../data/models.dart';
import '../../data/local/preferences.dart';
import 'package:sqflite/sqflite.dart';

/// The synchronisation of the phone.
///
/// The app asks the server for everything that changed since the last
/// time, in one request. The answer is written into the local database
/// and the cursors are moved forward. The same engine runs in the
/// foreground and in the background service of Android, so a message that
/// arrives while the app is closed is on the phone when it is opened.
class SyncEngine {
  SyncEngine({
    required SyncApi api,
    required AppDatabase database,
    required Preferences preferences,
  })  : _api = api,
        _database = database,
        _preferences = preferences;

  final SyncApi _api;
  final AppDatabase _database;
  final Preferences _preferences;

  Timer? _timer;
  bool _running = false;
  bool _ticking = false;

  /// Called after a round that brought something new.
  final StreamController<SyncResult> _results =
      StreamController<SyncResult>.broadcast();

  /// What the last round brought.
  Stream<SyncResult> get results => _results.stream;

  /// Starts the periodic synchronisation.
  void start({Duration interval = const Duration(seconds: 25)}) {
    if (_running) return;
    _running = true;
    _timer = Timer.periodic(interval, (Timer timer) {
      unawaited(tick());
    });
  }

  void stop() {
    _running = false;
    _timer?.cancel();
    _timer = null;
  }

  /// Runs one round.
  Future<SyncResult> tick() async {
    if (_ticking) return const SyncResult();
    _ticking = true;
    try {
      final SyncDelta delta = await _api.delta(
        cursors: <String, String>{
          'cursor_messages': await _preferences.cursor('cursor_messages'),
          'cursor_notifications': await _preferences.cursor('cursor_notifications'),
          'cursor_conversations': await _preferences.cursor('cursor_conversations'),
          'cursor_calls': await _preferences.cursor('cursor_calls'),
          'cursor_statuses': await _preferences.cursor('cursor_statuses'),
        },
      );

      if (delta.isEmpty) {
        await _preferences.setLastSync(DateTime.now());
        return const SyncResult();
      }

      await _storeConversations(delta.conversations);
      await _storeMessages(delta.messages);
      await _storeNotifications(delta.notifications);
      await _storeCalls(delta.calls);
      await _storeStatuses(delta.statuses);

      delta.cursors.forEach((String name, String value) {
        unawaited(_preferences.setCursor(name, value));
      });
      await _preferences.setLastSync(DateTime.now());

      final SyncResult result = SyncResult(
        conversations: delta.conversations.length,
        messages: delta.messages.length,
        notifications: delta.notifications.length,
        calls: delta.calls.length,
        statuses: delta.statuses.length,
      );
      _results.add(result);
      return result;
    } on ApiException {
      // Offline: the next round tries again.
      return const SyncResult();
    } finally {
      _ticking = false;
    }
  }

  Future<void> _storeConversations(List<Map<String, dynamic>> rows) async {
    if (rows.isEmpty) return;
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Map<String, dynamic> row in rows) {
      final Conversation conversation = Conversation.fromJson(row);
      batch.insert(
        'conversations',
        conversation.toMap(),
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  Future<void> _storeMessages(List<Map<String, dynamic>> rows) async {
    if (rows.isEmpty) return;
    final List<Message> messages = rows.map(Message.fromJson).toList();
    await MessagesDao(_database).upsertAll(messages);
  }

  Future<void> _storeNotifications(List<Map<String, dynamic>> rows) async {
    if (rows.isEmpty) return;
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Map<String, dynamic> row in rows) {
      final AppNotification notification = AppNotification.fromJson(row);
      batch.insert(
        'notifications',
        <String, dynamic>{
          'id': notification.id,
          'type': notification.type,
          'title': notification.title,
          'body': notification.body,
          'conversation_id': notification.conversationId,
          'read': notification.read ? 1 : 0,
          'created_at': notification.createdAt?.toIso8601String(),
        },
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  Future<void> _storeCalls(List<Map<String, dynamic>> rows) async {
    if (rows.isEmpty) return;
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Map<String, dynamic> row in rows) {
      final CallRecord call = CallRecord.fromJson(row);
      batch.insert(
        'calls',
        <String, dynamic>{
          'id': call.id,
          'peer_id': call.peerId,
          'peer_name': call.peerName,
          'avatar_url': call.avatarUrl,
          'direction': call.direction,
          'status': call.status,
          'kind': call.kind,
          'duration_seconds': call.durationSeconds,
          'room_code': call.roomCode,
          'started_at': call.startedAt?.toIso8601String(),
        },
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  Future<void> _storeStatuses(List<Map<String, dynamic>> rows) async {
    if (rows.isEmpty) return;
    final Database db = await _database.database;
    final Batch batch = db.batch();
    for (final Map<String, dynamic> row in rows) {
      final StatusUpdate status = StatusUpdate.fromJson(row);
      batch.insert(
        'statuses',
        <String, dynamic>{
          'id': status.id,
          'user_id': status.userId,
          'user_name': status.userName,
          'avatar_url': status.avatarUrl,
          'body': status.body,
          'media_id': status.mediaId,
          'expires_at': status.expiresAt?.toIso8601String(),
          'created_at': status.createdAt?.toIso8601String(),
          'viewed': status.viewed ? 1 : 0,
          'views': status.views,
        },
        conflictAlgorithm: ConflictAlgorithm.replace,
      );
    }
    await batch.commit(noResult: true);
  }

  void dispose() {
    stop();
    _results.close();
  }
}

/// What one round of the synchronisation brought.
class SyncResult {
  const SyncResult({
    this.conversations = 0,
    this.messages = 0,
    this.notifications = 0,
    this.calls = 0,
    this.statuses = 0,
  });

  final int conversations;
  final int messages;
  final int notifications;
  final int calls;
  final int statuses;

  bool get isEmpty =>
      conversations == 0 &&
      messages == 0 &&
      notifications == 0 &&
      calls == 0 &&
      statuses == 0;
}
