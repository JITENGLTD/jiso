import 'package:flutter/material.dart';

import '../../core/formatting.dart';
import '../../core/theme.dart';
import '../../data/models.dart';

/// One message of a conversation.
class MessageBubble extends StatelessWidget {
  const MessageBubble({
    super.key,
    required this.message,
    required this.mine,
    this.decrypted = '',
    this.showName = false,
    this.peerName = '',
  });

  final Message message;
  final bool mine;

  /// The text of the message after it was decrypted.
  final String decrypted;

  final bool showName;
  final String peerName;

  @override
  Widget build(BuildContext context) {
    final JiSoTokens tokens = context.tokens;
    final bool encrypted = message.isEncrypted;
    final String text = decrypted.isNotEmpty
        ? decrypted
        : message.body.isNotEmpty
            ? message.body
            : encrypted
                ? 'This message is encrypted.'
                : '';

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 3),
      child: Row(
        mainAxisAlignment:
            mine ? MainAxisAlignment.end : MainAxisAlignment.start,
        crossAxisAlignment: CrossAxisAlignment.end,
        children: <Widget>[
          if (!mine) const SizedBox(width: 8),
          Flexible(
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              decoration: BoxDecoration(
                color: mine ? tokens.bubbleOut : tokens.bubbleIn,
                borderRadius: BorderRadius.only(
                  topLeft: const Radius.circular(14),
                  topRight: const Radius.circular(14),
                  bottomLeft: Radius.circular(mine ? 14 : 4),
                  bottomRight: Radius.circular(mine ? 4 : 14),
                ),
                border: mine
                    ? null
                    : Border.all(color: tokens.border),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: <Widget>[
                  if (showName && !mine)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 2),
                      child: Text(
                        peerName,
                        style: TextStyle(
                          fontSize: 12,
                          fontWeight: FontWeight.w600,
                          color: tokens.accentInk,
                        ),
                      ),
                    ),
                  Row(
                    mainAxisSize: MainAxisSize.min,
                    children: <Widget>[
                      if (encrypted) ...<Widget>[
                        Icon(Icons.lock, size: 13, color: tokens.shield),
                        const SizedBox(width: 4),
                      ],
                      Flexible(
                        child: Text(
                          text,
                          style: TextStyle(
                            fontSize: 15,
                            height: 1.3,
                            color: context.scheme.onSurface,
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 2),
                  Row(
                    mainAxisSize: MainAxisSize.min,
                    children: <Widget>[
                      Text(
                        Fmt.messageStamp(message.createdAt),
                        style: TextStyle(fontSize: 10.5, color: tokens.textFaint),
                      ),
                      if (mine) ...<Widget>[
                        const SizedBox(width: 4),
                        Icon(
                          _stateIcon(),
                          size: 12,
                          color: message.state == MessageState.failed
                              ? tokens.danger
                              : tokens.textFaint,
                        ),
                      ],
                    ],
                  ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }

  IconData _stateIcon() {
    switch (message.state) {
      case MessageState.sending:
        return Icons.schedule;
      case MessageState.failed:
        return Icons.error_outline;
      default:
        return Icons.done_all;
    }
  }
}
