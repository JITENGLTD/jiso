-- SQLite migration 002: User verification badge system
-- One ADD COLUMN per statement.
ALTER TABLE "users" ADD COLUMN "verified"         INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "users" ADD COLUMN "badge_colour"     TEXT;
ALTER TABLE "users" ADD COLUMN "badge_updated_at" TEXT;
ALTER TABLE "users" ADD COLUMN "admin_flagged"    INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "users" ADD COLUMN "admin_flagged_at" TEXT;
ALTER TABLE "users" ADD COLUMN "admin_flagged_by" INTEGER;

CREATE TABLE IF NOT EXISTS "user_verifications" (
  "id"           INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"      INTEGER NOT NULL,
  "nin"          TEXT    NOT NULL,
  "nin_hash"     TEXT    NOT NULL,
  "status"       TEXT    NOT NULL DEFAULT 'pending',
  "submitted_at" TEXT    NOT NULL,
  "verified_at"  TEXT,
  "retry_count"  INTEGER NOT NULL DEFAULT 0,
  "last_error"   TEXT,
  "created_at"   TEXT    NOT NULL,
  "updated_at"   TEXT    NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_flag_petitions" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"     INTEGER NOT NULL,
  "type"        TEXT    NOT NULL,
  "body"        TEXT    NOT NULL,
  "status"      TEXT    NOT NULL DEFAULT 'pending',
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "review_note" TEXT,
  "created_at"  TEXT    NOT NULL,
  "updated_at"  TEXT    NOT NULL
);
