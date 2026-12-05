-- SQLite migration 003: Provider-agnostic identity verification
--
-- One ADD COLUMN per ALTER TABLE statement (SQLite limitation).
-- Raw NIN / vNIN is never stored; only HMAC-SHA256 fingerprints keyed with
-- the application pepper are kept.

-- New tables ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS "identity_registry" (
  "id"                  INTEGER PRIMARY KEY AUTOINCREMENT,
  "identity_fingerprint" TEXT NOT NULL,
  "owning_user_id"      INTEGER NOT NULL,
  "verification_id"     INTEGER,
  "reserved_at"         TEXT NOT NULL,
  "released_at"         TEXT,
  "created_at"          TEXT NOT NULL,
  "updated_at"          TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "verification_audit_logs" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"     INTEGER,
  "actor_id"    INTEGER,
  "action"      TEXT NOT NULL,
  "provider"    TEXT,
  "detail"      TEXT,
  "ip"          TEXT,
  "user_agent"  TEXT,
  "created_at"  TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "provider_configurations" (
  "id"           INTEGER PRIMARY KEY AUTOINCREMENT,
  "provider_key" TEXT NOT NULL,
  "display_name" TEXT NOT NULL,
  "is_active"    INTEGER NOT NULL DEFAULT 0,
  "priority"     INTEGER NOT NULL DEFAULT 100,
  "config"       TEXT,
  "created_at"   TEXT NOT NULL,
  "updated_at"   TEXT NOT NULL
);

-- Extend user_verifications (one column per ALTER TABLE) ----------------

ALTER TABLE "user_verifications" ADD COLUMN "provider"            TEXT NOT NULL DEFAULT 'mock';
ALTER TABLE "user_verifications" ADD COLUMN "provider_reference"  TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "identity_fingerprint" TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "phone_fingerprint"   TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "email_fingerprint"   TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "verified_at"         TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "rejected_at"         TEXT;
ALTER TABLE "user_verifications" ADD COLUMN "retry_count"         INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "user_verifications" ADD COLUMN "last_error"          TEXT;

-- Unique indexes on the new fingerprint columns -------------------------

CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_identity" ON "user_verifications" ("identity_fingerprint");
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_phone" ON "user_verifications" ("phone_fingerprint");
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_email" ON "user_verifications" ("email_fingerprint");

CREATE INDEX IF NOT EXISTS "ix_identity_registry_owner" ON "identity_registry" ("owning_user_id");
CREATE INDEX IF NOT EXISTS "ix_identity_registry_verification" ON "identity_registry" ("verification_id");
CREATE INDEX IF NOT EXISTS "ix_verification_audit_user" ON "verification_audit_logs" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_verification_audit_action" ON "verification_audit_logs" ("action", "created_at");
CREATE INDEX IF NOT EXISTS "ix_verification_audit_actor" ON "verification_audit_logs" ("actor_id");
CREATE UNIQUE INDEX IF NOT EXISTS "uq_provider_configurations_key" ON "provider_configurations" ("provider_key");
