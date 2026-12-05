-- =====================================================================
--  Migration 015 (SQLite) - The SOS module as a result-driven crisis tool
--
--  1. The responders carry a place, a service area and the emergencies they
--     handle, so that "nearby" can be true for the first time.
--  2. An event carries the alert mode (audio, text, both, silent), whether it
--     is only a test, and how it ended.
--  3. The directory of the working numbers of the area.
--  4. The requests for support carry an audience, a visibility, a picture and
--     a fulfilment.
--  5. The brake an administrator can put on one member.
-- =====================================================================

-- ---------------------------------------------------------------------
-- The responders carry a place
-- ---------------------------------------------------------------------
ALTER TABLE "emergency_volunteers" ADD COLUMN "latitude" REAL NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "longitude" REAL NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "accuracy_meters" INTEGER NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "service_area" TEXT NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "is_on_duty" INTEGER NOT NULL DEFAULT 1;
ALTER TABLE "emergency_volunteers" ADD COLUMN "handled_types" TEXT NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "availability_updated_at" TEXT NULL;
ALTER TABLE "emergency_volunteers" ADD COLUMN "verified_note" TEXT NULL;

CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_geo" ON "emergency_volunteers" ("latitude", "longitude");

-- ---------------------------------------------------------------------
-- The event carries the mode of the alert and its outcome
-- ---------------------------------------------------------------------
ALTER TABLE "emergency_events" ADD COLUMN "alert_mode" TEXT NOT NULL DEFAULT 'audio_text';
ALTER TABLE "emergency_events" ADD COLUMN "is_test" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "emergency_events" ADD COLUMN "test_label" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "recipients_audience" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "conversation_id" INTEGER NULL;
ALTER TABLE "emergency_events" ADD COLUMN "outcome_note" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "follow_up_sent_at" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "reported_false_alarm_at" TEXT NULL;
ALTER TABLE "emergency_events" ADD COLUMN "resolved_by" INTEGER NULL;

-- ---------------------------------------------------------------------
-- The responders of one event: where they are and how long they need
-- ---------------------------------------------------------------------
ALTER TABLE "emergency_responders" ADD COLUMN "eta_minutes" INTEGER NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "shared_location" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "emergency_responders" ADD COLUMN "cannot_help_note" TEXT NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "notified_at" TEXT NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "en_route_at" TEXT NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "on_scene_at" TEXT NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "latitude" REAL NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "longitude" REAL NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "accuracy_meters" INTEGER NULL;
ALTER TABLE "emergency_responders" ADD COLUMN "location_updated_at" TEXT NULL;

-- ---------------------------------------------------------------------
-- The request for support: who may see it and how it ended
-- ---------------------------------------------------------------------
ALTER TABLE "emergency_requests" ADD COLUMN "visibility" TEXT NOT NULL DEFAULT 'private';
ALTER TABLE "emergency_requests" ADD COLUMN "audience" TEXT NOT NULL DEFAULT 'contacts';
ALTER TABLE "emergency_requests" ADD COLUMN "is_anonymous" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "emergency_requests" ADD COLUMN "media_id" INTEGER NULL;
ALTER TABLE "emergency_requests" ADD COLUMN "is_approved" INTEGER NOT NULL DEFAULT 1;
ALTER TABLE "emergency_requests" ADD COLUMN "fulfilled_at" TEXT NULL;
ALTER TABLE "emergency_requests" ADD COLUMN "thank_you" TEXT NULL;
ALTER TABLE "emergency_requests" ADD COLUMN "contributed_units" INTEGER NOT NULL DEFAULT 0;

-- ---------------------------------------------------------------------
-- The directory of the working numbers of the area
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_directory" (
  "id"                INTEGER PRIMARY KEY AUTOINCREMENT,
  "name"              TEXT NOT NULL,
  "kind"              TEXT NOT NULL DEFAULT 'ambulance',
  "phone"             TEXT NOT NULL,
  "whatsapp"          TEXT NULL,
  "area"              TEXT NULL,
  "ward_id"           INTEGER NULL,
  "lga_id"            INTEGER NULL,
  "state_id"          INTEGER NULL,
  "address"           TEXT NULL,
  "notes"             TEXT NULL,
  "last_verified_at"  TEXT NULL,
  "is_active"         INTEGER NOT NULL DEFAULT 1,
  "report_count"      INTEGER NOT NULL DEFAULT 0,
  "created_at"        TEXT NOT NULL,
  "updated_at"        TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_directory_area" ON "emergency_directory" ("area");
CREATE INDEX IF NOT EXISTS "ix_emergency_directory_kind" ON "emergency_directory" ("kind");
CREATE INDEX IF NOT EXISTS "ix_emergency_directory_active" ON "emergency_directory" ("is_active");

-- ---------------------------------------------------------------------
-- The reports that the directory cleans itself with
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_directory_reports" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "directory_id"  INTEGER NOT NULL,
  "user_id"       INTEGER,
  "reason"        TEXT NOT NULL DEFAULT '',
  "created_at"    TEXT NOT NULL,
  CONSTRAINT "fk_edr_directory" FOREIGN KEY ("directory_id") REFERENCES "emergency_directory" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_edr_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_directory_reports_entry" ON "emergency_directory_reports" ("directory_id");

-- ---------------------------------------------------------------------
-- The browser push subscriptions.
--
-- The device_tokens table holds the tokens of the mobile app. A browser
-- subscription is longer than a token (an endpoint and two keys), so it
-- gets a table of its own.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "push_subscriptions" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"       INTEGER NOT NULL,
  "endpoint"      TEXT NOT NULL,
  "p256dh"        TEXT NOT NULL,
  "auth"          TEXT NOT NULL,
  "platform"      TEXT NOT NULL DEFAULT 'web',
  "user_agent"    TEXT,
  "is_active"     INTEGER NOT NULL DEFAULT 1,
  "failure_count" INTEGER NOT NULL DEFAULT 0,
  "last_seen_at"  TEXT,
  "created_at"    TEXT NOT NULL,
  "updated_at"    TEXT NOT NULL,
  CONSTRAINT "fk_ps_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_push_subscriptions_endpoint" ON "push_subscriptions" ("endpoint");
CREATE INDEX IF NOT EXISTS "ix_push_subscriptions_user" ON "push_subscriptions" ("user_id", "is_active");

-- ---------------------------------------------------------------------
-- The brake an administrator can put on one member
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_restrictions" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"     INTEGER NOT NULL,
  "is_active"   INTEGER NOT NULL DEFAULT 1,
  "reason"      TEXT NOT NULL DEFAULT '',
  "created_by"  INTEGER,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL,
  CONSTRAINT "uq_emergency_restrictions_user" UNIQUE ("user_id"),
  CONSTRAINT "fk_emergency_restrictions_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);
