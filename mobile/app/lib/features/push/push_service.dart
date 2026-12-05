import 'dart:async';
import 'dart:io';

import 'package:firebase_messaging/firebase_messaging.dart';

import '../../core/config.dart';
import '../../core/native_bridge.dart';
import '../../data/api/api_client.dart';
import '../../data/api/api_exception.dart';
import '../../data/local/preferences.dart';

/// A push that arrived.
class PushMessage {
  const PushMessage({
    required this.type,
    this.conversationId = 0,
    this.messageId = 0,
    this.title = '',
    this.body = '',
  });

  final String type;
  final int conversationId;
  final int messageId;
  final String title;
  final String body;

  factory PushMessage.fromData(Map<String, dynamic> data) {
    return PushMessage(
      type: data['type']?.toString() ?? '',
      conversationId: int.tryParse(data['conversation_id']?.toString() ?? '') ?? 0,
      messageId: int.tryParse(data['message_id']?.toString() ?? '') ?? 0,
      title: data['title']?.toString() ?? '',
      body: data['body']?.toString() ?? '',
    );
  }
}

/// The push of the phone.
///
/// The push carries no text of a message. It only says that something
/// changed, and the app asks the API for the details. That way the
/// message never travels through the push service, and the phone shows
/// the same text as the browser.
class PushService {
  PushService({
    required ApiClient api,
    required Preferences preferences,
    NativeBridge? bridge,
  })  : _api = api,
        _preferences = preferences,
        _bridge = bridge ?? NativeBridge();

  final ApiClient _api;
  final Preferences _preferences;
  final NativeBridge _bridge;

  final StreamController<PushMessage> _messages =
      StreamController<PushMessage>.broadcast();

  /// The pushes that arrived while the app was open.
  Stream<PushMessage> get messages => _messages.stream;

  String? _token;
  int _deviceId = 0;
  bool _started = false;

  /// Starts the push and registers the token of this phone.
  Future<void> start() async {
    if (_started) return;
    _started = true;

    _bridge.onPushTokenRefreshed((String token) {
      unawaited(register(token));
    });
    _bridge.onVoipTokenRefreshed((String token) {
      unawaited(registerVoip(token));
    });

    if (Platform.isAndroid) {
      try {
        final FirebaseMessaging messaging = FirebaseMessaging.instance;
        await messaging.requestPermission();
        final String? token = await messaging.getToken();
        if (token != null && token.isNotEmpty) {
          await register(token);
        }
        messaging.onTokenRefresh.listen((String token) {
          unawaited(register(token));
        });
        FirebaseMessaging.onMessage.listen((RemoteMessage message) {
          _messages.add(PushMessage.fromData(_data(message)));
        });
        FirebaseMessaging.onMessageOpenedApp.listen((RemoteMessage message) {
          _messages.add(PushMessage.fromData(_data(message)));
        });
        final RemoteMessage? initial = await messaging.getInitialMessage();
        if (initial != null) {
          _messages.add(PushMessage.fromData(_data(initial)));
        }
      } catch (_) {
        // Without the Firebase SDK the app polls instead of being woken up.
      }
      return;
    }

    final String? token = await _bridge.apnsToken();
    if (token != null && token.isNotEmpty) {
      await register(token);
    }
  }

  Map<String, dynamic> _data(RemoteMessage message) {
    final Map<String, dynamic> data = <String, dynamic>{};
    message.data.forEach((String key, Object? value) {
      data[key] = value?.toString() ?? '';
    });
    if (message.notification != null) {
      data['title'] = message.notification?.title ?? '';
      data['body'] = message.notification?.body ?? '';
    }
    return data;
  }

  /// Hands the token of this phone to the server.
  Future<bool> register(String token) async {
    _token = token;
    try {
      final ApiResponse response = await _api.post(
        '/device-tokens',
        <String, dynamic>{
          'token': token,
          'platform': AppConfig.platform,
          'device_name': await _preferences.deviceName(),
          'app_version': AppConfig.appVersion,
        },
      );
      final Object? raw = response.data;
      if (raw is Map) {
        final Map<String, dynamic> json = Map<String, dynamic>.from(raw);
        final Object? device = json['device'];
        final Map<String, dynamic> row =
            device is Map ? Map<String, dynamic>.from(device) : json;
        final int id = int.tryParse(row['id']?.toString() ?? '') ?? 0;
        if (id > 0) _deviceId = id;
      }
      return true;
    } on ApiException {
      return false;
    }
  }

  /// Hands the token of the calls to the server.
  ///
  /// On iOS the call comes in over PushKit, which has a token of its own.
  /// The server keeps it apart from the ordinary one and sends the calls
  /// with the VoIP type, which the ordinary token refuses.
  Future<bool> registerVoip(String token) async {
    try {
      await _api.post('/device-tokens', <String, dynamic>{
        'token': token,
        'platform': 'ios_voip',
        'device_name': await _preferences.deviceName(),
        'app_version': AppConfig.appVersion,
      });
      return true;
    } on ApiException {
      return false;
    }
  }

  /// Removes the token of this phone from the server.
  Future<void> unregister() async {
    if (_deviceId <= 0) return;
    try {
      await _api.delete('/device-tokens/$_deviceId');
    } on ApiException {
      // The token is removed on the next sign out anyway.
    }
  }

  void dispose() {
    _messages.close();
  }
}
