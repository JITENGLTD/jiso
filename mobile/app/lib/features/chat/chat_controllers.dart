import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../data/api/api_exception.dart';
import '../../data/models.dart';
import '../chat/chat_repository.dart';

/// The list of the conversations.
class ChatListController extends ChangeNotifier {
  ChatListController(this._repository);

  final ChatRepository _repository;

  List<Conversation> _conversations = <Conversation>[];
  bool _busy = false;
  bool _loading = false;
  String? _error;

  List<Conversation> get conversations => _conversations;
  bool get busy => _busy;
  bool get loading => _loading;
  String? get error => _error;

  /// The number of messages that wait in all conversations.
  int get unreadTotal => _conversations.fold<int>(
        0,
        (int sum, Conversation item) => sum + item.unreadCount,
      );

  /// Reads the conversations.
  Future<void> load({bool refresh = false}) async {
    if (_loading) return;
    _loading = true;
    if (_conversations.isEmpty) _busy = true;
    notifyListeners();
    try {
      final List<Conversation> fresh =
          await _repository.conversations(useCache: !refresh);
      _conversations = fresh;
      _error = null;
    } on ApiException catch (error) {
      _error = error.message;
    }
    _busy = false;
    _loading = false;
    notifyListeners();
  }

  /// Pins a conversation.
  Future<void> pin(Conversation conversation) async {
    await _repository.pin(conversation.id, !conversation.pinned);
    await load(refresh: true);
  }

  /// Archives a conversation.
  Future<void> archive(Conversation conversation) async {
    await _repository.archive(conversation.id, true);
    await load(refresh: true);
  }
}

/// One conversation.
class ChatController extends ChangeNotifier {
  ChatController(this._repository, this.conversationId, {this.peerId = 0});

  final ChatRepository _repository;
  final int conversationId;

  /// The contact of the conversation, used to decrypt the messages.
  final int peerId;

  List<Message> _messages = <Message>[];
  Map<int, String> _decrypted = <int, String>{};
  int _senderId = 0;
  bool _loading = false;
  String? _error;
  Timer? _typingTimer;

  List<Message> get messages => _messages;
  bool get loading => _loading;
  String? get error => _error;

  /// The text of a message after it was decrypted.
  String bodyOf(Message message) =>
      _decrypted[message.id] ?? (message.isEncrypted ? '' : message.body);

  /// Reads the messages of the conversation.
  Future<void> load({int senderId = 0}) async {
    _senderId = senderId;
    _loading = true;
    notifyListeners();
    try {
      final List<Message> fresh = await _repository.messages(conversationId);
      _messages = fresh;
      _error = null;
      await _decryptAll();
    } on ApiException catch (error) {
      _error = error.message;
    }
    _loading = false;
    notifyListeners();
  }

  Future<void> _decryptAll() async {
    if (peerId <= 0) return;
    final Map<int, String> plain = <int, String>{};
    for (final Message message in _messages) {
      if (!message.isEncrypted) continue;
      final String text = await _repository.readBody(message, peerId);
      if (text.isNotEmpty) plain[message.id] = text;
    }
    if (plain.isEmpty) return;
    _decrypted = <int, String>{..._decrypted, ...plain};
  }

  /// Sends a text.
  Future<void> send(String text, {required int peerId}) async {
    final String trimmed = text.trim();
    if (trimmed.isEmpty) return;
    final Message local = await _repository.sendText(
      conversationId: conversationId,
      peerId: peerId,
      text: trimmed,
      senderId: _senderId,
    );
    _messages = <Message>[..._messages, local];
    notifyListeners();
  }

  /// Tells the server that the messages were read.
  Future<void> markRead() async {
    if (_messages.isEmpty) return;
    final Message last = _messages.last;
    if (last.id <= 0) return;
    await _repository.markRead(conversationId, last.id);
  }

  /// The id of the newest message, for the next poll.
  int get lastId {
    for (final Message message in _messages.reversed) {
      if (message.id > 0) return message.id;
    }
    return 0;
  }

  @override
  void dispose() {
    _typingTimer?.cancel();
    super.dispose();
  }
}
