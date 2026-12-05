import 'dart:async';
import 'dart:math';

import '../../crypto/encryption_service.dart';
import '../../data/api/api_client.dart';
import '../../data/api/api_exception.dart';
import '../../data/db/app_database.dart';
import '../../data/db/messages_dao.dart';
import '../../data/db/outbox_dao.dart';
import '../../data/models.dart';

/// The queue that sends the messages of this device.
///
/// The web client queues a request when the phone is offline and replays
/// it later. That is not enough on a phone: the network comes and goes,
/// and a message that is replayed can arrive twice. This queue therefore
/// keeps the order, and every message carries a client_msg_id. The server
/// stores that id under a unique index and answers a repeated id with
/// the message that already exists, so a message is delivered exactly
/// once even when the phone lost the answer of the first attempt.
class Outbox {
  Outbox({
    required ApiClient api,
    required AppDatabase database,
    required EncryptionService encryption,
  })  : _api = api,
        _database = database,
        _encryption = encryption;

  final ApiClient _api;
  final AppDatabase _database;
  final EncryptionService _encryption;
  final Random _random = Random.secure();

  final StreamController<OutboxEvent> _events =
      StreamController<OutboxEvent>.broadcast();
  Timer? _timer;
  bool _running = false;

  /// What happened in the queue.
  Stream<OutboxEvent> get events => _events.stream;

  OutboxDao get _dao => OutboxDao(_database);

  /// Starts the worker that sends the queue every few seconds.
  void start({Duration interval = const Duration(seconds: 8)}) {
    if (_running) return;
    _running = true;
    _timer = Timer.periodic(interval, (Timer timer) {
      unawaited(flush());
    });
  }

  void stop() {
    _running = false;
    _timer?.cancel();
    _timer = null;
  }

  /// A key that is unique for this message. The server accepts letters,
  /// digits and a few signs, and at most 64 characters.
  String newClientMessageId() {
    final String stamp = DateTime.now().millisecondsSinceEpoch.toRadixString(36);
    final String noise = _random.nextInt(1 << 32).toRadixString(36).padLeft(7, '0');
    return 'm-$stamp-$noise';
  }

  /// Puts a text message in the queue and returns the local message, so
  /// that the chat can show it right away.
  Future<Message> enqueueText({
    required int conversationId,
    required int peerId,
    required String text,
    required int senderId,
  }) async {
    final String clientMsgId = newClientMessageId();
    final int now = DateTime.now().millisecondsSinceEpoch;

    Map<String, String>? encrypted;
    if (peerId > 0) {
      encrypted = await _encryption.encryptText(peerId, text);
    }

    final Message local = Message(
      id: -now,
      conversationId: conversationId,
      senderId: senderId,
      type: 'text',
      body: encrypted == null ? text : '',
      bodyCiphertext: encrypted?['body_ciphertext'] ?? '',
      nonce: encrypted?['nonce'] ?? '',
      encrypted: encrypted != null,
      state: MessageState.sending,
      clientMsgId: clientMsgId,
      createdAt: DateTime.fromMillisecondsSinceEpoch(now),
      pending: true,
    );

    await OutboxDao(_database).insert(
      OutboxEntry(
        id: 0,
        clientMsgId: clientMsgId,
        conversationId: conversationId,
        peerId: peerId,
        type: 'text',
        body: encrypted == null ? text : '',
        bodyCiphertext: encrypted?['body_ciphertext'] ?? '',
        nonce: encrypted?['nonce'] ?? '',
        attempts: 0,
        nextAttemptAt: 0,
        state: 'pending',
        createdAt: now,
      ),
    );

    await MessagesDao(_database).upsert(local);
    _events.add(OutboxEvent(OutboxEventType.queued, local));
    unawaited(flush());
    return local;
  }

  /// Sends everything that is waiting. Returns the number of messages
  /// that were accepted by the server.
  Future<int> flush() async {
    int sent = 0;
    final List<OutboxEntry> entries = await _dao.pending();
    for (final OutboxEntry entry in entries) {
      try {
        final Map<String, dynamic> payload = <String, dynamic>{
          'type': entry.type,
          'client_msg_id': entry.clientMsgId,
        };
        if (entry.isEncrypted) {
          payload['e2e'] = true;
          payload['body_ciphertext'] = entry.bodyCiphertext;
          payload['nonce'] = entry.nonce;
          payload['meta'] = <String, dynamic>{
            'e2e': true,
            'alg': 'AES-GCM-256',
          };
        } else {
          payload['body'] = entry.body;
        }
        if (entry.mediaId != null) payload['media_id'] = entry.mediaId;

        final ApiResponse response = await _api.post(
          '/conversations/${entry.conversationId}/messages',
          payload,
        );
        final Object? raw = response.data;
        if (raw is Map) {
          final Map<String, dynamic> json = Map<String, dynamic>.from(raw);
          final Message stored = Message.fromJson(json);
          await MessagesDao(_database).replacePending(
            entry.clientMsgId,
            stored.id,
            stored.createdAt,
            MessageState.sent,
          );
          _events.add(OutboxEvent(OutboxEventType.sent, stored));
        }
        await _dao.remove(entry.id);
        sent += 1;
      } on ApiException catch (error) {
        if (error.isOffline) {
          // The network is gone: try again later.
          await _dao.postpone(
            entry.id,
            entry.attempts + 1,
            _nextAttempt(entry.attempts),
            error.message,
          );
          break;
        }
        if (error.unauthorized) {
          // The session is gone; the queue keeps the message.
          await _dao.postpone(
            entry.id,
            entry.attempts + 1,
            _nextAttempt(entry.attempts),
            error.message,
          );
          break;
        }
        if (error.validation || error.forbidden || error.notFound) {
          // The server will never accept this message.
          await _dao.fail(entry.id, entry.attempts + 1, error.message);
          await MessagesDao(_database).markFailed(entry.clientMsgId);
          _events.add(OutboxEvent(OutboxEventType.failed, null));
          continue;
        }
        await _dao.postpone(
          entry.id,
          entry.attempts + 1,
          _nextAttempt(entry.attempts),
          error.message,
        );
        break;
      }
    }
    if (sent > 0) {
      _events.add(OutboxEvent(OutboxEventType.flushed, null));
    }
    return sent;
  }

  /// The wait before the next attempt: a minute, then a little more every
  /// time, with a ceiling of five minutes.
  int _nextAttempt(int attempts) {
    final int seconds = 30 * (1 << attempts.clamp(0, 4));
    final int wait = seconds > 300 ? 300 : seconds;
    return DateTime.now().millisecondsSinceEpoch + wait * 1000;
  }

  void dispose() {
    stop();
    _events.close();
  }
}

/// What happened in the outbox.
enum OutboxEventType { queued, sent, failed, flushed }

/// One event of the outbox.
class OutboxEvent {
  const OutboxEvent(this.type, this.message);

  final OutboxEventType type;
  final Message? message;
}
