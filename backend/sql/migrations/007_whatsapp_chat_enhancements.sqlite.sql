-- =====================================================================
--  Migration 007 - WhatsApp-like Private Chat Enhancements (SQLite)
-- =====================================================================

CREATE TABLE IF NOT EXISTS "user_presence" (
  "user_id"              INTEGER NOT NULL,
  "status"               TEXT NOT NULL DEFAULT 'offline',
  "last_seen_at"         TEXT NULL,
  "last_seen_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "is_typing_in"         INTEGER NULL,
  "typing_expires_at"    TEXT NULL,
  "is_recording_voice"   INTEGER NOT NULL DEFAULT 0,
  "voice_recording_expires_at" TEXT NULL,
  "updated_at"           TEXT NOT NULL,
  PRIMARY KEY ("user_id"),
  CONSTRAINT "fk_presence_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_user_presence_status" ON "user_presence" ("status");
CREATE INDEX IF NOT EXISTS "ix_user_presence_updated" ON "user_presence" ("updated_at");

CREATE TABLE IF NOT EXISTS "user_privacy_settings" (
  "user_id"                INTEGER NOT NULL,
  "last_seen_visibility"   TEXT NOT NULL DEFAULT 'contacts',
  "profile_photo_visibility" TEXT NOT NULL DEFAULT 'everyone',
  "status_visibility"      TEXT NOT NULL DEFAULT 'contacts',
  "about_visibility"       TEXT NOT NULL DEFAULT 'contacts',
  "group_add_permission"   TEXT NOT NULL DEFAULT 'contacts',
  "read_receipts_enabled"  INTEGER NOT NULL DEFAULT 1,
  "status_read_receipts_enabled" INTEGER NOT NULL DEFAULT 1,
  "who_can_message_me"     TEXT NOT NULL DEFAULT 'everyone',
  "updated_at"             TEXT NOT NULL,
  PRIMARY KEY ("user_id"),
  CONSTRAINT "fk_privacy_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS "blocked_users" (
  "blocker_id"  INTEGER NOT NULL,
  "blocked_id"  INTEGER NOT NULL,
  "reason"      TEXT NULL,
  "created_at"  TEXT NOT NULL,
  PRIMARY KEY ("blocker_id", "blocked_id"),
  CONSTRAINT "fk_bu_blocker" FOREIGN KEY ("blocker_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_bu_blocked" FOREIGN KEY ("blocked_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_blocked_users_blocked" ON "blocked_users" ("blocked_id");

CREATE TABLE IF NOT EXISTS "calls" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "conversation_id"  INTEGER NULL,
  "caller_id"        INTEGER NOT NULL,
  "callee_id"        INTEGER NULL,
  "type"             TEXT NOT NULL DEFAULT 'voice',
  "status"           TEXT NOT NULL DEFAULT 'initiated',
  "started_at"       TEXT NULL,
  "answered_at"      TEXT NULL,
  "ended_at"         TEXT NULL,
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "end_reason"       TEXT NULL,
  "webrtc_room_id"   TEXT NULL,
  "created_at"       TEXT NOT NULL,
  "updated_at"       TEXT NOT NULL,
  CONSTRAINT "fk_calls_caller" FOREIGN KEY ("caller_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_calls_callee" FOREIGN KEY ("callee_id") REFERENCES "users" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_calls_conv" FOREIGN KEY ("conversation_id") REFERENCES "conversations" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_calls_caller" ON "calls" ("caller_id", "created_at");
CREATE INDEX IF NOT EXISTS "ix_calls_callee" ON "calls" ("callee_id", "created_at");
CREATE INDEX IF NOT EXISTS "ix_calls_conversation" ON "calls" ("conversation_id");
CREATE INDEX IF NOT EXISTS "ix_calls_status" ON "calls" ("status");

CREATE TABLE IF NOT EXISTS "call_participants" (
  "id"           INTEGER PRIMARY KEY AUTOINCREMENT,
  "call_id"      INTEGER NOT NULL,
  "user_id"      INTEGER NOT NULL,
  "joined_at"    TEXT NULL,
  "left_at"      TEXT NULL,
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "is_muted"     INTEGER NOT NULL DEFAULT 0,
  "is_video_on"  INTEGER NOT NULL DEFAULT 1,
  "device"       TEXT NULL,
  CONSTRAINT "fk_cp_call" FOREIGN KEY ("call_id") REFERENCES "calls" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_cp_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_call_participants" ON "call_participants" ("call_id", "user_id");
CREATE INDEX IF NOT EXISTS "ix_call_participants_call" ON "call_participants" ("call_id");
CREATE INDEX IF NOT EXISTS "ix_call_participants_user" ON "call_participants" ("user_id");

CREATE TABLE IF NOT EXISTS "message_reports" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "reporter_id"      INTEGER NOT NULL,
  "message_id"       INTEGER NULL,
  "conversation_id"  INTEGER NULL,
  "media_id"         INTEGER NULL,
  "category_id"      INTEGER NOT NULL,
  "note"             TEXT NULL,
  "evidence"         TEXT NULL,
  "priority"         INTEGER NOT NULL DEFAULT 50,
  "status"           TEXT NOT NULL DEFAULT 'open',
  "jurisdiction_level" TEXT NULL,
  "jurisdiction_id"  INTEGER NULL,
  "assigned_to"      INTEGER NULL,
  "resolution"       TEXT NULL,
  "created_at"       TEXT NOT NULL,
  "updated_at"       TEXT NOT NULL,
  "resolved_at"      TEXT NULL,
  CONSTRAINT "fk_mr_reporter" FOREIGN KEY ("reporter_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_mr_message" FOREIGN KEY ("message_id") REFERENCES "messages" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_mr_conversation" FOREIGN KEY ("conversation_id") REFERENCES "conversations" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_mr_media" FOREIGN KEY ("media_id") REFERENCES "media" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_mr_category" FOREIGN KEY ("category_id") REFERENCES "report_categories" ("id"),
  CONSTRAINT "fk_mr_assignee" FOREIGN KEY ("assigned_to") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_message_reports_status" ON "message_reports" ("status", "priority", "created_at");
CREATE INDEX IF NOT EXISTS "ix_message_reports_message" ON "message_reports" ("message_id");
CREATE INDEX IF NOT EXISTS "ix_message_reports_conversation" ON "message_reports" ("conversation_id");
CREATE INDEX IF NOT EXISTS "ix_message_reports_reporter" ON "message_reports" ("reporter_id");
CREATE INDEX IF NOT EXISTS "ix_message_reports_jurisdiction" ON "message_reports" ("jurisdiction_level", "jurisdiction_id");
