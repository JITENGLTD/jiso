import 'dart:async';

import 'package:app_links/app_links.dart';

/// A link that points into the app.
///
/// The paths are the same as the paths of the web client, so a link that
/// was shared on the web opens the same place in the app.
class DeepLink {
  const DeepLink(this.target, {this.id = '', this.handle = ''});

  final DeepLinkTarget target;
  final String id;
  final String handle;

  factory DeepLink.parse(Uri uri) {
    final List<String> parts = uri.pathSegments
        .where((String part) => part.isNotEmpty)
        .toList();
    if (parts.isEmpty) {
      return const DeepLink(DeepLinkTarget.home);
    }
    final String first = parts.first.toLowerCase();
    switch (first) {
      case 'chats':
      case 'chat':
        return DeepLink(
          DeepLinkTarget.conversation,
          id: parts.length > 1 ? parts[1] : '',
        );
      case 'groups':
      case 'group':
        return DeepLink(
          DeepLinkTarget.group,
          id: parts.length > 1 ? parts[1] : '',
        );
      case 'business':
        return DeepLink(
          DeepLinkTarget.business,
          id: parts.length > 1 ? parts[1] : '',
        );
      case 'feed':
        return const DeepLink(DeepLinkTarget.feed);
      case 'status':
        if (parts.length > 1) {
          return DeepLink(DeepLinkTarget.statusUpdate, id: parts[1]);
        }
        return const DeepLink(DeepLinkTarget.status);
      case 'call':
        return DeepLink(
          DeepLinkTarget.call,
          id: parts.length > 1 ? parts[1] : '',
        );
      case 'calls':
        return const DeepLink(DeepLinkTarget.calls);
      case 'friends':
      case 'contacts':
        return const DeepLink(DeepLinkTarget.contacts);
      case 'community':
        return const DeepLink(DeepLinkTarget.community);
      case 'emergency':
      case 'sos':
        return const DeepLink(DeepLinkTarget.emergency);
      case 'wallet':
        return const DeepLink(DeepLinkTarget.wallet);
      case 'profile':
        return const DeepLink(DeepLinkTarget.profile);
      case 'settings':
        return const DeepLink(DeepLinkTarget.settings);
      case 'u':
        return DeepLink(
          DeepLinkTarget.user,
          handle: parts.length > 1 ? parts[1] : '',
        );
      default:
        return const DeepLink(DeepLinkTarget.home);
    }
  }
}

/// The places a link can point to.
enum DeepLinkTarget {
  home,
  conversation,
  group,
  business,
  feed,
  status,
  statusUpdate,
  call,
  calls,
  contacts,
  community,
  emergency,
  wallet,
  profile,
  settings,
  user,
}

/// The listener of the links that open the app.
///
/// The links come from three places: the browser (App Links and
/// Universal Links), the shortcuts of the launcher and the push that
/// carries a link.
class DeepLinkRouter {
  DeepLinkRouter({AppLinks? appLinks}) : _appLinks = appLinks ?? AppLinks();

  final AppLinks _appLinks;

  final StreamController<DeepLink> _links =
      StreamController<DeepLink>.broadcast();

  /// The links that arrive.
  Stream<DeepLink> get links => _links.stream;

  StreamSubscription<Uri>? _subscription;

  /// Starts to listen.
  Future<void> start() async {
    _subscription = _appLinks.uriLinkStream.listen(
      (Uri uri) => _links.add(DeepLink.parse(uri)),
      onError: (Object _) {
        // A link that cannot be read is ignored.
      },
    );
    try {
      final Uri? initial = await _appLinks.getInitialLink();
      if (initial != null) _links.add(DeepLink.parse(initial));
    } catch (_) {
      // No link.
    }
  }

  /// Hands a link that came from a push or from the launcher to the app.
  void handle(String path) {
    try {
      _links.add(DeepLink.parse(Uri.parse(path)));
    } catch (_) {
      // A link that cannot be read is ignored.
    }
  }

  void dispose() {
    _subscription?.cancel();
    _links.close();
  }
}
