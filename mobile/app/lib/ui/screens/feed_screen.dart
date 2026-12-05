import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';

/// The feed of the posts.
class FeedScreen extends StatefulWidget {
  const FeedScreen({super.key});

  @override
  State<FeedScreen> createState() => _FeedScreenState();
}

class _FeedScreenState extends State<FeedScreen> {
  List<Map<String, dynamic>> _posts = <Map<String, dynamic>>[];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final AppServices services = context.read<AppServices>();
    try {
      final List<Map<String, dynamic>> fresh = await services.socialApi.feed();
      if (!mounted) return;
      setState(() {
        _posts = fresh;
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
      appBar: AppBar(title: const Text('Feed')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : _posts.isEmpty
                ? const EmptyState(
                    icon: Icons.dynamic_feed_outlined,
                    title: 'Nothing here yet',
                    text: 'The posts of the people you follow show up here.',
                  )
                : ListView.builder(
                    itemCount: _posts.length,
                    itemBuilder: (BuildContext context, int index) {
                      final Map<String, dynamic> post = _posts[index];
                      return _PostCard(post: post);
                    },
                  ),
      ),
    );
  }
}

/// One post of the feed.
class _PostCard extends StatelessWidget {
  const _PostCard({required this.post});

  final Map<String, dynamic> post;

  @override
  Widget build(BuildContext context) {
    final String body = post['body']?.toString() ?? '';
    final String name = post['display_name']?.toString() ??
        post['author_name']?.toString() ??
        'JiSo';
    final String avatar = post['avatar_url']?.toString() ?? '';
    final DateTime? created = Fmt.parse(post['created_at']);
    return Card(
      margin: const EdgeInsets.fromLTRB(12, 8, 12, 4),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Row(
              children: <Widget>[
                Avatar(name: name, url: avatar, size: 40),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      Text(name, style: context.texts.titleSmall),
                      Text(
                        Fmt.chatStamp(created),
                        style: TextStyle(
                          fontSize: 11,
                          color: context.tokens.textFaint,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            if (body.isNotEmpty) ...<Widget>[
              const SizedBox(height: 10),
              Text(body, style: context.texts.bodyLarge),
            ],
          ],
        ),
      ),
    );
  }
}
