import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../widgets/empty_state.dart';

/// The wallet of the account.
class WalletScreen extends StatefulWidget {
  const WalletScreen({super.key});

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> {
  Map<String, dynamic> _wallet = <String, dynamic>{};
  List<Map<String, dynamic>> _statement = <Map<String, dynamic>>[];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    try {
      final Map<String, dynamic> wallet = await services.socialApi.wallet();
      final List<Map<String, dynamic>> statement =
          await services.socialApi.statement();
      if (!mounted) return;
      setState(() {
        _wallet = wallet;
        _statement = statement;
        _loading = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final Object? balance = _wallet['balance_units'] ?? _wallet['balance'];
    final String label = balance is num
        ? Fmt.coins(balance)
        : (balance ?? 0).toString() + ' coins';
    return Scaffold(
      appBar: AppBar(title: const Text('Wallet')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              children: <Widget>[
                Padding(
                  padding: const EdgeInsets.fromLTRB(18, 14, 18, 10),
                  child: Container(
                    padding: const EdgeInsets.all(20),
                    decoration: BoxDecoration(
                      color: JiSoColors.accent,
                      borderRadius: BorderRadius.circular(18),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: <Widget>[
                        const Text(
                          'Balance',
                          style: TextStyle(color: Colors.white70, fontSize: 13),
                        ),
                        const SizedBox(height: 6),
                        Text(
                          label,
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 26,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                if (_statement.isEmpty)
                  const Padding(
                    padding: EdgeInsets.only(top: 40),
                    child: EmptyState(
                      icon: Icons.receipt_long_outlined,
                      title: 'No movements yet',
                      text: 'The statement of the wallet shows up here.',
                    ),
                  )
                else
                  ..._statement.map((Map<String, dynamic> row) {
                    final Object? amount = row['amount_units'] ?? row['amount'];
                    final bool incoming = (amount is num) && amount >= 0;
                    return ListTile(
                      leading: Icon(
                        incoming ? Icons.south_west : Icons.north_east,
                        color: incoming ? context.tokens.success : context.tokens.danger,
                      ),
                      title: Text(
                        row['description']?.toString() ?? row['type']?.toString() ?? '',
                        style: context.texts.titleSmall,
                      ),
                      subtitle: Text(
                        Fmt.chatStamp(row['created_at'] ?? row['created_at_iso']),
                        style: context.texts.bodySmall,
                      ),
                      trailing: Text(
                        amount is num ? Fmt.coins(amount) : amount.toString(),
                        style: TextStyle(
                          fontWeight: FontWeight.w600,
                          color: incoming ? context.tokens.success : context.tokens.danger,
                        ),
                      ),
                    );
                  }),
                const SizedBox(height: 24),
              ],
            ),
    );
  }
}
