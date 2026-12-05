-- =====================================================================
--  Migration 006 - Community Statuses (SQLite)
-- =====================================================================

CREATE TABLE IF NOT EXISTS "community_statuses" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "publisher_type"  TEXT NOT NULL,
  "publisher_id"    INTEGER NOT NULL,
  "title"           TEXT NOT NULL,
  "body"            TEXT NULL,
  "media_id"        INTEGER NULL,
  "jurisdiction_level" TEXT NOT NULL,
  "jurisdiction_id"  INTEGER NOT NULL,
  "expires_at"      TEXT NULL,
  "is_pinned"       INTEGER NOT NULL DEFAULT 0,
  "is_active"       INTEGER NOT NULL DEFAULT 1,
  "created_by"      INTEGER NOT NULL,
  "created_at"      TEXT NOT NULL,
  "updated_at"      TEXT NOT NULL,
  "deleted_at"      TEXT NULL,
  CONSTRAINT "fk_cs_media" FOREIGN KEY ("media_id") REFERENCES "media" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_cs_creator" FOREIGN KEY ("created_by") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_community_statuses_publisher" ON "community_statuses" ("publisher_type", "publisher_id");
CREATE INDEX IF NOT EXISTS "ix_community_statuses_jurisdiction" ON "community_statuses" ("jurisdiction_level", "jurisdiction_id");
CREATE INDEX IF NOT EXISTS "ix_community_statuses_active" ON "community_statuses" ("is_active", "expires_at");
CREATE INDEX IF NOT EXISTS "ix_community_statuses_created" ON "community_statuses" ("created_at");

CREATE TABLE IF NOT EXISTS "community_status_views" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id"  INTEGER NOT NULL,
  "viewer_id"  INTEGER NOT NULL,
  "viewed_at"  TEXT NOT NULL,
  CONSTRAINT "fk_csv_status" FOREIGN KEY ("status_id") REFERENCES "community_statuses" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_csv_viewer" FOREIGN KEY ("viewer_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_community_status_views" ON "community_status_views" ("status_id", "viewer_id");
CREATE INDEX IF NOT EXISTS "ix_community_status_views_status" ON "community_status_views" ("status_id");
CREATE INDEX IF NOT EXISTS "ix_community_status_views_viewer" ON "community_status_views" ("viewer_id");

CREATE TABLE IF NOT EXISTS "organizations" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "name"             TEXT NOT NULL,
  "slug"             TEXT NOT NULL,
  "description"      TEXT NULL,
  "avatar_path"      TEXT NULL,
  "registration_no"  TEXT NULL,
  "verified"         INTEGER NOT NULL DEFAULT 0,
  "verified_at"      TEXT NULL,
  "verified_by"      INTEGER NULL,
  "state_id"         INTEGER NULL,
  "lga_id"           INTEGER NULL,
  "ward_id"          INTEGER NULL,
  "website"          TEXT NULL,
  "contact_email"    TEXT NULL,
  "contact_phone"    TEXT NULL,
  "is_active"        INTEGER NOT NULL DEFAULT 1,
  "created_by"       INTEGER NULL,
  "created_at"       TEXT NOT NULL,
  "updated_at"       TEXT NOT NULL,
  "deleted_at"       TEXT NULL,
  CONSTRAINT "fk_org_state" FOREIGN KEY ("state_id") REFERENCES "states" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_org_lga" FOREIGN KEY ("lga_id") REFERENCES "lgas" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_org_ward" FOREIGN KEY ("ward_id") REFERENCES "wards" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_org_creator" FOREIGN KEY ("created_by") REFERENCES "users" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_org_verifier" FOREIGN KEY ("verified_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_organizations_slug" ON "organizations" ("slug");
CREATE INDEX IF NOT EXISTS "ix_organizations_verified" ON "organizations" ("verified");
CREATE INDEX IF NOT EXISTS "ix_organizations_state" ON "organizations" ("state_id");
CREATE INDEX IF NOT EXISTS "ix_organizations_lga" ON "organizations" ("lga_id");
CREATE INDEX IF NOT EXISTS "ix_organizations_ward" ON "organizations" ("ward_id");

CREATE TABLE IF NOT EXISTS "organization_members" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "organization_id" INTEGER NOT NULL,
  "user_id"         INTEGER NOT NULL,
  "role"            TEXT NOT NULL DEFAULT 'member',
  "joined_at"       TEXT NOT NULL,
  "left_at"         TEXT NULL,
  CONSTRAINT "fk_om_org" FOREIGN KEY ("organization_id") REFERENCES "organizations" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_om_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_organization_members" ON "organization_members" ("organization_id", "user_id");
CREATE INDEX IF NOT EXISTS "ix_organization_members_user" ON "organization_members" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_organization_members_org" ON "organization_members" ("organization_id");
