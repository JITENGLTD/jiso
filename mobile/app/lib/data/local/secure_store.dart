import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// The keys and the tokens of the session.
///
/// The access token and the refresh token live in the keychain of the
/// phone, never in the plain preferences and never in the bundle.
class SecureStore {
  SecureStore({FlutterSecureStorage? storage})
      : _storage = storage ??
            const FlutterSecureStorage(
              aOptions: AndroidOptions(encryptedSharedPreferences: true),
              iOptions: IOSOptions(
                accessibility: KeychainAccessibility.first_unlock_this_device,
              ),
            );

  final FlutterSecureStorage _storage;

  static const String _accessKey = 'jiso.access_token';
  static const String _refreshKey = 'jiso.refresh_token';

  Future<String?> readAccessToken() => _storage.read(key: _accessKey);

  Future<String?> readRefreshToken() => _storage.read(key: _refreshKey);

  Future<void> writeTokens({required String accessToken, String? refreshToken}) async {
    await _storage.write(key: _accessKey, value: accessToken);
    if (refreshToken != null && refreshToken.isNotEmpty) {
      await _storage.write(key: _refreshKey, value: refreshToken);
    }
  }

  Future<void> clear() async {
    await _storage.delete(key: _accessKey);
    await _storage.delete(key: _refreshKey);
  }

  /// The private half of the encryption identity. It never leaves the
  /// phone and it is not part of the session.
  Future<String?> readIdentity() => _storage.read(key: 'jiso.identity');

  Future<void> writeIdentity(String value) =>
      _storage.write(key: 'jiso.identity', value: value);

  Future<void> clearIdentity() => _storage.delete(key: 'jiso.identity');
}
