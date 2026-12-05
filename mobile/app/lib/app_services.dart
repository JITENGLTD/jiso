import 'core/native_bridge.dart';
import 'crypto/encryption_service.dart';
import 'crypto/key_vault.dart';
import 'data/api/auth_api.dart';
import 'data/api/calls_api.dart';
import 'data/api/chat_api.dart';
import 'data/api/social_api.dart';
import 'data/api/sync_api.dart';
import 'data/api/api_client.dart';
import 'data/db/app_database.dart';
import 'data/local/preferences.dart';
import 'data/local/secure_store.dart';
import 'features/auth/auth_repository.dart';
import 'features/calls/call_service.dart';
import 'features/chat/chat_repository.dart';
import 'features/deeplinks/deep_link_router.dart';
import 'features/outbox/outbox.dart';
import 'features/push/push_service.dart';
import 'features/sync/sync_engine.dart';

/// The services of the app.
///
/// One place that builds everything, so that a screen only asks for the
/// service it needs and the app does not build two databases.
class AppServices {
  AppServices({ApiClient? api}) : api = api ?? ApiClient();

  final ApiClient api;

  late final SecureStore store = SecureStore();
  late final Preferences preferences = Preferences();
  late final AppDatabase database = AppDatabase();
  late final KeyVault keyVault = KeyVault(store);
  late final EncryptionService encryption = EncryptionService(
    api: api,
    vault: keyVault,
    preferences: preferences,
  );
  late final ChatApi chatApi = ChatApi(api);
  late final AuthApi authApi = AuthApi(api);
  late final SyncApi syncApi = SyncApi(api);
  late final CallsApi callsApi = CallsApi(api);
  late final SocialApi socialApi = SocialApi(api);
  late final Outbox outbox = Outbox(
    api: api,
    database: database,
    encryption: encryption,
  );
  late final ChatRepository chatRepository = ChatRepository(
    api: chatApi,
    database: database,
    encryption: encryption,
    outbox: outbox,
  );
  late final AuthRepository authRepository = AuthRepository(
    api: authApi,
    client: api,
    preferences: preferences,
  );
  late final SyncEngine syncEngine = SyncEngine(
    api: syncApi,
    database: database,
    preferences: preferences,
  );
  late final NativeBridge bridge = NativeBridge();
  late final PushService pushService = PushService(
    api: api,
    preferences: preferences,
    bridge: bridge,
  );
  late final DeepLinkRouter deepLinks = DeepLinkRouter();
  late final CallService callService = CallService(api: callsApi);

  /// Reads the session of the phone and opens the database.
  Future<void> bootstrap() async {
    await api.restore();
    await database.database;
    bridge.attach();
  }

  /// Starts the parts that run in the background.
  Future<void> startBackground() async {
    await deepLinks.start();
    await pushService.start();
    syncEngine.start();
    outbox.start();
  }

  /// Stops the background parts.
  void stopBackground() {
    syncEngine.stop();
    outbox.stop();
  }

  /// Everything that has to happen when the account changes.
  Future<void> onSignedIn() async {
    await pushService.start();
    await encryption.publishDeviceKey();
    syncEngine.start();
    outbox.start();
    await syncEngine.tick();
  }

  /// Everything that has to happen when the account leaves.
  Future<void> onSignedOut() async {
    stopBackground();
    await pushService.unregister();
    encryption.forgetAll();
  }
}
