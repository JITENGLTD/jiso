-- =====================================================================
--  Migration 011 (MySQL) - Shared posts
--  A post, a status or a chat message can point back to the post it
--  was shared from.
-- =====================================================================

ALTER TABLE `posts` ADD COLUMN `shared_post_id` BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `statuses` ADD COLUMN `shared_post_id` BIGINT UNSIGNED NULL DEFAULT NULL;

CREATE INDEX `ix_posts_shared` ON `posts` (`shared_post_id`);
