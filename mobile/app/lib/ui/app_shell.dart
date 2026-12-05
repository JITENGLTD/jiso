import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../app_services.dart';
import '../features/deeplinks/deep_link_router.dart';
import 'screens/call_screen.dart';
import 'screens/calls_screen.dart';
import 'screens/chat_list_screen.dart';
import 'screens/chat_screen.dart';
import 'screens/contacts_screen.dart';
import 'screens/feed_screen.dart';
import 'screens/profile_screen.dart';
import 'screens/status_screen.dart';

/// The frame of the app: the five places the app lives in.
class AppShell extends StatefulWidget {
  const AppShell({super.key});

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  final GlobalKey<NavigatorState> _navigator = GlobalKey<NavigatorState>();
  int _index = 0;
  StreamSubscription<DeepLink>? _linkSubscription;

  @override
  void initState() {
    super.initState();
    final DeepLinkRouter links = context.read<AppServices>().deepLinks;
    _linkSubscription = links.links.listen(_openLink);
  }

  @override
  void dispose() {
    _linkSubscription?.cancel();
    super.dispose();
  }

  /// Opens the place a link points to.
  void _openLink(DeepLink link) {
    final NavigatorState? navigator = _navigator.currentState;
    if (navigator == null) return;
    switch (link.target) {
      case DeepLinkTarget.conversation:
        if (link.id.isEmpty) return;
        navigator.push(MaterialPageRoute<void>(
          builder: (BuildContext context) => ChatScreen(
            conversationId: int.tryParse(link.id) ?? 0,
            peerId: 0,
            title: '',
          ),
        ));
        break;
      case DeepLinkTarget.call:
        if (link.id.isEmpty) return;
        navigator.push(MaterialPageRoute<void>(
          builder: (BuildContext context) => CallScreen(roomCode: link.id),
        ));
        break;
      case DeepLinkTarget.feed:
        setState(() => _index = 2);
        break;
      case DeepLinkTarget.status:
        setState(() => _index = 1);
        break;
      case DeepLinkTarget.calls:
        setState(() => _index = 3);
        break;
      case DeepLinkTarget.contacts:
        navigator.push(MaterialPageRoute<void>(
          builder: (BuildContext context) => const ContactsScreen(),
        ));
        break;
      case DeepLinkTarget.profile:
      case DeepLinkTarget.settings:
      case DeepLinkTarget.user:
        navigator.push(MaterialPageRoute<void>(
          builder: (BuildContext context) => const ProfileScreen(),
        ));
        break;
      default:
        break;
    }
  }

  @override
  Widget build(BuildContext context) {
    final List<Widget> screens = <Widget>[
      const ChatsScreen(),
      const StatusScreen(),
      const FeedScreen(),
      const CallsScreen(),
      const ProfileScreen(),
    ];
    return Scaffold(
      body: Navigator(
        key: _navigator,
        onGenerateRoute: (RouteSettings settings) {
          return MaterialPageRoute<void>(
            builder: (BuildContext context) => screens[_index],
            settings: settings,
          );
        },
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _index,
        onDestinationSelected: (int index) => setState(() => _index = index),
        destinations: const <NavigationDestination>[
          NavigationDestination(
            icon: Icon(Icons.chat_bubble_outline),
            selectedIcon: Icon(Icons.chat_bubble),
            label: 'Chats',
          ),
          NavigationDestination(
            icon: Icon(Icons.circle_outlined),
            selectedIcon: Icon(Icons.circle),
            label: 'Status',
          ),
          NavigationDestination(
            icon: Icon(Icons.dynamic_feed_outlined),
            selectedIcon: Icon(Icons.dynamic_feed),
            label: 'Feed',
          ),
          NavigationDestination(
            icon: Icon(Icons.call_outlined),
            selectedIcon: Icon(Icons.call),
            label: 'Calls',
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: 'You',
          ),
        ],
      ),
    );
  }
}
