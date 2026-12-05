import '../models.dart';
import 'api_client.dart';

/// The endpoints of the parts of the app that are not the chat: the
/// status updates, the feed, the groups, the wallet, the friends and the
/// business profiles.
class SocialApi {
  SocialApi(this._api);

  final ApiClient _api;

  // --- status ---------------------------------------------------------

  /// The status updates of the contacts.
  Future<List<StatusUpdate>> statuses() async {
    final ApiResponse response = await _api.get('/statuses');
    return _items(response).map(StatusUpdate.fromJson).toList();
  }

  /// The status updates of this account.
  Future<List<StatusUpdate>> ownStatuses() async {
    final ApiResponse response = await _api.get('/statuses/story/me');
    return _items(response).map(StatusUpdate.fromJson).toList();
  }

  /// Writes a status update.
  Future<void> postStatus({
    String body = '',
    int? mediaId,
    int? expiresInSeconds,
  }) async {
    await _api.post(
      '/statuses',
      <String, dynamic>{
        'body': body,
        if (mediaId != null) 'media_id': mediaId,
        if (expiresInSeconds != null) 'expires_in': expiresInSeconds,
      },
    );
  }

  /// Removes a status update.
  Future<void> deleteStatus(int id) async {
    await _api.delete('/statuses/$id');
  }

  // --- feed -----------------------------------------------------------

  /// The posts of the feed.
  Future<List<Map<String, dynamic>>> feed({int limit = 30}) async {
    final ApiResponse response =
        await _api.get('/posts', query: <String, dynamic>{'limit': limit});
    return _items(response);
  }

  /// Writes a post.
  Future<void> createPost({String body = '', int? mediaId}) async {
    await _api.post(
      '/posts',
      <String, dynamic>{
        'body': body,
        if (mediaId != null) 'media_id': mediaId,
      },
    );
  }

  /// Likes a post.
  Future<void> reactToPost(int postId, String reaction) async {
    await _api.post(
      '/posts/$postId/reactions',
      <String, dynamic>{'reaction': reaction},
    );
  }

  // --- groups ---------------------------------------------------------

  /// The groups of this account.
  Future<List<Map<String, dynamic>>> groups() async {
    final ApiResponse response = await _api.get('/groups');
    return _items(response);
  }

  /// One group with its members.
  Future<Map<String, dynamic>> group(int id) async {
    final ApiResponse response = await _api.get('/groups/$id');
    return response.map;
  }

  /// The members of a group.
  Future<List<Map<String, dynamic>>> groupMembers(int id) async {
    final ApiResponse response = await _api.get('/groups/$id/members');
    return _items(response);
  }

  /// Creates a group.
  Future<void> createGroup({required String title, String description = ''}) async {
    await _api.post(
      '/groups',
      <String, dynamic>{'title': title, 'description': description},
    );
  }

  // --- friends and contacts -------------------------------------------

  /// The friends of this account.
  Future<List<Map<String, dynamic>>> friends({int limit = 50}) async {
    final ApiResponse response =
        await _api.get('/friends', query: <String, dynamic>{'limit': limit});
    return _items(response);
  }

  /// The requests of this account.
  Future<List<Map<String, dynamic>>> friendRequests() async {
    final ApiResponse response = await _api.get('/friends/requests');
    return _items(response);
  }

  /// Searches for people.
  Future<List<Map<String, dynamic>>> searchUsers(String query, {int limit = 25}) async {
    final ApiResponse response =
        await _api.get('/users', query: <String, dynamic>{'q': query, 'limit': limit});
    return _items(response);
  }

  // --- wallet ---------------------------------------------------------

  /// The wallet of this account.
  Future<Map<String, dynamic>> wallet() async {
    final ApiResponse response = await _api.get('/wallet');
    return response.map;
  }

  /// The statement of the wallet.
  Future<List<Map<String, dynamic>>> statement() async {
    final ApiResponse response = await _api.get('/wallet/statement');
    return _items(response);
  }

  /// The packages that can be bought.
  Future<List<Map<String, dynamic>>> walletPackages() async {
    final ApiResponse response = await _api.get('/wallet/packages');
    return _items(response);
  }

  /// Sends coins to another account.
  Future<void> transfer({required int receiverId, required int amountUnits}) async {
    await _api.post(
      '/wallet/transfers',
      <String, dynamic>{'receiver_id': receiverId, 'amount_units': amountUnits},
    );
  }

  // --- business -------------------------------------------------------

  /// The business profiles.
  Future<List<Map<String, dynamic>>> businessProfiles() async {
    final ApiResponse response = await _api.get('/business/profiles');
    return _items(response);
  }

  /// One business profile.
  Future<Map<String, dynamic>> businessProfile(int id) async {
    final ApiResponse response = await _api.get('/business/profiles/$id');
    return response.map;
  }

  // --- notifications --------------------------------------------------

  /// The notifications of this account.
  Future<List<AppNotification>> notifications({int limit = 50}) async {
    final ApiResponse response = await _api.get(
      '/notifications',
      query: <String, dynamic>{'limit': limit},
    );
    return _items(response).map(AppNotification.fromJson).toList();
  }

  /// Marks a notification as read.
  Future<void> readNotification(int id) async {
    await _api.post('/notifications/$id/read', <String, dynamic>{});
  }

  List<Map<String, dynamic>> _items(ApiResponse response) {
    final List<Map<String, dynamic>> out = <Map<String, dynamic>>[];
    for (final Object? entry in response.items) {
      if (entry is Map) out.add(Map<String, dynamic>.from(entry));
    }
    return out;
  }
}
