import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/theme.dart';

/// The settings of the app.
class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  String _theme = 'system';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    final String mode = await services.preferences.themeMode();
    if (!mounted) return;
    setState(() => _theme = mode);
  }

  Future<void> _setTheme(String mode) async {
    final AppServices services = context.read<AppServices>();
    await services.preferences.setThemeMode(mode);
    if (!mounted) return;
    setState(() => _theme = mode);
  }

  @override
  Widget build(BuildContext context) {
    final AppServices services = context.read<AppServices>();
    return Scaffold(
      appBar: AppBar(title: const Text('Settings')),
      body: ListView(
        children: <Widget>[
          Padding(
            padding: const EdgeInsets.fromLTRB(18, 16, 18, 8),
            child: Text('Appearance', style: context.texts.titleSmall),
          ),
          RadioListTile<String>(
            value: 'system',
            groupValue: _theme,
            onChanged: (String? value) {
              if (value != null) _setTheme(value);
            },
            title: const Text('Follow the phone'),
          ),
          RadioListTile<String>(
            value: 'light',
            groupValue: _theme,
            onChanged: (String? value) {
              if (value != null) _setTheme(value);
            },
            title: const Text('Light'),
          ),
          RadioListTile<String>(
            value: 'dark',
            groupValue: _theme,
            onChanged: (String? value) {
              if (value != null) _setTheme(value);
            },
            title: const Text('Dark'),
          ),
          const Divider(height: 24),
          Padding(
            padding: const EdgeInsets.fromLTRB(18, 0, 18, 8),
            child: Text('Encryption', style: context.texts.titleSmall),
          ),
          ListTile(
            leading: Icon(Icons.lock_outline, color: context.tokens.shield),
            title: const Text('End-to-end encryption'),
            subtitle: const Text(
              'The messages of a contact are encrypted on this phone. '
              'The server only stores the ciphertext.',
            ),
            isThreeLine: true,
          ),
          FutureBuilder<String>(
            future: services.encryption.identity().then(
                  (dynamic identity) => identity.fingerprint as String,
                ),
            builder: (BuildContext context, AsyncSnapshot<String> snapshot) {
              return ListTile(
                leading: const Icon(Icons.fingerprint),
                title: const Text('The key of this phone'),
                subtitle: Text(snapshot.data ?? '...'),
              );
            },
          ),
          const Divider(height: 24),
          Padding(
            padding: const EdgeInsets.fromLTRB(18, 0, 18, 8),
            child: Text('About', style: context.texts.titleSmall),
          ),
          const ListTile(
            leading: Icon(Icons.info_outline),
            title: Text('JiSo'),
            subtitle: Text('The version of the app is sent with the push token.'),
          ),
          const SizedBox(height: 24),
        ],
      ),
    );
  }
}
