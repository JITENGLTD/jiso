-- =====================================================================
--  Migration 004 - RBAC + Jurisdiction (SQLite)
--  Auto-generated companion to sql/migrations/004_rbac_jurisdiction.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS "states" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "name"       TEXT NOT NULL,
  "code"       TEXT NOT NULL,
  "is_active"  INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_states_code" ON "states" ("code");
CREATE INDEX IF NOT EXISTS "ix_states_active" ON "states" ("is_active");

CREATE TABLE IF NOT EXISTS "lgas" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "state_id"   INTEGER NOT NULL,
  "name"       TEXT NOT NULL,
  "code"       TEXT NOT NULL,
  "is_active"  INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  CONSTRAINT "fk_lgas_state" FOREIGN KEY ("state_id") REFERENCES "states" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_lgas_code" ON "lgas" ("code");
CREATE INDEX IF NOT EXISTS "ix_lgas_state" ON "lgas" ("state_id");
CREATE INDEX IF NOT EXISTS "ix_lgas_active" ON "lgas" ("is_active");

CREATE TABLE IF NOT EXISTS "communities" (
  "id"         INTEGER PRIMARY KEY AUTOINCREMENT,
  "lga_id"     INTEGER NOT NULL,
  "name"       TEXT NOT NULL,
  "code"       TEXT NOT NULL,
  "is_active"  INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  CONSTRAINT "fk_communities_lga" FOREIGN KEY ("lga_id") REFERENCES "lgas" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_communities_code" ON "communities" ("code");
CREATE INDEX IF NOT EXISTS "ix_communities_lga" ON "communities" ("lga_id");
CREATE INDEX IF NOT EXISTS "ix_communities_active" ON "communities" ("is_active");

CREATE TABLE IF NOT EXISTS "roles" (
  "id"           INTEGER PRIMARY KEY AUTOINCREMENT,
  "key"          TEXT NOT NULL,
  "name"         TEXT NOT NULL,
  "description"  TEXT NOT NULL DEFAULT '',
  "scope_level"  TEXT NOT NULL DEFAULT 'system',
  "is_system"    INTEGER NOT NULL DEFAULT 0,
  "is_active"    INTEGER NOT NULL DEFAULT 1,
  "created_at"   TEXT NOT NULL,
  "updated_at"   TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_roles_key" ON "roles" ("key");
CREATE INDEX IF NOT EXISTS "ix_roles_scope" ON "roles" ("scope_level");
CREATE INDEX IF NOT EXISTS "ix_roles_active" ON "roles" ("is_active");

CREATE TABLE IF NOT EXISTS "permissions" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "key"         TEXT NOT NULL,
  "name"        TEXT NOT NULL,
  "description" TEXT NOT NULL DEFAULT '',
  "category"    TEXT NOT NULL DEFAULT 'general',
  "scope_level" TEXT NOT NULL DEFAULT 'system',
  "is_active"   INTEGER NOT NULL DEFAULT 1,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_permissions_key" ON "permissions" ("key");
CREATE INDEX IF NOT EXISTS "ix_permissions_category" ON "permissions" ("category");
CREATE INDEX IF NOT EXISTS "ix_permissions_scope" ON "permissions" ("scope_level");
CREATE INDEX IF NOT EXISTS "ix_permissions_active" ON "permissions" ("is_active");

CREATE TABLE IF NOT EXISTS "role_permissions" (
  "role_id"       INTEGER NOT NULL,
  "permission_id" INTEGER NOT NULL,
  "created_at"    TEXT NOT NULL,
  PRIMARY KEY ("role_id", "permission_id"),
  CONSTRAINT "fk_rp_role"   FOREIGN KEY ("role_id")   REFERENCES "roles" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_rp_perm"   FOREIGN KEY ("permission_id") REFERENCES "permissions" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_role_permissions_permission" ON "role_permissions" ("permission_id");

CREATE TABLE IF NOT EXISTS "user_roles" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"     INTEGER NOT NULL,
  "role_id"     INTEGER NOT NULL,
  "scope_type"  TEXT NOT NULL DEFAULT 'system',
  "scope_id"    INTEGER NULL,
  "granted_by"  INTEGER NULL,
  "granted_at"  TEXT NOT NULL,
  "expires_at"  TEXT NULL,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL,
  CONSTRAINT "fk_ur_user"   FOREIGN KEY ("user_id")   REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ur_role"   FOREIGN KEY ("role_id")   REFERENCES "roles" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ur_grantor" FOREIGN KEY ("granted_by") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_roles" ON "user_roles" ("user_id", "role_id", "scope_type", "scope_id");
CREATE INDEX IF NOT EXISTS "ix_user_roles_user" ON "user_roles" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_user_roles_role" ON "user_roles" ("role_id");
CREATE INDEX IF NOT EXISTS "ix_user_roles_scope" ON "user_roles" ("scope_type", "scope_id");

CREATE TABLE IF NOT EXISTS "jurisdiction_assignments" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"       INTEGER NOT NULL,
  "state_id"      INTEGER NOT NULL,
  "lga_id"        INTEGER NOT NULL,
  "community_id"  INTEGER NOT NULL,
  "assigned_by"   INTEGER NULL,
  "assigned_at"   TEXT NOT NULL,
  "created_at"    TEXT NOT NULL,
  "updated_at"    TEXT NOT NULL,
  CONSTRAINT "fk_ja_user"     FOREIGN KEY ("user_id")     REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ja_state"    FOREIGN KEY ("state_id")    REFERENCES "states" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ja_lga"      FOREIGN KEY ("lga_id")      REFERENCES "lgas" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ja_community" FOREIGN KEY ("community_id") REFERENCES "communities" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_jurisdiction_user" ON "jurisdiction_assignments" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_state" ON "jurisdiction_assignments" ("state_id");
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_lga" ON "jurisdiction_assignments" ("lga_id");
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_community" ON "jurisdiction_assignments" ("community_id");

CREATE TABLE IF NOT EXISTS "user_disputes" (
  "id"               INTEGER PRIMARY KEY AUTOINCREMENT,
  "complainant_id"   INTEGER NOT NULL,
  "respondent_id"    INTEGER NOT NULL,
  "community_id"     INTEGER NULL,
  "lga_id"           INTEGER NULL,
  "state_id"         INTEGER NULL,
  "title"            TEXT NOT NULL DEFAULT '',
  "description"      TEXT NULL,
  "status"           TEXT NOT NULL DEFAULT 'open',
  "priority"         INTEGER NOT NULL DEFAULT 50,
  "resolution"       TEXT NULL,
  "resolved_by"      INTEGER NULL,
  "resolved_at"      TEXT NULL,
  "escalated_to"     TEXT NULL,
  "escalated_at"     TEXT NULL,
  "escalation_reason" TEXT NULL,
  "created_at"       TEXT NOT NULL,
  "updated_at"       TEXT NOT NULL,
  CONSTRAINT "fk_ud_complainant" FOREIGN KEY ("complainant_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ud_respondent" FOREIGN KEY ("respondent_id") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_ud_community" FOREIGN KEY ("community_id") REFERENCES "communities" ("id") ON DELETE SET NULL,
  CONSTRAINT "fk_ud_state" FOREIGN KEY ("state_id") REFERENCES "states" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_user_disputes_status" ON "user_disputes" ("status", "created_at");
CREATE INDEX IF NOT EXISTS "ix_user_disputes_complainant" ON "user_disputes" ("complainant_id");
CREATE INDEX IF NOT EXISTS "ix_user_disputes_respondent" ON "user_disputes" ("respondent_id");
CREATE INDEX IF NOT EXISTS "ix_user_disputes_community" ON "user_disputes" ("community_id");
CREATE INDEX IF NOT EXISTS "ix_user_disputes_state" ON "user_disputes" ("state_id");

CREATE TABLE IF NOT EXISTS "dispute_escalations" (
  "id"             INTEGER PRIMARY KEY AUTOINCREMENT,
  "dispute_id"     INTEGER NOT NULL,
  "from_level"     TEXT NOT NULL,
  "to_level"       TEXT NOT NULL,
  "reason"         TEXT NOT NULL DEFAULT '',
  "escalated_by"   INTEGER NOT NULL,
  "escalated_at"   TEXT NOT NULL,
  "created_at"     TEXT NOT NULL,
  CONSTRAINT "fk_de_dispute" FOREIGN KEY ("dispute_id") REFERENCES "user_disputes" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_de_escalator" FOREIGN KEY ("escalated_by") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS "ix_de_dispute" ON "dispute_escalations" ("dispute_id");
CREATE INDEX IF NOT EXISTS "ix_de_escalated_by" ON "dispute_escalations" ("escalated_by");

CREATE TABLE IF NOT EXISTS "sanctions" (
  "id"              INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"         INTEGER NOT NULL,
  "applied_by"      INTEGER NOT NULL,
  "dispute_id"      INTEGER NULL,
  "type"            TEXT NOT NULL,
  "reason"          TEXT NOT NULL DEFAULT '',
  "scope_type"      TEXT NOT NULL DEFAULT 'system',
  "scope_id"        INTEGER NULL,
  "expires_at"      TEXT NULL,
  "created_at"      TEXT NOT NULL,
  "updated_at"      TEXT NOT NULL,
  CONSTRAINT "fk_san_user"   FOREIGN KEY ("user_id")   REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_san_applier" FOREIGN KEY ("applied_by") REFERENCES "users" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_san_dispute" FOREIGN KEY ("dispute_id") REFERENCES "user_disputes" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_sanctions_user" ON "sanctions" ("user_id");
CREATE INDEX IF NOT EXISTS "ix_sanctions_type" ON "sanctions" ("type");
CREATE INDEX IF NOT EXISTS "ix_sanctions_expires" ON "sanctions" ("expires_at");
CREATE INDEX IF NOT EXISTS "ix_sanctions_scope" ON "sanctions" ("scope_type", "scope_id");

CREATE TABLE IF NOT EXISTS "group_memberships" (
  "id"           INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id"     INTEGER NOT NULL,
  "user_id"      INTEGER NOT NULL,
  "role"         TEXT NOT NULL DEFAULT 'member',
  "status"       TEXT NOT NULL DEFAULT 'active',
  "joined_at"    TEXT NOT NULL,
  "left_at"      TEXT NULL,
  "created_at"   TEXT NOT NULL,
  "updated_at"   TEXT NOT NULL,
  CONSTRAINT "fk_gm_group" FOREIGN KEY ("group_id") REFERENCES "groups" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_gm_user"  FOREIGN KEY ("user_id")  REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_group_memberships" ON "group_memberships" ("group_id", "user_id");
CREATE INDEX IF NOT EXISTS "ix_group_memberships_user" ON "group_memberships" ("user_id", "status");
CREATE INDEX IF NOT EXISTS "ix_group_memberships_group" ON "group_memberships" ("group_id", "status", "role");

CREATE TABLE IF NOT EXISTS "subgroup_memberships" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "subgroup_id" INTEGER NOT NULL,
  "user_id"     INTEGER NOT NULL,
  "role"        TEXT NOT NULL DEFAULT 'member',
  "status"      TEXT NOT NULL DEFAULT 'active',
  "joined_at"   TEXT NOT NULL,
  "left_at"     TEXT NULL,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL,
  CONSTRAINT "fk_sm_subgroup" FOREIGN KEY ("subgroup_id") REFERENCES "subgroups" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_sm_user"     FOREIGN KEY ("user_id")     REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_subgroup_memberships" ON "subgroup_memberships" ("subgroup_id", "user_id");
CREATE INDEX IF NOT EXISTS "ix_subgroup_memberships_user" ON "subgroup_memberships" ("user_id", "status");
CREATE INDEX IF NOT EXISTS "ix_subgroup_memberships_subgroup" ON "subgroup_memberships" ("subgroup_id", "status", "role");
