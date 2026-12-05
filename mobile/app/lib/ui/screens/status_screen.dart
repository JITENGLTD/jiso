import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../../data/models.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';

/// The status updates of the contacts.
class StatusScreen extends StatefulWidget {
  const StatusScreen({super.key});

  @override
  State<StatusScreen> createState() => _StatusScreenState();
}

class _StatusScreenState extends State<StatusScreen> {
  List<StatusUpdate> _statuses = <StatusUpdate>[];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    try {
      final List<StatusUpdate> fresh = await services.socialApi.statuses();
      if (!mounted) return;
      setState(() {
        _statuses = fresh;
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
      appBar: AppBar(title: const Text('Status')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : _statuses.isEmpty
                ? const EmptyState(
                    icon: Icons.circle_outlined,
                    title: 'No status updates',
                    text: 'The status of your contacts shows up here.',
                  )
                : ListView.separated(
                    itemCount: _statuses.length,
                    separatorBuilder: (BuildContext context, int index) =>
                        Divider(height: 1, indent: 74, color: context.tokens.border),
                    itemBuilder: (BuildContext context, int index) {
                      final StatusUpdate status = _statuses[index];
                      return ListTile(
                        contentPadding:
                            const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                        leading: Avatar(
                          name: status.userName,
                          url: status.avatarUrl,
                          size: 52,
                        ),
                        title: Text(status.userName, style: context.texts.titleSmall),
                        subtitle: Text(
                          status.body.isEmpty ? 'A picture' : status.body,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                          style: context.texts.bodySmall,
                        ),
                        trailing: Text(
                          Fmt.chatStamp(status.createdAt),
                          style: TextStyle(
                            fontSize: 11,
                            color: context.tokens.textFaint,
                          ),
                        ),
                      );
                    },
                  ),
      ),
    );
  }
}
