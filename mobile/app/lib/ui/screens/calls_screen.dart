import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../../data/models.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';

/// The call log and the calls that are waiting.
class CallsScreen extends StatefulWidget {
  const CallsScreen({super.key});

  @override
  State<CallsScreen> createState() => _CallsScreenState();
}

class _CallsScreenState extends State<CallsScreen> {
  List<CallRecord> _calls = <CallRecord>[];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    try {
      final List<CallRecord> fresh = await services.callsApi.history();
      if (!mounted) return;
      setState(() {
        _calls = fresh;
        _loading = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Calls')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : _calls.isEmpty
                ? const EmptyState(
                    icon: Icons.call_outlined,
                    title: 'No calls yet',
                    text: 'The calls you make and receive show up here.',
                  )
                : ListView.separated(
                    itemCount: _calls.length,
                    separatorBuilder: (BuildContext context, int index) =>
                        Divider(height: 1, indent: 74, color: context.tokens.border),
                    itemBuilder: (BuildContext context, int index) {
                      final CallRecord call = _calls[index];
                      final bool outgoing = call.direction == 'outgoing';
                      final bool missed = call.status == 'missed';
                      return ListTile(
                        contentPadding:
                            const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                        leading: Avatar(
                          name: call.peerName,
                          url: call.avatarUrl,
                          size: 48,
                        ),
                        title: Text(
                          call.peerName.isEmpty ? 'JiSo' : call.peerName,
                          style: context.texts.titleSmall,
                        ),
                        subtitle: Row(
                          children: <Widget>[
                            Icon(
                              outgoing
                                  ? Icons.call_made
                                  : Icons.call_received,
                              size: 14,
                              color: missed ? context.tokens.danger : context.tokens.success,
                            ),
                            const SizedBox(width: 4),
                            Text(
                              missed
                                  ? 'Missed'
                                  : Fmt.chatStamp(call.startedAt),
                              style: TextStyle(
                                fontSize: 12,
                                color: missed
                                    ? context.tokens.danger
                                    : context.tokens.textMuted,
                              ),
                            ),
                          ],
                        ),
                      );
                    },
                  ),
      ),
    );
  }
}
