import 'package:flutter/material.dart';

import 'app.dart';
import 'app_services.dart';

/// The start of the app.
///
/// The services are built once and handed to the app, so that the
/// database, the session and the synchronisation live as long as the app
/// does.
Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final AppServices services = AppServices();
  await services.bootstrap();
  runApp(JiSoApp(services: services));
}
