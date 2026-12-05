import 'dart:convert';

import '../data/local/secure_store.dart';
import 'e2ee.dart';

/// The identity of this device.
///
/// The private half lives in the keychain of the phone and is never sent
/// to the server. The public half is published so that a contact can
/// derive the same shared key.
class KeyVault {
  KeyVault(this._store);

  final SecureStore _store;
  DeviceIdentity? _identity;

  /// The identity of this device, created on the first use.
  Future<DeviceIdentity> identity() async {
    if (_identity != null) return _identity!;
    final String? stored = await _store.readIdentity();
    if (stored != null && stored.isNotEmpty) {
      try {
        final Object? decoded = jsonDecode(stored);
        if (decoded is Map) {
          _identity = DeviceIdentity.fromJson(Map<String, dynamic>.from(decoded));
          return _identity!;
        }
      } catch (_) {
        // A damaged identity is replaced by a new one.
      }
    }
    final DeviceIdentity created = DeviceIdentity.generate();
    await _store.writeIdentity(jsonEncode(created.toJson()));
    _identity = created;
    return created;
  }

  /// Forgets the identity. The next contact that is opened will not be
  /// able to read the old messages any more.
  Future<void> reset() async {
    await _store.clearIdentity();
    _identity = null;
  }
}
