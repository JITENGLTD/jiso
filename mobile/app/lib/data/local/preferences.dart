import 'dart:math';

import 'package:shared_preferences/shared_preferences.dart';

/// The small settings that are not secret: the id of the device, the
/// cursors of the synchronisation and the appearance.
class Preferences {
  Preferences({SharedPreferences? preferences}) : _preferences = preferences;

  SharedPreferences? _preferences;

  Future<SharedPreferences> get _prefs async =>
      _preferences ??= await SharedPreferences.getInstance();

  static const String _deviceIdKey = 'jiso.device_id';
  static const String _deviceNameKey = 'jiso.device_name';
  static const String _themeKey = 'jiso.theme';
  static const String _cursorPrefix = 'jiso.cursor.';

  /// A stable id for this installation. The backend uses it to tell the
  /// devices of one account apart.
  Future<String> deviceId() async {
    final SharedPreferences prefs = await _prefs;
    String? id = prefs.getString(_deviceIdKey);
    if (id == null || id.isEmpty) {
      final Random random = Random.secure();
      id = 'mobile-' +
          DateTime.now().millisecondsSinceEpoch.toRadixString(36) + '-' +
          random.nextInt(1 << 32).toRadixString(36);
      await prefs.setString(_deviceIdKey, id);
    }
    return id;
  }

  /// A readable name of this device, shown to the contacts.
  Future<String> deviceName() async {
    final SharedPreferences prefs = await _prefs;
    final String? stored = prefs.getString(_deviceNameKey);
    if (stored != null && stored.isNotEmpty) return stored;
    final String name = 'JiSo on ' + (await defaultDeviceLabel());
    await prefs.setString(_deviceNameKey, name);
    return name;
  }

  Future<void> setDeviceName(String name) async {
    final SharedPreferences prefs = await _prefs;
    await prefs.setString(_deviceNameKey, name);
  }

  /// The name of the phone, as far as it can be read without a plugin.
  Future<String> defaultDeviceLabel() async => 'this phone';

  /// The appearance: system, light or dark.
  Future<String> themeMode() async {
    final SharedPreferences prefs = await _prefs;
    return prefs.getString(_themeKey) ?? 'system';
  }

  Future<void> setThemeMode(String mode) async {
    final SharedPreferences prefs = await _prefs;
    await prefs.setString(_themeKey, mode);
  }

  /// The cursor of one collection of the synchronisation.
  ///
  /// The cursor is a string, because the conversations are compared by
  /// the moment of their last activity and the messages by their id.
  Future<String> cursor(String name) async {
    final SharedPreferences prefs = await _prefs;
    return prefs.getString(_cursorPrefix + name) ?? '';
  }

  Future<void> setCursor(String name, String value) async {
    final SharedPreferences prefs = await _prefs;
    await prefs.setString(_cursorPrefix + name, value);
  }

  /// The moment of the last successful synchronisation.
  Future<DateTime?> lastSync() async {
    final SharedPreferences prefs = await _prefs;
    final int? stamp = prefs.getInt('jiso.last_sync');
    if (stamp == null) return null;
    return DateTime.fromMillisecondsSinceEpoch(stamp);
  }

  Future<void> setLastSync(DateTime value) async {
    final SharedPreferences prefs = await _prefs;
    await prefs.setInt('jiso.last_sync', value.millisecondsSinceEpoch);
  }
}
