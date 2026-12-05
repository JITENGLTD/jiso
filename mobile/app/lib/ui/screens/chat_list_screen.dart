import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../../data/models.dart';
import '../../features/chat/chat_controllers.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';
import 'chat_screen.dart';

/// The list of the conversations.
class ChatsScreen extends StatefulWidget {
  const ChatsScreen({super.key});

  @override
  State<ChatsScreen> createState() => _ChatsScreenState();
}

class _ChatsScreenState extends State<ChatsScreen> {
  ChatListController? _controller;

  @override
  void initState() {
    super.initState();
    final AppServices services = context.read<AppServices>();
    _controller = ChatListController(services.chatRepository);
    _controller!.load();
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final ChatListController controller = _controller!;
    return ChangeNotifierProvider<ChatListController>.value(
      value: controller,
      child: Consumer<ChatListController>(
        builder: (BuildContext context, ChatListController state, Widget? child) {
          return Scaffold(
            appBar: AppBar(
              title: const Text('JiSo'),
              actions: <Widget>[
                IconButton(
                  tooltip: 'Contacts',
                  icon: const Icon(Icons.people_outline),
                  onPressed: () {
                    // The contacts live in their own screen.
                  },
                ),
              ],
            ),
            body: RefreshIndicator(
              onRefresh: () => state.load(refresh: true),
              child: state.conversations.isEmpty
                  ? (state.loading
                      ? const Center(child: CircularProgressIndicator())
                      : const EmptyState(
                          icon: Icons.chat_bubble_outline,
                          title: 'No conversations yet',
                          text:
                              'When somebody writes to you, the conversation shows up here.',
                        ))
                  : ListView.separated(
                      itemCount: state.conversations.length,
                      separatorBuilder: (BuildContext context, int index) =>
                          Divider(height: 1, indent: 78, color: context.tokens.border),
                      itemBuilder: (BuildContext context, int index) {
                        final Conversation conversation =
                            state.conversations[index];
                        return _ConversationTile(conversation: conversation);
                      },
                    ),
            ),
          );
        },
      ),
    );
  }
}

/// One conversation of the list.
class _ConversationTile extends StatelessWidget {
  const _ConversationTile({required this.conversation});

  final Conversation conversation;

  @override
  Widget build(BuildContext context) {
    final JiSoTokens tokens = context.tokens;
    return ListTile(
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
      leading: Avatar(
        name: conversation.title,
        url: conversation.avatarUrl,
        online: conversation.isOnline,
      ),
      title: Row(
        children: <Widget>[
          Expanded(
            child: Text(
              conversation.title.isEmpty ? 'JiSo' : conversation.title,
              style: context.texts.titleMedium,
              overflow: TextOverflow.ellipsis,
            ),
          ),
          if (conversation.encrypted)
            Padding(
              padding: const EdgeInsets.only(left: 4),
              child: Icon(Icons.lock, size: 13, color: tokens.shield),
            ),
          const SizedBox(width: 6),
          Text(
            Fmt.chatStamp(conversation.lastMessageAt),
            style: TextStyle(fontSize: 11.5, color: tokens.textFaint),
          ),
        ],
      ),
      subtitle: Padding(
        padding: const EdgeInsets.only(top: 2),
        child: Row(
          children: <Widget>[
            Expanded(
              child: Text(
                conversation.lastMessage,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  fontSize: 13.5,
                  color: conversation.unreadCount > 0
                      ? tokens.text
                      : tokens.textMuted,
                  fontWeight:
                      conversation.unreadCount > 0 ? FontWeight.w600 : FontWeight.w400,
                ),
              ),
            ),
            if (conversation.unreadCount > 0)
              Container(
                margin: const EdgeInsets.only(left: 8),
                padding:
                    const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
                decoration: BoxDecoration(
                  color: tokens.accentInk,
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Text(
                  conversation.unreadCount > 99
                      ? '99+'
                      : conversation.unreadCount.toString(),
                  style: const TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
                    color: Colors.white,
                  ),
                ),
              ),
          ],
        ),
      ),
      onTap: () {
        Navigator.of(context).push(MaterialPageRoute<void>(
          builder: (BuildContext context) => ChatScreen(
            conversationId: conversation.id,
            peerId: conversation.peerId,
            title: conversation.title,
            avatarUrl: conversation.avatarUrl,
          ),
        ));
      },
      onLongPress: () {
        // The menu of the conversation: pin and archive.
        showModalBottomSheet<void>(
          context: context,
          builder: (BuildContext context) => SafeArea(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                ListTile(
                  leading: const Icon(Icons.push_pin_outlined),
                  title: Text(conversation.pinned ? 'Unpin' : 'Pin'),
                  onTap: () {
                    Navigator.of(context).pop();
                    context.read<ChatListController>().pin(conversation);
                  },
                ),
                ListTile(
                  leading: const Icon(Icons.archive_outlined),
                  title: const Text('Archive'),
                  onTap: () {
                    Navigator.of(context).pop();
                    context.read<ChatListController>().archive(conversation);
                  },
                ),
              ],
            ),
          ),
        );
      },
    );
  }
}
