import '../models.dart';
import 'api_client.dart';
import 'api_exception.dart';

/// The endpoints of the session.
class AuthApi {
  AuthApi(this._api);

  final ApiClient _api;

  /// Signs in.
  Future<Account> login({
    required String identifier,
    required String password,
    String? deviceId,
    String? deviceName,
  }) async {
    final ApiResponse response = await _api.post(
      '/auth/login',
      <String, dynamic>{
        'identifier': identifier,
        'password': password,
        if (deviceId != null) 'device_id': deviceId,
        if (deviceName != null) 'device_name': deviceName,
      },
      authenticated: false,
    );
    _storeTokens(response);
    return _account(response);
  }

  /// Creates an account and signs in.
  Future<Account> register({
    required String email,
    required String password,
    String? name,
    String? phone,
    String? username,
    String? deviceId,
    String? deviceName,
  }) async {
    final ApiResponse response = await _api.post(
      '/auth/register',
      <String, dynamic>{
        'email': email,
        'password': password,
        if (name != null) 'name': name,
        if (phone != null) 'phone': phone,
        if (username != null) 'username': username,
        // The terms are accepted by the person who signs up, so the
        // account is not asked to accept them again.
        'terms_accepted': true,
        if (deviceId != null) 'device_id': deviceId,
        if (deviceName != null) 'device_name': deviceName,
      },
      authenticated: false,
    );
    _storeTokens(response);
    return _account(response);
  }

  /// The account of this session.
  Future<Account> me() async {
    final ApiResponse response = await _api.get('/auth/me');
    final Object? raw = response.data;
    if (raw is Map) {
      final Map<String, dynamic> json = Map<String, dynamic>.from(raw);
      final Object? user = json['user'];
      if (user is Map) {
        return Account.fromJson(Map<String, dynamic>.from(user));
      }
      return Account.fromJson(json);
    }
    return const Account(id: 0);
  }

  /// The features that are switched on for this installation.
  Future<Map<String, dynamic>> features() async {
    final ApiResponse response = await _api.get('/auth/features');
    return response.map;
  }

  /// Ends the session on the server.
  Future<void> logout() async {
    try {
      await _api.post('/auth/logout', <String, dynamic>{});
    } on ApiException {
      // The local session is cleared anyway.
    }
  }

  void _storeTokens(ApiResponse response) {
    final Object? raw = response.map['tokens'];
    if (raw is! Map) return;
    final Map<String, dynamic> tokens = Map<String, dynamic>.from(raw);
    final String access = tokens['access_token']?.toString() ?? '';
    if (access.isEmpty) return;
    _api.setTokens(
      accessToken: access,
      refreshToken: tokens['refresh_token']?.toString(),
    );
  }

  Account _account(ApiResponse response) {
    final Object? raw = response.map['user'];
    if (raw is Map) return Account.fromJson(Map<String, dynamic>.from(raw));
    return const Account(id: 0);
  }
}
