-- =====================================================================
--  Migration 013 (SQLite) - the notice of an edit
--  A post, a status and a comment remember when they were corrected,
--  so the app can say that the content was edited.
-- =====================================================================

ALTER TABLE `posts` ADD COLUMN `edited_at` TEXT;
ALTER TABLE `statuses` ADD COLUMN `edited_at` TEXT;
ALTER TABLE `comments` ADD COLUMN `edited_at` TEXT;
