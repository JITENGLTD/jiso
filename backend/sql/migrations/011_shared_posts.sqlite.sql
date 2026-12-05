-- =====================================================================
--  Migration 011 (SQLite) - Shared posts
--  A post, a status or a chat message can point back to the post it
--  was shared from.
-- =====================================================================

ALTER TABLE "posts" ADD COLUMN "shared_post_id" INTEGER;
ALTER TABLE "statuses" ADD COLUMN "shared_post_id" INTEGER;

CREATE INDEX IF NOT EXISTS "ix_posts_shared" ON "posts" ("shared_post_id");
