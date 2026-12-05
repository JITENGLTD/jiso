import 'package:flutter/services.dart';

/// The bridge to the parts of the app that the phone has to do itself.
///
/// Everything here is optional: when a method is not implemented on the
/// platform the app keeps working, it only loses the feature.
class NativeBridge {
  NativeBridge({MethodChannel? channel})
      : _channel = channel ?? const MethodChannel('jiso/native');

  final MethodChannel _channel;

  void Function(String)? _onToken;
  void Function(String)? _onVoipToken;

  /// The channel of the native side.
  static const MethodChannel channel = MethodChannel('jiso/native');

  /// Listens to the native side. It is called once, when the app starts.
  void attach() {
    _channel.setMethodCallHandler((MethodCall call) async {
      if (call.arguments is! String) return null;
      if (call.method == 'onPushToken') {
        _onToken?.call(call.arguments as String);
      } else if (call.method == 'onVoipToken') {
        _onVoipToken?.call(call.arguments as String);
      }
      return null;
    });
  }

  /// The handler of a token that changed in the background.
  void onPushTokenRefreshed(void Function(String token) handler) {
    _onToken = handler;
  }

  /// The handler of the token of the calls on iOS.
  void onVoipTokenRefreshed(void Function(String token) handler) {
    _onVoipToken = handler;
  }

  /// The token of APNs on iOS. On Android the token comes from the
  /// Firebase SDK, so this returns null there.
  Future<String?> apnsToken() async {
    try {
      final String? token =
          await _channel.invokeMethod<String>('getPushToken');
      if (token == null || token.isEmpty) return null;
      return token;
    } on MissingPluginException {
      return null;
    } on PlatformException {
      return null;
    }
  }

  /// Starts the foreground service of Android, so that the phone keeps
  /// synchronising with the screen off.
  Future<bool> startBackgroundSync() async {
    try {
      final bool? started =
          await _channel.invokeMethod<bool>('startBackgroundSync');
      return started ?? false;
    } on MissingPluginException {
      return false;
    } on PlatformException {
      return false;
    }
  }

  /// Stops the foreground service of Android.
  Future<bool> stopBackgroundSync() async {
    try {
      final bool? stopped =
          await _channel.invokeMethod<bool>('stopBackgroundSync');
      return stopped ?? false;
    } on MissingPluginException {
      return false;
    } on PlatformException {
      return false;
    }
  }

  /// Asks the platform to keep the CPU awake for a short moment, which
  /// the background service needs on the strict phones.
  Future<void> keepAwake(bool awake) async {
    try {
      await _channel.invokeMethod<bool>(
        'keepAwake',
        <String, dynamic>{'awake': awake},
      );
    } on MissingPluginException {
      // Nothing to do.
    } on PlatformException {
      // Nothing to do.
    }
  }

  /// The information of the phone, for the log of the app.
  Future<Map<String, dynamic>> deviceInfo() async {
    try {
      final Map<Object?, Object?>? info =
          await _channel.invokeMethod<Map<Object?, Object?>>('deviceInfo');
      if (info == null) return <String, dynamic>{};
      return Map<String, dynamic>.from(info);
    } on MissingPluginException {
      return <String, dynamic>{};
    } on PlatformException {
      return <String, dynamic>{};
    }
  }
}
