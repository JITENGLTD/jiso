import '../core/formatting.dart';

/// The helpers that read the values of the API, which are not always of
/// the same type.
class Json {
  const Json._();

  static int asInt(Object? value, [int fallback = 0]) {
    if (value is int) return value;
    if (value is double) return value.toInt();
    if (value is String) return int.tryParse(value) ?? fallback;
    return fallback;
  }

  static double asDouble(Object? value, [double fallback = 0]) {
    if (value is double) return value;
    if (value is int) return value.toDouble();
    if (value is String) return double.tryParse(value) ?? fallback;
    return fallback;
  }

  static String asString(Object? value, [String fallback = '']) {
    if (value is String) return value;
    if (value == null) return fallback;
    return value.toString();
  }

  static bool asBool(Object? value, [bool fallback = false]) {
    if (value is bool) return value;
    if (value is int) return value != 0;
    if (value is String) {
      final String text = value.toLowerCase();
      if (text == 'true' || text == '1' || text == 'yes') return true;
      if (text == 'false' || text == '0' || text == 'no') return false;
    }
    return fallback;
  }

  static DateTime? asDate(Object? value) => Fmt.parse(value);

  /// Reads a value under one of two names, so that a backend that renames
  /// a field does not break the app.
  static Object? pick(Map<String, dynamic> json, String name, [String? alternative]) {
    if (json.containsKey(name)) return json[name];
    if (alternative != null && json.containsKey(alternative)) return json[alternative];
    return null;
  }
}

/// A conversation of the chat list.
class Conversation {
  const Conversation({
    required this.id,
    this.title = '',
    this.type = 'direct',
    this.avatarUrl = '',
    this.peerId = 0,
    this.lastMessage = '',
    this.lastMessageAt,
    this.unreadCount = 0,
    this.pinned = false,
    this.archived = false,
    this.encrypted = false,
    this.isOnline = false,
  });

  final int id;
  final String title;
  final String type;
  final String avatarUrl;
  final int peerId;
  final String lastMessage;
  final DateTime? lastMessageAt;
  final int unreadCount;
  final bool pinned;
  final bool archived;
  final bool encrypted;
  final bool isOnline;

  bool get isGroup => type == 'group' || type == 'broadcast';

  factory Conversation.fromJson(Map<String, dynamic> json) {
    final Object? other = Json.pick(json, 'other_user', 'peer');
    final Map<String, dynamic> peer =
        other is Map ? Map<String, dynamic>.from(other) : const <String, dynamic>{};
    return Conversation(
      id: Json.asInt(json['id']),
      title: Json.asString(
        Json.pick(json, 'title', 'name'),
        Json.asString(peer['display_name'], Json.asString(peer['name'])),
      ),
      type: Json.asString(Json.pick(json, 'type', 'kind'), 'direct'),
      avatarUrl: Json.asString(Json.pick(json, 'avatar_url', 'avatar')),
      peerId: Json.asInt(Json.pick(json, 'peer_id', 'other_user_id'),
          Json.asInt(peer['id'])),
      lastMessage: Json.asString(
        Json.pick(json, 'last_message', 'last_message_preview'),
      ),
      lastMessageAt: Json.asDate(
        Json.pick(json, 'last_message_at', 'last_activity_at'),
      ),
      unreadCount: Json.asInt(Json.pick(json, 'unread_count', 'unread')),
      pinned: Json.asBool(json['pinned']),
      archived: Json.asBool(json['archived']),
      encrypted: _isEncrypted(json),
      isOnline: Json.asBool(Json.pick(json, 'is_online', 'online')),
    );
  }

  /// True when the conversation is encrypted.
  ///
  /// The server answers with a nested object ("encryption": {"e2e":
  /// true}) and older answers carry a plain flag.
  static bool _isEncrypted(Map<String, dynamic> json) {
    if (Json.asBool(Json.pick(json, 'e2e', 'encrypted'))) return true;
    final Object? encryption = json['encryption'];
    if (encryption is Map) {
      return Json.asBool(Map<String, dynamic>.from(encryption)['e2e']);
    }
    return false;
  }

