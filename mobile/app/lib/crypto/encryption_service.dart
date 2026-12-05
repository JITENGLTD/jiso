import 'dart:convert';
import 'dart:typed_data';

import '../data/api/api_client.dart';
import '../data/api/api_exception.dart';
import '../data/local/preferences.dart';
import 'e2ee.dart';
import 'key_vault.dart';

/// The end-to-end encryption of the conversations.
///
/// A port of public/assets/js/e2e.js of the web client. The device
/// publishes its public key, a contact publishes its own, and both sides
/// derive the same shared key from their two private keys. When a contact
/// has published nothing yet, the message goes out in the clear and the
/// conversation stays in the amber state - the same rule the web client
/// uses, so a contact that switches from the phone to the browser can
/// read the messages of both.
class EncryptionService {
  EncryptionService({
    required ApiClient api,
    required KeyVault vault,
    Preferences? preferences,
  })  : _api = api,
        _vault = vault,
        _preferences = preferences ?? Preferences();

  final ApiClient _api;
  final KeyVault _vault;
  final Preferences _preferences;

  final Map<int, Uint8List> _keyCache = <int, Uint8List>{};
  final Map<int, DateTime> _withoutKey = <int, DateTime>{};

  /// How long a "this contact has no key" answer is trusted.
  static const Duration missingKeyTtl = Duration(seconds: 60);

  bool _publishing = false;
  int _publishedFor = 0;

  /// The identity of this device.
  Future<DeviceIdentity> identity() => _vault.identity();

  /// Publishes the identity key of this device.
  ///
  /// The key belongs to the account that is signed in, so another account
  /// publishes its own key and forgets the keys of the last one.
  Future<bool> publishDeviceKey() async {
    if (_publishing) return false;
    _publishing = true;
    try {
      final DeviceIdentity identity = await _vault.identity();
      final String publicKey = jsonEncode(identity.publicJwk);
      final String deviceId = await _preferences.deviceId();
      final String deviceName = await _preferences.deviceName();
      await _api.post('/encryption/device-keys', <String, dynamic>{
        'device_id': deviceId,
        'device_name': deviceName,
        'identity_key': publicKey,
        // The device publishes one key; the server keeps it as the
        // identity of the device and as the prekey a contact encrypts to.
        'signed_prekey': publicKey,
      });
      // The safety number is built from the keys of this table, so the key
      // is published there as well.
      await _api.post('/encryption/keys', <String, dynamic>{
        'device_id': deviceId,
        'public_key': publicKey,
        'key_type': 'p256',
      });
      _publishedFor = 1;
      return true;
    } on ApiException {
      // A failed attempt is not remembered: the next one tries again.
      return false;
    } finally {
      _publishing = false;
    }
  }

  /// True when the server knows the key of this device.
  Future<bool> deviceKeyIsPublished() async {
    try {
      final ApiResponse response = await _api.get('/encryption/keys');
      final List<dynamic> keys = response.map['device_keys'] as List? ?? const <dynamic>[];
      final String deviceId = await _preferences.deviceId();
      for (final Object? entry in keys) {
        if (entry is! Map) continue;
        final Map<String, dynamic> key = Map<String, dynamic>.from(entry);
        if (key['device_id'] == deviceId && (key['identity_key'] ?? '').toString().isNotEmpty) {
          return true;
        }
      }
      return false;
    } on ApiException {
      return false;
    }
  }

  /// The shared key with a contact, or null when the contact has not
  /// published a key yet.
  Future<Uint8List?> sharedKeyFor(int peerUserId) async {
    if (peerUserId <= 0) return null;
    final Uint8List? cached = _keyCache[peerUserId];
    if (cached != null) return cached;

    final DateTime? checkedAt = _withoutKey[peerUserId];
    if (checkedAt != null && DateTime.now().difference(checkedAt) < missingKeyTtl) {
      return null;
    }

    try {
      final ApiResponse response =
          await _api.get('/encryption/users/$peerUserId/keys');
      final List<dynamic> keys =
          response.map['device_keys'] as List? ?? const <dynamic>[];
      Map<String, dynamic>? usable;
      for (final Object? entry in keys) {
        if (entry is! Map) continue;
        final Map<String, dynamic> key = Map<String, dynamic>.from(entry);
        final Object? identity = key['identity_key'];
        if (identity == null || identity.toString().isEmpty) continue;
        usable = key;
        break;
      }
      if (usable == null) {
        _withoutKey[peerUserId] = DateTime.now();
        return null;
      }
      final Map<String, dynamic> jwk = E2ee.decodePublicJwk(usable['identity_key']);
      final DeviceIdentity identity = await _vault.identity();
      final Uint8List key = identity.sharedKeyWith(jwk);
      _keyCache[peerUserId] = key;
      return key;
    } on ApiException {
      return null;
    } on FormatException {
      return null;
    }
  }

