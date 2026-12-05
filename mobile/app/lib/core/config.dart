import 'dart:io' show Platform;

/// Build-time configuration of the app.
///
/// Every value can be overridden at build time with --dart-define, so the
/// same source tree can be pointed at a staging host or a local server:
///
///     flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8080/api/v1
library;

class AppConfig {
  const AppConfig._();

  /// The base of the JSON API. The web client uses the same paths.
  static const String apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://jiso.istop.com.ng/api/v1',
  );

  /// The public address of the installation. Used for the links that the
  /// app shares and for the absolute URLs of the media.
  static const String webBaseUrl = String.fromEnvironment(
    'WEB_BASE_URL',
    defaultValue: 'https://jiso.istop.com.ng',
  );

  /// How long a single request may take before it is given up on.
  static const int requestTimeoutSeconds = int.fromEnvironment(
    'REQUEST_TIMEOUT_SECONDS',
    defaultValue: 20,
  );

  /// The interval of the background synchronisation while the app is
  /// open. The interval of the background service is set by the platform
  /// (Android foreground service, iOS background refresh).
  static const int foregroundSyncSeconds = int.fromEnvironment(
    'FOREGROUND_SYNC_SECONDS',
    defaultValue: 25,
  );

  /// The version that is reported to the backend when the device token is
  /// registered. Overridden by the build pipeline.
  static const String appVersion = String.fromEnvironment(
    'APP_VERSION',
    defaultValue: '1.0.0',
  );

  /// The platform name that the backend stores with the device token.
  static String get platform => Platform.isIOS ? 'ios' : 'android';

  /// How many messages are asked for in one page.
  static const int pageSize = 50;
}
