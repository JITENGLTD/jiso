-- =====================================================================
--  Migration 005 - Nigerian Geographic Hierarchy & Jurisdiction (SQLite)
-- =====================================================================

CREATE TABLE IF NOT EXISTS "countries" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "name"       TEXT NOT NULL,
  "code"       TEXT NOT NULL,
  "is_active"  INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_countries_code" ON "countries" ("code");
CREATE INDEX IF NOT EXISTS "ix_countries_active" ON "countries" ("is_active");

-- Link states to a country.
ALTER TABLE "states" ADD COLUMN "country_id" INTEGER NULL;

CREATE TABLE IF NOT EXISTS "wards" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "lga_id"     INTEGER NOT NULL,
  "name"       TEXT NOT NULL,
  "code"       TEXT NOT NULL,
  "is_active"  INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  CONSTRAINT "fk_wards_lga" FOREIGN KEY ("lga_id") REFERENCES "lgas" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_wards_code" ON "wards" ("code");
CREATE INDEX IF NOT EXISTS "ix_wards_lga" ON "wards" ("lga_id");
CREATE INDEX IF NOT EXISTS "ix_wards_active" ON "wards" ("is_active");

-- Migrate existing communities into wards.
INSERT OR IGNORE INTO "wards" ("lga_id", "name", "code", "is_active", "created_at", "updated_at")
  SELECT "lga_id", "name", "code", "is_active", "created_at", "updated_at" FROM "communities";

