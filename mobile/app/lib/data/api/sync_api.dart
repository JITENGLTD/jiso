import 'api_client.dart';

/// One page of the unified synchronisation.
class SyncDelta {
  const SyncDelta({
    required this.conversations,
    required this.messages,
    required this.notifications,
    required this.calls,
    required this.statuses,
    required this.cursors,
  });

  final List<Map<String, dynamic>> conversations;
  final List<Map<String, dynamic>> messages;
  final List<Map<String, dynamic>> notifications;
  final List<Map<String, dynamic>> calls;
  final List<Map<String, dynamic>> statuses;

  /// The cursors of the next round, as the server handed them out.
  final Map<String, String> cursors;

  bool get isEmpty =>
      conversations.isEmpty &&
      messages.isEmpty &&
      notifications.isEmpty &&
      calls.isEmpty &&
      statuses.isEmpty;
}

/// The endpoint that hands out everything that changed.
///
/// One request per tick instead of one request per collection: the
/// background service of the phone has to be gentle with the battery and
/// with the data of the user.
class SyncApi {
  SyncApi(this._api);

  final ApiClient _api;

  /// The changes since the cursors.
  ///
  /// The cursors are strings, because the conversations are compared by
  /// the moment of their last activity and not by an id. They are sent
  /// back exactly as the server handed them out.
  Future<SyncDelta> delta({
    Map<String, String> cursors = const <String, String>{},
  }) async {
    final ApiResponse response = await _api.get('/sync', query: cursors);
    final Map<String, dynamic> data = response.map;
    final Map<String, dynamic> meta = response.meta;

    final Map<String, String> next = <String, String>{};
    meta.forEach((String key, Object? value) {
      if (!key.startsWith('cursor_')) return;
      next[key] = value?.toString() ?? '';
    });

    return SyncDelta(
      conversations: _list(data['conversations']),
      messages: _list(data['messages']),
      notifications: _list(data['notifications']),
      calls: _list(data['calls']),
      statuses: _list(data['statuses']),
      cursors: next,
    );
  }

  List<Map<String, dynamic>> _list(Object? raw) {
    if (raw is! List) return const <Map<String, dynamic>>[];
    final List<Map<String, dynamic>> out = <Map<String, dynamic>>[];
    for (final Object? entry in raw) {
      if (entry is Map) out.add(Map<String, dynamic>.from(entry));
    }
    return out;
  }
}
