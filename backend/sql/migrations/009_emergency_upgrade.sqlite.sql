-- =====================================================================
--  Migration 009 (SQLite) - Emergency service upgrade
--  Voice streaming, add-details-after-activation, delivery log and the
--  non-emergency "request for specific items" flow.
-- =====================================================================

-- ---------------------------------------------------------------------
-- A request for specific items. This is NOT an emergency: it asks for
-- blood, medicine, food or transport and needs a detailed description.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_requests" (
  "id"                INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"           INTEGER NOT NULL,
  "category"          TEXT NOT NULL DEFAULT 'other',
  "title"             TEXT NOT NULL,
  "details"           TEXT NOT NULL,
  "urgency"           TEXT NOT NULL DEFAULT 'normal',
  "quantity_summary"  TEXT NULL,
  "latitude"          REAL NULL,
  "longitude"         REAL NULL,
  "address"           TEXT NULL,
  "contact_phone"     TEXT NULL,
  "needed_by"         TEXT NULL,
  "status"            TEXT NOT NULL DEFAULT 'open',
  "event_id"          INTEGER NULL,
  "responded_by"      INTEGER NULL,
  "responded_at"      TEXT NULL,
  "response_note"     TEXT NULL,
  "notified_contacts" INTEGER NOT NULL DEFAULT 0,
  "created_at"        TEXT NOT NULL,
  "updated_at"        TEXT NOT NULL,
  CONSTRAINT "fk_erq_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_erq_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_erq_responder" FOREIGN KEY ("responded_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_requests_user" ON "emergency_requests" ("user_id", "created_at");
CREATE INDEX IF NOT EXISTS "ix_emergency_requests_status" ON "emergency_requests" ("status");
CREATE INDEX IF NOT EXISTS "ix_emergency_requests_category" ON "emergency_requests" ("category");

-- ---------------------------------------------------------------------
-- The items of a request - one row per line, with a quantity.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_request_items" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "request_id" INTEGER NOT NULL,
  "name"       TEXT NOT NULL,
  "quantity"   INTEGER NOT NULL DEFAULT 1,
  "unit"       TEXT NULL,
  "notes"      TEXT NULL,
  "created_at" TEXT NOT NULL,
  CONSTRAINT "fk_eri_request" FOREIGN KEY ("request_id") REFERENCES "emergency_requests" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_emergency_request_items_request" ON "emergency_request_items" ("request_id");

-- ---------------------------------------------------------------------
-- Delivery log: every alert we send, with the channel and the result.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_deliveries" (
  "id"                INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"          INTEGER NULL,
  "request_id"        INTEGER NULL,
  "escalation_level"  INTEGER NOT NULL DEFAULT 0,
  "layer"             TEXT NOT NULL DEFAULT 'contacts',
  "channel"           TEXT NOT NULL DEFAULT 'in_app',
  "recipient_user_id" INTEGER NULL,
  "recipient_label"   TEXT NOT NULL DEFAULT '',
  "recipient_phone"   TEXT NULL,
  "status"            TEXT NOT NULL DEFAULT 'sent',
  "detail"            TEXT NULL,
  "payload"           TEXT NULL,
  "created_at"        TEXT NOT NULL,
  CONSTRAINT "fk_ed_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ed_request" FOREIGN KEY ("request_id") REFERENCES "emergency_requests" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_event" ON "emergency_deliveries" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_request" ON "emergency_deliveries" ("request_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_level" ON "emergency_deliveries" ("escalation_level");

-- ---------------------------------------------------------------------
-- Voice stream: one row per uploaded chunk, the stream row points at the
-- latest chunk so a responder can listen to what is being said right now.
-- ---------------------------------------------------------------------
ALTER TABLE "emergency_audio_streams" ADD COLUMN "media_id" INTEGER NULL;
ALTER TABLE "emergency_audio_streams" ADD COLUMN "sequence" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "emergency_audio_streams" ADD COLUMN "is_latest" INTEGER NOT NULL DEFAULT 1;

-- The event knows whether the victim is currently streaming their voice.
ALTER TABLE "emergency_events" ADD COLUMN "voice_streaming" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "emergency_events" ADD COLUMN "voice_started_at" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "voice_stopped_at" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "details_added_at" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "details_source" TEXT NULL;