CREATE TABLE IF NOT EXISTS "community_units" (
  "id"                 INTEGER PRIMARY KEY AUTOINCREMENT,
  "ward_id"            INTEGER NOT NULL,
  "name"               TEXT NOT NULL,
  "type"               TEXT NOT NULL DEFAULT 'estate',
  "status"             TEXT NOT NULL DEFAULT 'pending',
  "requested_by"       INTEGER NULL,
  "approved_by"        INTEGER NULL,
  "approved_at"        TEXT NULL,
  "rejection_reason"   TEXT NULL,
  "is_active"          INTEGER NOT NULL DEFAULT 1,
  "created_at"         TEXT NOT NULL,
  "updated_at"         TEXT NOT NULL,
  CONSTRAINT "fk_cu_ward" FOREIGN KEY ("ward_id") REFERENCES "wards" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_cu_requester" FOREIGN KEY ("requested_by") REFERENCES "users" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_cu_approver" FOREIGN KEY ("approved_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_community_units_ward" ON "community_units" ("ward_id");
CREATE INDEX IF NOT EXISTS "ix_community_units_status" ON "community_units" ("status");
CREATE INDEX IF NOT EXISTS "ix_community_units_requested_by" ON "community_units" ("requested_by");

CREATE TABLE IF NOT EXISTS "geographic_areas" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "parent_id"   INTEGER NULL,
  "type"        TEXT NOT NULL,
  "name"        TEXT NOT NULL,
  "code"        TEXT NOT NULL,
  "is_active"   INTEGER NOT NULL DEFAULT 1,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL,
  CONSTRAINT "fk_ga_parent" FOREIGN KEY ("parent_id") REFERENCES "geographic_areas" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_geographic_areas_code" ON "geographic_areas" ("code");
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_parent" ON "geographic_areas" ("parent_id");
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_type" ON "geographic_areas" ("type");
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_active" ON "geographic_areas" ("is_active");

CREATE TABLE IF NOT EXISTS "user_jurisdictions" (
  "id"                      INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"                 INTEGER NOT NULL,
  "state_id"                INTEGER NOT NULL,
  "lga_id"                  INTEGER NOT NULL,
  "ward_id"                 INTEGER NOT NULL,
  "community_unit_id"       INTEGER NULL,
  "address"                 TEXT NULL,
  "effective_from"          TEXT NOT NULL,
  "effective_to"            TEXT NULL,
  "is_current"              INTEGER NOT NULL DEFAULT 1,
  "created_by"              INTEGER NULL,
  "created_at"              TEXT NOT NULL,
  "updated_at"              TEXT NOT NULL,
  CONSTRAINT "fk_uj_user"     FOREIGN KEY ("user_id")     REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_uj_state"    FOREIGN KEY ("state_id")    REFERENCES "states" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_uj_lga"      FOREIGN KEY ("lga_id")      REFERENCES "lgas" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_uj_ward"     FOREIGN KEY ("ward_id")     REFERENCES "wards" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_uj_community_unit" FOREIGN KEY ("community_unit_id") REFERENCES "community_units" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_uj_creator"  FOREIGN KEY ("created_by")  REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_jurisdictions_current" ON "user_jurisdictions" ("user_id", "is_current");
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_user" ON "user_jurisdictions" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_state" ON "user_jurisdictions" ("state_id");
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_lga" ON "user_jurisdictions" ("lga_id");
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_ward" ON "user_jurisdictions" ("ward_id");
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_community_unit" ON "user_jurisdictions" ("community_unit_id");

-- Migrate existing jurisdiction_assignments into user_jurisdictions.
INSERT OR IGNORE INTO "user_jurisdictions"
  ("user_id", "state_id", "lga_id", "ward_id", "community_unit_id", "address", "effective_from", "effective_to", "is_current", "created_by", "created_at", "updated_at")
SELECT "user_id", "state_id", "lga_id", "community_id", NULL, NULL, "assigned_at", NULL, 1, "assigned_by", "created_at", "updated_at"
FROM "jurisdiction_assignments";

CREATE TABLE IF NOT EXISTS "address_history" (
  "id"                   INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"              INTEGER NOT NULL,
  "state_id"             INTEGER NOT NULL,
  "lga_id"               INTEGER NOT NULL,
  "ward_id"              INTEGER NOT NULL,
  "community_unit_id"    INTEGER NULL,
  "address"              TEXT NULL,
  "effective_from"       TEXT NOT NULL,
  "effective_to"         TEXT NULL,
  "created_at"           TEXT NOT NULL,
  CONSTRAINT "fk_ah_user"     FOREIGN KEY ("user_id")     REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ah_state"    FOREIGN KEY ("state_id")    REFERENCES "states" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ah_lga"      FOREIGN KEY ("lga_id")      REFERENCES "lgas" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ah_ward"     FOREIGN KEY ("ward_id")     REFERENCES "wards" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ah_community_unit" FOREIGN KEY ("community_unit_id") REFERENCES "community_units" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_address_history_user" ON "address_history" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_address_history_period" ON "address_history" ("effective_from", "effective_to");

CREATE TABLE IF NOT EXISTS "relocation_requests" (
  "id"                      INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"                 INTEGER NOT NULL,
  "from_state_id"           INTEGER NULL,
  "from_lga_id"             INTEGER NULL,
  "from_ward_id"            INTEGER NULL,
  "to_state_id"             INTEGER NOT NULL,
  "to_lga_id"               INTEGER NOT NULL,
  "to_ward_id"              INTEGER NOT NULL,
  "to_community_unit_id"    INTEGER NULL,
  "to_address"              TEXT NULL,
  "reason"                  TEXT NULL,
  "status"                  TEXT NOT NULL DEFAULT 'pending',
  "requested_at"            TEXT NOT NULL,
  "reviewed_by"             INTEGER NULL,
  "reviewed_at"             TEXT NULL,
  "review_note"             TEXT NULL,
  "created_at"              TEXT NOT NULL,
  "updated_at"              TEXT NOT NULL,
  CONSTRAINT "fk_rr_user"        FOREIGN KEY ("user_id")        REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_rr_from_state"  FOREIGN KEY ("from_state_id")  REFERENCES "states" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_rr_from_lga"    FOREIGN KEY ("from_lga_id")    REFERENCES "lgas" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_rr_from_ward"   FOREIGN KEY ("from_ward_id")   REFERENCES "wards" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_rr_to_state"    FOREIGN KEY ("to_state_id")    REFERENCES "states" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_rr_to_lga"      FOREIGN KEY ("to_lga_id")      REFERENCES "lgas" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_rr_to_ward"     FOREIGN KEY ("to_ward_id")     REFERENCES "wards" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_rr_to_community_unit" FOREIGN KEY ("to_community_unit_id") REFERENCES "community_units" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_rr_reviewer"    FOREIGN KEY ("reviewed_by")    REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_relocation_requests_user" ON "relocation_requests" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_relocation_requests_status" ON "relocation_requests" ("status");
CREATE INDEX IF NOT EXISTS "ix_relocation_requests_to_ward" ON "relocation_requests" ("to_ward_id");
