-- =====================================================================
--  Migration 016 (MySQL) - the idempotency key of a sent message
--
--  A phone that lost its connection cannot know whether a message it
--  sent was received. It retries, and the retry must not create a
--  second message. The client therefore stamps every outgoing message
--  with a key it made up, and the server refuses to store the same key
--  twice for the same sender.
--
--  The browser client does not send the key, so the column stays
--  empty for it and the unique index ignores the empty values.
-- =====================================================================

ALTER TABLE `messages` ADD COLUMN `client_msg_id` VARCHAR(64) NULL;

-- The heart of the offline delivery: one key, one message.
--
--  MySQL has no partial index, and it does not need one: a unique index
--  treats every NULL as different from every other NULL, so the rows of
--  the browser client - which send no key - never collide with each
--  other.
CREATE UNIQUE INDEX `ux_messages_client_msg_id`
    ON `messages` (`sender_id`, `client_msg_id`);
