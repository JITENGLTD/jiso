import '../../data/api/api_client.dart';
import '../../data/api/auth_api.dart';
import '../../data/local/preferences.dart';
import '../../data/models.dart';

/// The session of the app.
///
/// The tokens are kept by the API client, the same place the web client
/// keeps them, so that a refresh handshake works the same way.
class AuthRepository {
  AuthRepository({
    required AuthApi api,
    required ApiClient client,
    Preferences? preferences,
  })  : _api = api,
        _client = client,
        _preferences = preferences ?? Preferences();

  final AuthApi _api;
  final ApiClient _client;
  final Preferences _preferences;

  /// True when a session was found on the phone.
  Future<bool> hasSession() async {
    await _client.restore();
    return _client.hasSession;
  }

  /// Signs in.
  Future<Account> login(String identifier, String password) async {
    final String deviceId = await _preferences.deviceId();
    final String deviceName = await _preferences.deviceName();
    return _api.login(
      identifier: identifier,
      password: password,
      deviceId: deviceId,
      deviceName: deviceName,
    );
  }

  /// Creates an account.
  Future<Account> register({
    required String email,
    required String password,
    String? name,
    String? phone,
    String? username,
  }) async {
    final String deviceId = await _preferences.deviceId();
    final String deviceName = await _preferences.deviceName();
    return _api.register(
      email: email,
      password: password,
      name: name,
      phone: phone,
      username: username,
      deviceId: deviceId,
      deviceName: deviceName,
    );
  }

  /// The account of this session.
  Future<Account> me() => _api.me();

  /// The features that are switched on for this installation.
  Future<Map<String, dynamic>> features() => _api.features();

  /// Ends the session on the server and on the phone.
  Future<void> logout() async {
    await _api.logout();
    await _client.clearTokens();
  }
}
