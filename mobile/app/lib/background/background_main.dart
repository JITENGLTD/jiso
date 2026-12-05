import 'dart:async';
import 'dart:ui';

import 'package:flutter/material.dart';

import '../app_services.dart';

/// The entry point of the background service of Android.
///
/// It runs in a Dart isolate without a window, which is what keeps the
/// phone in step with the server while the screen is off. The same
/// services do the work as in the app itself, so there is only one
/// implementation of the synchronisation and of the outbox.
@pragma('vm:entry-point')
void backgroundMain() {
  WidgetsFlutterBinding.ensureInitialized();
  DartPluginRegistrant.ensureInitialized();

  final AppServices services = AppServices();

  unawaited(() async {
    await services.bootstrap();
    // The service keeps the phone awake, so the loop below runs until
    // Android stops the service.
    while (true) {
      try {
        await services.syncEngine.tick();
        await services.outbox.flush();
      } catch (_) {
        // The service keeps going; the next round tries again.
      }
      await Future<void>.delayed(const Duration(seconds: 60));
    }
  }());
}