  Map<String, dynamic> toMap() => <String, dynamic>{
        'id': id,
        'title': title,
        'type': type,
        'avatar_url': avatarUrl,
        'peer_id': peerId,
        'last_message': lastMessage,
        'last_message_at': lastMessageAt?.toIso8601String(),
        'unread_count': unreadCount,
        'pinned': pinned ? 1 : 0,
        'archived': archived ? 1 : 0,
        'e2e': encrypted ? 1 : 0,
        'is_online': isOnline ? 1 : 0,
      };
}

/// The state of a message of this device.
class MessageState {
  const MessageState._();

  /// The message waits in the outbox.
  static const String sending = 'sending';

  /// The server has the message.
  static const String sent = 'sent';

  /// The message failed and will not be sent again.
  static const String failed = 'failed';
}

/// A message of a conversation.
class Message {
  const Message({
    required this.id,
    required this.conversationId,
    required this.senderId,
    this.type = 'text',
    this.body = '',
    this.bodyCiphertext = '',
    this.nonce = '',
    this.encrypted = false,
    this.mediaId,
    this.state = MessageState.sent,
    this.clientMsgId = '',
    this.createdAt,
    this.deleted = false,
    this.pending = false,
  });

  final int id;
  final int conversationId;
  final int senderId;
  final String type;
  final String body;
  final String bodyCiphertext;
  final String nonce;
  final bool encrypted;
  final int? mediaId;
  final String state;
  final String clientMsgId;
  final DateTime? createdAt;
  final bool deleted;

  /// True while the message is still in the outbox of this device.
  final bool pending;

  bool get isEncrypted => encrypted && bodyCiphertext.isNotEmpty;

  factory Message.fromJson(Map<String, dynamic> json) {
    return Message(
      id: Json.asInt(json['id']),
      conversationId: Json.asInt(json['conversation_id']),
      senderId: Json.asInt(json['sender_id']),
      type: Json.asString(json['type'], 'text'),
      body: Json.asString(json['body']),
      bodyCiphertext: Json.asString(Json.pick(json, 'body_ciphertext', 'ciphertext')),
      nonce: Json.asString(json['nonce']),
      encrypted: Json.asBool(Json.pick(json, 'e2e', 'encrypted')),
      mediaId: json['media_id'] == null ? null : Json.asInt(json['media_id']),
      state: Json.asString(json['state'], MessageState.sent),
      clientMsgId: Json.asString(json['client_msg_id']),
      createdAt: Json.asDate(Json.pick(json, 'created_at', 'createdAt')),
      deleted: Json.asBool(json['deleted_at']),
    );
  }

  Map<String, dynamic> toMap() => <String, dynamic>{
        'id': id,
        'conversation_id': conversationId,
        'sender_id': senderId,
        'type': type,
        'body': body,
        'body_ciphertext': bodyCiphertext,
        'nonce': nonce,
        'e2e': encrypted ? 1 : 0,
        'media_id': mediaId,
        'state': state,
        'client_msg_id': clientMsgId,
        'created_at': createdAt?.toIso8601String(),
        'deleted_at': deleted ? 1 : 0,
      };
}

/// A call of the call log.
class CallRecord {
  const CallRecord({
    required this.id,
    required this.peerId,
    this.peerName = '',
    this.avatarUrl = '',
    this.direction = 'outgoing',
    this.status = 'completed',
    this.kind = 'video',
    this.durationSeconds = 0,
    this.startedAt,
    this.roomCode = '',
  });

  final int id;
  final int peerId;
  final String peerName;
  final String avatarUrl;
  final String direction;
  final String status;
  final String kind;
  final int durationSeconds;
  final DateTime? startedAt;
  final String roomCode;

  factory CallRecord.fromJson(Map<String, dynamic> json) {
    final Object? other = Json.pick(json, 'other_user', 'peer');
    final Map<String, dynamic> peer =
        other is Map ? Map<String, dynamic>.from(other) : const <String, dynamic>{};
    return CallRecord(
      id: Json.asInt(json['id']),
      peerId: Json.asInt(Json.pick(json, 'peer_id', 'user_id'),
          Json.asInt(peer['id'])),
      peerName: Json.asString(
        Json.pick(json, 'peer_name', 'display_name'),
        Json.asString(peer['display_name'], Json.asString(peer['name'])),
      ),
      avatarUrl: Json.asString(Json.pick(json, 'avatar_url', 'avatar')),
      direction: Json.asString(json['direction'], 'outgoing'),
      status: Json.asString(json['status'], 'completed'),
      kind: Json.asString(Json.pick(json, 'call_type', 'kind'), 'video'),
      durationSeconds: Json.asInt(Json.pick(json, 'duration', 'duration_seconds')),
      startedAt: Json.asDate(Json.pick(json, 'started_at', 'created_at')),
      roomCode: Json.asString(Json.pick(json, 'room_code', 'code')),
    );
  }
}