  /// Encrypts a text for a contact.
  ///
  /// The answer is the pair that the server expects: the JSON string for
  /// body_ciphertext and the nonce on its own.
  Future<Map<String, String>?> encryptText(int peerUserId, String text) async {
    final Uint8List? key = await sharedKeyFor(peerUserId);
    if (key == null) return null;
    try {
      final EncryptedBody encrypted = await E2ee.encrypt(text, key);
      return <String, String>{
        'body_ciphertext': jsonEncode(encrypted.toPayload()),
        'nonce': encrypted.nonce,
      };
    } catch (_) {
      return null;
    }
  }

  /// Reads an incoming message.
  ///
  /// Returns null when the message cannot be read, for example because
  /// the contact published a new key in the meantime.
  Future<String?> decryptMessage(int peerUserId, Map<String, dynamic> message) async {
    if (!EncryptionService.isEncrypted(message)) {
      return message['body']?.toString() ?? '';
    }
    final Object? raw = message['body_ciphertext'];
    String ciphertext = raw?.toString() ?? '';
    String nonce = message['nonce']?.toString() ?? '';
    if (ciphertext.isNotEmpty) {
      try {
        final Object? parsed = jsonDecode(ciphertext);
        if (parsed is Map) {
          final Map<String, dynamic> payload = Map<String, dynamic>.from(parsed);
          ciphertext = payload['ciphertext']?.toString() ?? ciphertext;
          nonce = payload['iv']?.toString() ?? nonce;
        }
      } catch (_) {
        // The body is the ciphertext itself.
      }
    }
    if (ciphertext.isEmpty) return null;
    final Uint8List? key = await sharedKeyFor(peerUserId);
    if (key == null) return null;
    try {
      return await E2ee.decrypt(
        EncryptedBody(ciphertext: ciphertext, nonce: nonce),
        key,
      );
    } catch (_) {
      return null;
    }
  }

  /// True when the message carries a ciphertext.
  static bool isEncrypted(Map<String, dynamic> message) {
    final Object? meta = message['meta'];
    final Map<String, dynamic> detail =
        meta is Map ? Map<String, dynamic>.from(meta) : const <String, dynamic>{};
    if (message['e2e'] == true) return true;
    if (detail['e2e'] == true) return true;
    if (message['client_encrypted'] == true) return true;
    return (message['nonce']?.toString() ?? '').isNotEmpty;
  }

  /// The safety number of a contact.
  Future<String> safetyNumber(int peerUserId) async {
    final DeviceIdentity identity = await _vault.identity();
    final String own = identity.fingerprint;
    try {
      final ApiResponse response =
          await _api.get('/encryption/safety-number/$peerUserId');
      final String fromServer = response.map['safety_number']?.toString() ?? '';
      if (fromServer.isNotEmpty) return fromServer;
    } on ApiException {
      // The server does not always know the number; the local one is
      // built from the same two fingerprints.
    }
    try {
      final ApiResponse response =
          await _api.get('/encryption/users/$peerUserId/keys');
      final List<dynamic> keys =
          response.map['device_keys'] as List? ?? const <dynamic>[];
      for (final Object? entry in keys) {
        if (entry is! Map) continue;
        final Object? identityKey = entry['identity_key'];
        if (identityKey == null) continue;
        final Map<String, dynamic> jwk = E2ee.decodePublicJwk(identityKey);
        return E2ee.safetyNumber(own, E2ee.fingerprintOf(jwk));
      }
    } on ApiException {
      // Fall through to the unknown number.
    }
    return E2ee.safetyNumber(own, '0000 0000');
  }

  /// Forgets a cached shared key.
  void forgetKey(int peerUserId) {
    _keyCache.remove(peerUserId);
    _withoutKey.remove(peerUserId);
  }

  /// Forgets every cached key.
  void forgetAll() {
    _keyCache.clear();
    _withoutKey.clear();
  }
}
