-- =====================================================================
--  Migration 013 (MySQL) - the notice of an edit
--  A post, a status and a comment remember when they were corrected,
--  so the app can say that the content was edited.
-- =====================================================================

ALTER TABLE `posts` ADD COLUMN `edited_at` DATETIME NULL;
ALTER TABLE `statuses` ADD COLUMN `edited_at` DATETIME NULL;
ALTER TABLE `comments` ADD COLUMN `edited_at` DATETIME NULL;
