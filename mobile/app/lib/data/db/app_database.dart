import 'package:path/path.dart' as path;
import 'package:sqflite/sqflite.dart';

/// The local database of the app.
///
/// It holds the conversations that were read, the messages that were
/// received and the outbox of the messages that still have to be sent.
/// The outbox is what makes an offline message possible: the message is
/// written here first and is only removed when the server has answered.
class AppDatabase {
  AppDatabase({this.fileName = 'jiso.db'});

  final String fileName;
  Database? _database;

  /// The open database.
  Future<Database> get database async {
    final Database? current = _database;
    if (current != null) return current;
    final String directory = await getDatabasesPath();
    final String file = path.join(directory, fileName);
    final Database opened = await openDatabase(
      file,
      version: AppDatabase.version,
      onCreate: (Database db, int version) async {
        await AppDatabase._create(db);
      },
      onConfigure: (Database db) async {
        await db.execute('PRAGMA foreign_keys = ON');
      },
    );
    _database = opened;
    return opened;
  }

  /// The version of the schema.
  static const int version = 1;

  /// Closes the database, so that the next call opens it again.
  Future<void> close() async {
    final Database? current = _database;
    _database = null;
    await current?.close();
  }

  static Future<void> _create(Database db) async {
    await db.execute('''
      CREATE TABLE IF NOT EXISTS conversations (
        id INTEGER PRIMARY KEY,
        title TEXT NOT NULL DEFAULT '',
        type TEXT NOT NULL DEFAULT 'direct',
        avatar_url TEXT NOT NULL DEFAULT '',
        peer_id INTEGER NOT NULL DEFAULT 0,
        last_message TEXT NOT NULL DEFAULT '',
        last_message_at TEXT,
        unread_count INTEGER NOT NULL DEFAULT 0,
        pinned INTEGER NOT NULL DEFAULT 0,
        archived INTEGER NOT NULL DEFAULT 0,
        e2e INTEGER NOT NULL DEFAULT 0,
        is_online INTEGER NOT NULL DEFAULT 0,
        updated_at TEXT
      )
    ''');
    await db.execute('''
      CREATE TABLE IF NOT EXISTS messages (
        id INTEGER PRIMARY KEY,
        conversation_id INTEGER NOT NULL,
        sender_id INTEGER NOT NULL DEFAULT 0,
        type TEXT NOT NULL DEFAULT 'text',
        body TEXT NOT NULL DEFAULT '',
        body_ciphertext TEXT NOT NULL DEFAULT '',
        nonce TEXT NOT NULL DEFAULT '',
        e2e INTEGER NOT NULL DEFAULT 0,
        media_id INTEGER,
        state TEXT NOT NULL DEFAULT 'sent',
        client_msg_id TEXT,
        created_at TEXT,
        deleted INTEGER NOT NULL DEFAULT 0,
        sort_key INTEGER NOT NULL DEFAULT 0
      )
    ''');
    await db.execute(
      'CREATE INDEX IF NOT EXISTS ix_messages_conversation '
      'ON messages (conversation_id, sort_key)',
    );
    await db.execute(
      'CREATE UNIQUE INDEX IF NOT EXISTS ux_messages_client_msg_id '
      'ON messages (client_msg_id) WHERE client_msg_id IS NOT NULL',
    );
    await db.execute('''
      CREATE TABLE IF NOT EXISTS outbox (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_msg_id TEXT NOT NULL UNIQUE,
        conversation_id INTEGER NOT NULL,
        peer_id INTEGER NOT NULL DEFAULT 0,
        type TEXT NOT NULL DEFAULT 'text',
        body TEXT NOT NULL DEFAULT '',
        body_ciphertext TEXT NOT NULL DEFAULT '',
        nonce TEXT NOT NULL DEFAULT '',
        media_id INTEGER,
        meta TEXT,
        attempts INTEGER NOT NULL DEFAULT 0,
        next_attempt_at INTEGER NOT NULL DEFAULT 0,
        state TEXT NOT NULL DEFAULT 'pending',
        last_error TEXT,
        created_at INTEGER NOT NULL
      )
    ''');
    await db.execute(
      'CREATE INDEX IF NOT EXISTS ix_outbox_state '
      'ON outbox (state, next_attempt_at)',
    );
    await db.execute('''
      CREATE TABLE IF NOT EXISTS calls (
        id INTEGER PRIMARY KEY,
        peer_id INTEGER NOT NULL DEFAULT 0,
        peer_name TEXT NOT NULL DEFAULT '',
        avatar_url TEXT NOT NULL DEFAULT '',
        direction TEXT NOT NULL DEFAULT 'outgoing',
        status TEXT NOT NULL DEFAULT 'completed',
        kind TEXT NOT NULL DEFAULT 'video',
        duration_seconds INTEGER NOT NULL DEFAULT 0,
        room_code TEXT NOT NULL DEFAULT '',
        started_at TEXT
      )
    ''');
    await db.execute('''
      CREATE TABLE IF NOT EXISTS statuses (
        id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_name TEXT NOT NULL DEFAULT '',
        avatar_url TEXT NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '',
        media_id INTEGER,
        expires_at TEXT,
        created_at TEXT,
        viewed INTEGER NOT NULL DEFAULT 0,
        views INTEGER NOT NULL DEFAULT 0
      )
    ''');
    await db.execute('''
      CREATE TABLE IF NOT EXISTS notifications (
        id INTEGER PRIMARY KEY,
        type TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '',
        conversation_id INTEGER NOT NULL DEFAULT 0,
        read INTEGER NOT NULL DEFAULT 0,
        created_at TEXT
      )
    ''');
  }
}
