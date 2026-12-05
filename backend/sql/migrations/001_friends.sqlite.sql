-- SQLite migration 001: Upgrade contacts table for friend invite flow
-- SQLite only allows one ADD COLUMN per ALTER TABLE statement.
ALTER TABLE "contacts" ADD COLUMN "invited_by"   INTEGER;
ALTER TABLE "contacts" ADD COLUMN "message"      TEXT;
ALTER TABLE "contacts" ADD COLUMN "responded_at" TEXT;
ALTER TABLE "contacts" ADD COLUMN "updated_at"   TEXT NOT NULL DEFAULT '';
