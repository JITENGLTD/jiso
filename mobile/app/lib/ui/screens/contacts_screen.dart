import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/theme.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';

/// The contacts of the account.
class ContactsScreen extends StatefulWidget {
  const ContactsScreen({super.key});

  @override
  State<ContactsScreen> createState() => _ContactsScreenState();
}

class _ContactsScreenState extends State<ContactsScreen> {
  List<Map<String, dynamic>> _friends = <Map<String, dynamic>>[];
  List<Map<String, dynamic>> _results = <Map<String, dynamic>>[];
  bool _loading = true;
  String _query = '';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    try {
      final List<Map<String, dynamic>> fresh = await services.socialApi.friends();
      if (!mounted) return;
      setState(() {
        _friends = fresh;
        _loading = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  Future<void> _search(String query) async {
    setState(() => _query = query);
    if (query.trim().isEmpty) {
      setState(() => _results = <Map<String, dynamic>>[]);
      return;
    }
    final AppServices services = context.read<AppServices>();
    try {
      final List<Map<String, dynamic>> found =
          await services.socialApi.searchUsers(query.trim());
      if (!mounted) return;
      setState(() => _results = found);
    } catch (_) {
      // Nothing to show.
    }
  }

  @override
  Widget build(BuildContext context) {
    final List<Map<String, dynamic>> shown =
        _query.trim().isEmpty ? _friends : _results;
    return Scaffold(
      appBar: AppBar(title: const Text('Contacts')),
      body: Column(
        children: <Widget>[
          Padding(
            padding: const EdgeInsets.fromLTRB(14, 6, 14, 10),
            child: TextField(
              onChanged: _search,
              decoration: const InputDecoration(
                hintText: 'Search for a person',
                prefixIcon: Icon(Icons.search),
                isDense: true,
              ),
            ),
          ),
          Expanded(
            child: _loading
                ? const Center(child: CircularProgressIndicator())
                : shown.isEmpty
                    ? EmptyState(
                        icon: Icons.people_outline,
                        title: _query.trim().isEmpty
                            ? 'No contacts yet'
                            : 'Nobody found',
                        text: _query.trim().isEmpty
                            ? 'The people you talk to show up here.'
                            : 'Try another name.',
                      )
                    : ListView.separated(
                        itemCount: shown.length,
                        separatorBuilder:
                            (BuildContext context, int index) => Divider(
                          height: 1,
                          indent: 74,
                          color: context.tokens.border,
                        ),
                        itemBuilder: (BuildContext context, int index) {
                          final Map<String, dynamic> person = shown[index];
                          final String name = person['display_name']?.toString() ??
                              person['name']?.toString() ??
                              'JiSo';
                          final int id = int.tryParse(person['id']?.toString() ?? '') ?? 0;
                          return ListTile(
                            contentPadding:
                                const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
                            leading: Avatar(
                              name: name,
                              url: person['avatar_url']?.toString() ?? '',
                            ),
                            title: Text(name, style: context.texts.titleSmall),
                            subtitle: Text(
                              person['username']?.toString() ?? '',
                              style: context.texts.bodySmall,
                            ),
                            onTap: () async {
                              final AppServices services =
                                  context.read<AppServices>();
                              await services.chatRepository.openWith(id);
                              if (mounted) Navigator.of(context).pop();
                            },
                          );
                        },
                      ),
          ),
        ],
      ),
    );
  }
}
