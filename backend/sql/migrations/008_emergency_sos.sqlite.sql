-- =====================================================================
--  Migration 008 - Emergency SOS Network (SQLite)
-- =====================================================================

CREATE TABLE IF NOT EXISTS "emergency_event_types" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "type_key"    TEXT NOT NULL,
  "label"       TEXT NOT NULL,
  "description" TEXT NULL,
  "priority"    INTEGER NOT NULL DEFAULT 50,
  "is_active"   INTEGER NOT NULL DEFAULT 1,
  "sort_order"  INTEGER NOT NULL DEFAULT 100,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_event_types_key" ON "emergency_event_types" ("type_key");
CREATE INDEX IF NOT EXISTS "ix_emergency_event_types_active" ON "emergency_event_types" ("is_active");

CREATE TABLE IF NOT EXISTS "emergency_events" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"         INTEGER NOT NULL,
  "event_type_id"   INTEGER NULL,
  "event_type"      TEXT NOT NULL,
  "title"           TEXT NOT NULL,
  "description"     TEXT NULL,
  "status"          TEXT NOT NULL DEFAULT 'active',
  "latitude"        REAL NULL,
  "longitude"       REAL NULL,
  "accuracy_meters" INTEGER NULL,
  "address"         TEXT NULL,
  "approximate_location" TEXT NULL,
  "ward_id"         INTEGER NULL,
  "lga_id"          INTEGER NULL,
  "state_id"        INTEGER NULL,
  "audio_stream_id" INTEGER NULL,
  "escalation_level" INTEGER NOT NULL DEFAULT 0,
  "acknowledged_by" INTEGER NULL,
  "acknowledged_at" TEXT NULL,
  "acknowledge_method" TEXT NULL,
  "resolved_at"     TEXT NULL,
  "cancelled_at"    TEXT NULL,
  "cancelled_by"    INTEGER NULL,
  "expires_at"      TEXT NULL,
  "created_at"      TEXT NOT NULL,
  "updated_at"      TEXT NOT NULL,
  CONSTRAINT "fk_ee_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ee_type" FOREIGN KEY ("event_type_id") REFERENCES "emergency_event_types" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ee_ward" FOREIGN KEY ("ward_id") REFERENCES "wards" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ee_lga" FOREIGN KEY ("lga_id") REFERENCES "lgas" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ee_state" FOREIGN KEY ("state_id") REFERENCES "states" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ee_ack_by" FOREIGN KEY ("acknowledged_by") REFERENCES "users" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ee_cancelled_by" FOREIGN KEY ("cancelled_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_events_user" ON "emergency_events" ("user_id", "created_at");
