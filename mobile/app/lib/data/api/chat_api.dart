import '../models.dart';
import 'api_client.dart';

/// The endpoints of the conversations.
class ChatApi {
  ChatApi(this._api);

  final ApiClient _api;

  /// The list of the conversations.
  Future<List<Conversation>> conversations({
    bool archived = false,
    int limit = 100,
  }) async {
    final ApiResponse response = await _api.get(
      '/conversations',
      query: <String, dynamic>{
        'archived': archived ? 1 : 0,
        'limit': limit,
      },
    );
    return response.items
        .whereType<Map>()
        .map((Map item) => Conversation.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  /// One page of the messages of a conversation.
  Future<List<Message>> messages(
    int conversationId, {
    int? sinceId,
    int limit = 50,
  }) async {
    final ApiResponse response = await _api.get(
      '/conversations/$conversationId/messages',
      query: <String, dynamic>{
        if (sinceId != null && sinceId > 0) 'since_id': sinceId,
        'limit': limit,
      },
    );
    return response.items
        .whereType<Map>()
        .map((Map item) => Message.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  /// Sends a message. The payload carries the client_msg_id, so a retry
  /// of the same message never arrives twice.
  Future<Message> send(int conversationId, Map<String, dynamic> payload) async {
    final ApiResponse response =
        await _api.post('/conversations/$conversationId/messages', payload);
    final Object? raw = response.data;
    if (raw is Map) return Message.fromJson(Map<String, dynamic>.from(raw));
    return const Message(id: 0, conversationId: 0, senderId: 0);
  }

  /// Tells the server that the messages were read.
  Future<void> markRead(int conversationId, int messageId) async {
    await _api.post(
      '/conversations/$conversationId/read',
      <String, dynamic>{'message_id': messageId},
    );
  }

  /// Tells the other side that this device is writing.
  Future<void> typing(int conversationId, bool typing) async {
    await _api.post(
      '/conversations/$conversationId/typing',
      <String, dynamic>{'typing': typing},
    );
  }

  /// The state of the typing of the other side.
  Future<bool> isTyping(int conversationId) async {
    final ApiResponse response =
        await _api.get('/conversations/$conversationId/typing');
    return response.map['typing'] == true;
  }

  /// Adds or removes a reaction.
  Future<void> react(int messageId, String reaction) async {
    await _api.post(
      '/messages/$messageId/reactions',
      <String, dynamic>{'reaction': reaction},
    );
  }

  /// Marks a message with a star.
  Future<void> star(int messageId, bool starred) async {
    if (starred) {
      await _api.post('/messages/$messageId/star', <String, dynamic>{});
    } else {
      await _api.delete('/messages/$messageId/star');
    }
  }

  /// Pins a conversation to the top of the list.
  Future<void> pin(int conversationId, bool pinned) async {
    await _api.post(
      '/conversations/$conversationId/pin',
      <String, dynamic>{'pinned': pinned},
    );
  }

  /// Puts a conversation into the archive.
  Future<void> archive(int conversationId, bool archived) async {
    await _api.post(
      '/conversations/$conversationId/archive',
      <String, dynamic>{'archived': archived},
    );
  }

  /// Removes a message.
  Future<void> deleteMessage(int messageId) async {
    await _api.delete('/messages/$messageId');
  }

  /// Searches in the messages.
  Future<List<Message>> search(String query) async {
    final ApiResponse response =
        await _api.get('/messages/search', query: <String, dynamic>{'q': query});
    return response.items
        .whereType<Map>()
        .map((Map item) => Message.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  /// Opens a conversation with a contact.
  Future<Conversation> openConversation({int? userId, String? title}) async {
    final ApiResponse response = await _api.post(
      '/conversations',
      <String, dynamic>{
        if (userId != null) 'user_id': userId,
        if (title != null) 'title': title,
      },
    );
    final Object? raw = response.data;
    if (raw is Map) {
      final Map<String, dynamic> json = Map<String, dynamic>.from(raw);
      final Object? conversation = json['conversation'];
      if (conversation is Map) {
        return Conversation.fromJson(Map<String, dynamic>.from(conversation));
      }
      return Conversation.fromJson(json);
    }
    return const Conversation(id: 0);
  }

  /// Uploads a picture or a video.
  Future<int> uploadMedia(String filePath, {String kind = 'image'}) async {
    final ApiResponse response = await _api.upload(
      '/media',
      filePath,
      fields: <String, String>{'kind': kind},
    );
    final Object? raw = response.data;
    if (raw is Map) {
      final Map<String, dynamic> json = Map<String, dynamic>.from(raw);
      final Object? media = json['media'];
      if (media is Map) {
        return Json.asInt(Map<String, dynamic>.from(media)['id']);
      }
      return Json.asInt(json['id']);
    }
    return 0;
  }

  /// The draft of a conversation.
  Future<String> draft(int conversationId) async {
    final ApiResponse response =
        await _api.get('/conversations/$conversationId/draft');
    return response.map['body']?.toString() ?? '';
  }

  /// Writes the draft of a conversation.
  Future<void> saveDraft(int conversationId, String body) async {
    await _api.put(
      '/conversations/$conversationId/draft',
      <String, dynamic>{'body': body},
    );
  }
}
