-- =====================================================================
--  Migration 016 (SQLite) - the idempotency key of a sent message
--
--  A phone that lost its connection cannot know whether a message it
--  sent was received. It retries, and the retry must not create a
--  second message. The client therefore stamps every outgoing message
--  with a key it made up, and the server refuses to store the same key
--  twice for the same sender.
--
--  The index is the same as in MySQL. SQLite also treats every NULL as
--  different from every other NULL in a unique index, so the rows of
--  the browser client - which send no key - never collide with each
--  other.
-- =====================================================================

ALTER TABLE `messages` ADD COLUMN `client_msg_id` TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS `ux_messages_client_msg_id`
    ON `messages` (`sender_id`, `client_msg_id`);
