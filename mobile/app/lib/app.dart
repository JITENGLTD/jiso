import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import 'app_services.dart';
import 'core/theme.dart';
import 'features/auth/auth_controller.dart';
import 'ui/app_shell.dart';
import 'ui/screens/login_screen.dart';

/// The app.
class JiSoApp extends StatefulWidget {
  const JiSoApp({super.key, required this.services});

  final AppServices services;

  @override
  State<JiSoApp> createState() => _JiSoAppState();
}

class _JiSoAppState extends State<JiSoApp> {
  late final AuthController _auth =
      AuthController(widget.services.authRepository);

  @override
  void initState() {
    super.initState();
    _auth.addListener(_onAuthChanged);
    _auth.restore();
  }

  int? _lastAccountId;

  Future<void> _onAuthChanged() async {
    final int? id = _auth.account?.id;
    if (id == _lastAccountId) return;
    _lastAccountId = id;
    if (id != null) {
      await widget.services.onSignedIn();
    } else {
      await widget.services.onSignedOut();
    }
  }

  @override
  void dispose() {
    _auth.removeListener(_onAuthChanged);
    _auth.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: <SingleChildWidget>[
        Provider<AppServices>.value(value: widget.services),
        ChangeNotifierProvider<AuthController>.value(value: _auth),
      ],
      child: MaterialApp(
        title: 'JiSo',
        debugShowCheckedModeBanner: false,
        theme: JiSoTheme.light(),
        darkTheme: JiSoTheme.dark(),
        themeMode: ThemeMode.system,
        home: Consumer<AuthController>(
          builder: (BuildContext context, AuthController auth, Widget? child) {
            if (!auth.restored) {
              return const _BootScreen();
            }
            if (auth.account == null) {
              return const LoginScreen();
            }
            return const AppShell();
          },
        ),
      ),
    );
  }
}

/// What is shown while the session of the phone is read.
class _BootScreen extends StatelessWidget {
  const _BootScreen();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            Container(
              width: 76,
              height: 76,
              decoration: BoxDecoration(
                color: JiSoColors.accent,
                borderRadius: BorderRadius.circular(24),
              ),
              child: const Icon(
                Icons.chat_bubble_rounded,
                color: Colors.white,
                size: 38,
              ),
            ),
            const SizedBox(height: 18),
            Text('JiSo', style: context.texts.headlineSmall),
            const SizedBox(height: 18),
            const SizedBox(
              width: 22,
              height: 22,
              child: CircularProgressIndicator(strokeWidth: 2.4),
            ),
          ],
        ),
      ),
    );
  }
}
