import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/theme.dart';
import '../../features/auth/auth_controller.dart';
import '../widgets/avatar.dart';
import 'settings_screen.dart';
import 'wallet_screen.dart';

/// The account of this phone.
class ProfileScreen extends StatelessWidget {
  const ProfileScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final AuthController auth = context.watch<AuthController>();
    final AppServices services = context.read<AppServices>();
    final String username = auth.account?.username ?? '';
    final String phone = auth.account?.phone ?? '';
    return Scaffold(
      appBar: AppBar(title: const Text('You')),
      body: ListView(
        children: <Widget>[
          Padding(
            padding: const EdgeInsets.fromLTRB(18, 12, 18, 18),
            child: Row(
              children: <Widget>[
                Avatar(
                  name: auth.account?.name ?? '',
                  url: auth.account?.avatarUrl ?? '',
                  size: 64,
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      Text(
                        auth.account?.name ?? 'JiSo',
                        style: context.texts.titleLarge,
                      ),
                      if (username.isNotEmpty)
                        Text('@' + username, style: context.texts.bodySmall),
                      if (phone.isNotEmpty)
                        Text(phone, style: context.texts.bodySmall),
                    ],
                  ),
                ),
              ],
            ),
          ),
          Divider(height: 1, color: context.tokens.border),
          ListTile(
            leading: const Icon(Icons.account_balance_wallet_outlined),
            title: const Text('Wallet'),
            subtitle: const Text('Coins, payments and the statement'),
            onTap: () {
              Navigator.of(context).push(MaterialPageRoute<void>(
                builder: (BuildContext context) => const WalletScreen(),
              ));
            },
          ),
          ListTile(
            leading: const Icon(Icons.settings_outlined),
            title: const Text('Settings'),
            subtitle: const Text('Appearance, notifications and encryption'),
            onTap: () {
              Navigator.of(context).push(MaterialPageRoute<void>(
                builder: (BuildContext context) => const SettingsScreen(),
              ));
            },
          ),
          ListTile(
            leading: const Icon(Icons.devices_outlined),
            title: const Text('Devices'),
            subtitle: Text(
              'This phone is registered for the push',
              style: context.texts.bodySmall,
            ),
          ),
          const Divider(height: 24),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 18),
            child: OutlinedButton.icon(
              onPressed: () async {
                await services.onSignedOut();
                await auth.signOut();
              },
              icon: const Icon(Icons.logout),
              label: const Text('Sign out'),
            ),
          ),
          const SizedBox(height: 24),
        ],
      ),
    );
  }
}