CREATE INDEX IF NOT EXISTS "ix_emergency_events_status" ON "emergency_events" ("status");
CREATE INDEX IF NOT EXISTS "ix_emergency_events_type" ON "emergency_events" ("event_type");
CREATE INDEX IF NOT EXISTS "ix_emergency_events_location" ON "emergency_events" ("ward_id", "lga_id", "state_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_events_escalation" ON "emergency_events" ("escalation_level", "created_at");

CREATE TABLE IF NOT EXISTS "emergency_contacts" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"       INTEGER NOT NULL,
  "contact_user_id" INTEGER NULL,
  "name"          TEXT NOT NULL,
  "phone"         TEXT NULL,
  "email"         TEXT NULL,
  "category"      TEXT NOT NULL DEFAULT 'family',
  "priority"      INTEGER NOT NULL DEFAULT 100,
  "is_active"     INTEGER NOT NULL DEFAULT 1,
  "notify_push"   INTEGER NOT NULL DEFAULT 1,
  "notify_in_app" INTEGER NOT NULL DEFAULT 1,
  "created_at"    TEXT NOT NULL,
  "updated_at"    TEXT NOT NULL,
  CONSTRAINT "fk_ec_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ec_contact_user" FOREIGN KEY ("contact_user_id") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_user" ON "emergency_contacts" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_category" ON "emergency_contacts" ("category");
CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_priority" ON "emergency_contacts" ("priority");

CREATE TABLE IF NOT EXISTS "emergency_acknowledgements" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"        INTEGER NOT NULL,
  "user_id"         INTEGER NOT NULL,
  "ack_type"        TEXT NOT NULL,
  "acknowledged_at" TEXT NOT NULL,
  "response_note"   TEXT NULL,
  "created_at"      TEXT NOT NULL,
  CONSTRAINT "fk_ea_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ea_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_acknowledgements" ON "emergency_acknowledgements" ("event_id", "user_id", "ack_type");
CREATE INDEX IF NOT EXISTS "ix_emergency_acknowledgements_event" ON "emergency_acknowledgements" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_acknowledgements_user" ON "emergency_acknowledgements" ("user_id");

CREATE TABLE IF NOT EXISTS "emergency_responders" (
  "id"                INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"          INTEGER NOT NULL,
  "user_id"           INTEGER NOT NULL,
  "volunteer_type"    TEXT NOT NULL,
  "status"            TEXT NOT NULL DEFAULT 'invited',
  "distance_meters"   INTEGER NULL,
  "direction"         TEXT NULL,
  "accepted_at"       TEXT NULL,
  "arrived_at"        TEXT NULL,
  "stood_down_at"     TEXT NULL,
  "created_at"        TEXT NOT NULL,
  "updated_at"        TEXT NOT NULL,
  CONSTRAINT "fk_er_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_er_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_responders" ON "emergency_responders" ("event_id", "user_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_event" ON "emergency_responders" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_user" ON "emergency_responders" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_status" ON "emergency_responders" ("status");

CREATE TABLE IF NOT EXISTS "emergency_location_history" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"        INTEGER NOT NULL,
  "latitude"        REAL NOT NULL,
  "longitude"       REAL NOT NULL,
  "accuracy_meters" INTEGER NULL,
  "altitude"        REAL NULL,
  "speed_ms"        REAL NULL,
  "heading"         REAL NULL,
  "recorded_at"     TEXT NOT NULL,
  CONSTRAINT "fk_elh_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_emergency_location_history_event" ON "emergency_location_history" ("event_id", "recorded_at");

CREATE TABLE IF NOT EXISTS "emergency_audio_streams" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"         INTEGER NOT NULL,
  "stream_url"       TEXT NULL,
  "mime_type"        TEXT NOT NULL DEFAULT 'audio/webm',
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "is_active"        INTEGER NOT NULL DEFAULT 1,
  "started_at"       TEXT NOT NULL,
  "ended_at"         TEXT NULL,
  "created_at"       TEXT NOT NULL,
  CONSTRAINT "fk_eas_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_emergency_audio_streams_event" ON "emergency_audio_streams" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_audio_streams_active" ON "emergency_audio_streams" ("is_active");

CREATE TABLE IF NOT EXISTS "emergency_evidence" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"    INTEGER NOT NULL,
  "user_id"     INTEGER NOT NULL,
  "media_id"    INTEGER NULL,
  "type"        TEXT NOT NULL,
  "caption"     TEXT NULL,
  "uploaded_at" TEXT NOT NULL,
  CONSTRAINT "fk_ev_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ev_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ev_media" FOREIGN KEY ("media_id") REFERENCES "media" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_evidence_event" ON "emergency_evidence" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_evidence_user" ON "emergency_evidence" ("user_id");

CREATE TABLE IF NOT EXISTS "emergency_escalations" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id"         INTEGER NOT NULL,
  "escalation_level" INTEGER NOT NULL,
  "triggered_at"     TEXT NOT NULL,
  "trigger_reason"   TEXT NULL,
  "actions_taken"    TEXT NULL,
  "notified_user_ids" TEXT NULL,
  "created_at"       TEXT NOT NULL,
  CONSTRAINT "fk_ese_event" FOREIGN KEY ("event_id") REFERENCES "emergency_events" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_emergency_escalations_event" ON "emergency_escalations" ("event_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_escalations_level" ON "emergency_escalations" ("escalation_level");

CREATE TABLE IF NOT EXISTS "emergency_volunteers" (
  "id"                 INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"            INTEGER NOT NULL,
  "volunteer_type"     TEXT NOT NULL,
  "certification"      TEXT NULL,
  "is_verified"        INTEGER NOT NULL DEFAULT 0,
  "verified_by"        INTEGER NULL,
  "verified_at"        TEXT NULL,
  "is_active"          INTEGER NOT NULL DEFAULT 1,
  "max_radius_km"      INTEGER NOT NULL DEFAULT 5,
  "reputation_score"   REAL NOT NULL DEFAULT 5.00,
  "total_responses"    INTEGER NOT NULL DEFAULT 0,
  "successful_responses" INTEGER NOT NULL DEFAULT 0,
  "created_at"         TEXT NOT NULL,
  "updated_at"         TEXT NOT NULL,
  "deleted_at"         TEXT NULL,
  CONSTRAINT "fk_ev_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ev_verifier" FOREIGN KEY ("verified_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_volunteers_user" ON "emergency_volunteers" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_type" ON "emergency_volunteers" ("volunteer_type");
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_active" ON "emergency_volunteers" ("is_active", "is_verified");
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_reputation" ON "emergency_volunteers" ("reputation_score");