/// A status update of a contact.
class StatusUpdate {
  const StatusUpdate({
    required this.id,
    required this.userId,
    this.userName = '',
    this.avatarUrl = '',
    this.body = '',
    this.mediaId,
    this.expiresAt,
    this.createdAt,
    this.viewed = false,
    this.views = 0,
  });

  final int id;
  final int userId;
  final String userName;
  final String avatarUrl;
  final String body;
  final int? mediaId;
  final DateTime? expiresAt;
  final DateTime? createdAt;
  final bool viewed;
  final int views;

  factory StatusUpdate.fromJson(Map<String, dynamic> json) {
    final Object? user = json['user'];
    final Map<String, dynamic> owner =
        user is Map ? Map<String, dynamic>.from(user) : const <String, dynamic>{};
    return StatusUpdate(
      id: Json.asInt(json['id']),
      userId: Json.asInt(Json.pick(json, 'user_id', 'author_id'),
          Json.asInt(owner['id'])),
      userName: Json.asString(
        Json.pick(json, 'display_name', 'user_name'),
        Json.asString(owner['display_name'], Json.asString(owner['name'])),
      ),
      avatarUrl: Json.asString(Json.pick(json, 'avatar_url', 'avatar')),
      body: Json.asString(json['body']),
      mediaId: json['media_id'] == null ? null : Json.asInt(json['media_id']),
      expiresAt: Json.asDate(Json.pick(json, 'expires_at', 'expires')),
      createdAt: Json.asDate(Json.pick(json, 'created_at', 'created')),
      viewed: Json.asBool(json['viewed']),
      views: Json.asInt(json['views']),
    );
  }
}

/// A notification of this account.
class AppNotification {
  const AppNotification({
    required this.id,
    this.type = '',
    this.title = '',
    this.body = '',
    this.conversationId = 0,
    this.read = false,
    this.createdAt,
  });

  final int id;
  final String type;
  final String title;
  final String body;
  final int conversationId;
  final bool read;
  final DateTime? createdAt;

  factory AppNotification.fromJson(Map<String, dynamic> json) {
    final Object? payload = json['data'];
    final Map<String, dynamic> data =
        payload is Map ? Map<String, dynamic>.from(payload) : const <String, dynamic>{};
    return AppNotification(
      id: Json.asInt(json['id']),
      type: Json.asString(json['type']),
      title: Json.asString(json['title']),
      body: Json.asString(json['body']),
      conversationId: Json.asInt(Json.pick(json, 'conversation_id', 'conversationId'),
          Json.asInt(data['conversation_id'])),
      read: Json.asBool(json['read']),
      createdAt: Json.asDate(Json.pick(json, 'created_at', 'created')),
    );
  }
}

/// The signed-in account.
class Account {
  const Account({
    required this.id,
    this.name = '',
    this.username = '',
    this.avatarUrl = '',
    this.phone = '',
    this.verified = false,
  });

  final int id;
  final String name;
  final String username;
  final String avatarUrl;
  final String phone;
  final bool verified;

  factory Account.fromJson(Map<String, dynamic> json) {
    final Object? profile = json['profile'];
    final Map<String, dynamic> extra =
        profile is Map ? Map<String, dynamic>.from(profile) : const <String, dynamic>{};
    return Account(
      id: Json.asInt(json['id']),
      name: Json.asString(
        Json.pick(json, 'display_name', 'name'),
        Json.asString(extra['display_name']),
      ),
      username: Json.asString(Json.pick(json, 'username', 'handle')),
      avatarUrl: Json.asString(Json.pick(json, 'avatar_url', 'avatar')),
      phone: Json.asString(Json.pick(json, 'phone', 'phone_number')),
      verified: Json.asBool(json['verified']),
    );
  }
}
