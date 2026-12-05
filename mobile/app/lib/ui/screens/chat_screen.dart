import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app_services.dart';
import '../../core/theme.dart';
import '../../data/models.dart';
import '../../features/auth/auth_controller.dart';
import '../../features/chat/chat_controllers.dart';
import '../widgets/avatar.dart';
import '../widgets/empty_state.dart';
import '../widgets/message_bubble.dart';

/// One conversation.
class ChatScreen extends StatefulWidget {
  const ChatScreen({
    super.key,
    required this.conversationId,
    this.peerId = 0,
    this.title = '',
    this.avatarUrl = '',
  });

  final int conversationId;
  final int peerId;
  final String title;
  final String avatarUrl;

  @override
  State<ChatScreen> createState() => _ChatScreenState();
}

class _ChatScreenState extends State<ChatScreen> {
  final TextEditingController _input = TextEditingController();
  final ScrollController _scroll = ScrollController();
  ChatController? _controller;
  Timer? _poll;

  @override
  void initState() {
    super.initState();
    final AppServices services = context.read<AppServices>();
    _controller = ChatController(
      services.chatRepository,
      widget.conversationId,
      peerId: widget.peerId,
    );
    _controller!.load();
    // While the conversation is open the phone asks for the new messages.
    _poll = Timer.periodic(const Duration(seconds: 5), (Timer timer) {
      _controller?.load();
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    _input.dispose();
    _scroll.dispose();
    _controller?.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final String text = _input.text;
    if (text.trim().isEmpty) return;
    _input.clear();
    await _controller?.send(text, peerId: widget.peerId);
    if (_scroll.hasClients) {
      _scroll.animateTo(
        _scroll.position.maxScrollExtent,
        duration: const Duration(milliseconds: 220),
        curve: Curves.easeOut,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final ChatController controller = _controller!;
    return ChangeNotifierProvider<ChatController>.value(
      value: controller,
      child: Consumer<ChatController>(
        builder: (BuildContext context, ChatController state, Widget? child) {
          return Scaffold(
            appBar: AppBar(
              titleSpacing: 0,
              title: Row(
                children: <Widget>[
                  Avatar(name: widget.title, url: widget.avatarUrl, size: 34),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: <Widget>[
                        Text(
                          widget.title.isEmpty ? 'JiSo' : widget.title,
                          style: context.texts.titleMedium,
                          overflow: TextOverflow.ellipsis,
                        ),
                        if (widget.peerId > 0)
                          Text(
                            'Encrypted on this device',
                            style: TextStyle(
                              fontSize: 11,
                              color: context.tokens.shield,
                            ),
                          ),
                      ],
                    ),
                  ),
                ],
              ),
              actions: <Widget>[
                IconButton(
                  tooltip: 'Call',
                  icon: const Icon(Icons.videocam_outlined),
                  onPressed: () {
                    // The call is started from the contact.
                  },
                ),
              ],
            ),
            body: Column(
              children: <Widget>[
                Expanded(
                  child: state.messages.isEmpty
                      ? const EmptyState(
                          icon: Icons.chat_bubble_outline,
                          title: 'No messages yet',
                          text: 'Say hello.',
                        )
                      : ListView.builder(
                          controller: _scroll,
                          padding: const EdgeInsets.symmetric(vertical: 10),
                          itemCount: state.messages.length,
                          itemBuilder: (BuildContext context, int index) {
                            final Message message = state.messages[index];
                            final bool mine = message.senderId == _myId(context);
                            return MessageBubble(
                              message: message,
                              mine: mine,
                              decrypted: state.bodyOf(message),
                              peerName: widget.title,
                            );
                          },
                        ),
                ),
                _Composer(input: _input, onSend: _send),
              ],
            ),
          );
        },
      ),
    );
  }

  int _myId(BuildContext context) {
    final AuthController auth = context.read<AuthController>();
    return auth.account?.id ?? 0;
  }
}

/// The bar at the bottom of a conversation.
class _Composer extends StatelessWidget {
  const _Composer({required this.input, required this.onSend});

  final TextEditingController input;
  final Future<void> Function() onSend;

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      top: false,
      child: Container(
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 10),
        decoration: BoxDecoration(
          color: context.scheme.surface,
          border: Border(top: BorderSide(color: context.tokens.border)),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: <Widget>[
            Expanded(
              child: TextField(
                controller: input,
                minLines: 1,
                maxLines: 5,
                textInputAction: TextInputAction.send,
                onSubmitted: (String _) => onSend(),
                decoration: InputDecoration(
                  hintText: 'Write a message',
                  fillColor: context.tokens.surface2,
                  isDense: true,
                ),
              ),
            ),
            const SizedBox(width: 8),
            IconButton.filled(
              onPressed: onSend,
              icon: const Icon(Icons.send_rounded),
              style: IconButton.styleFrom(
                backgroundColor: JiSoColors.accent,
                foregroundColor: Colors.white,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
