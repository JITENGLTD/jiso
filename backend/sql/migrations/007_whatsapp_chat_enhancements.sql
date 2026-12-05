-- =====================================================================
--  Migration 007 - WhatsApp-like Private Chat Enhancements
--  Presence, privacy settings, calls, message reports.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- User Presence (online/offline/last_seen, typing, voice recording)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_presence` (
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `status`               VARCHAR(20)  NOT NULL DEFAULT 'offline' COMMENT 'online | offline | away | do_not_disturb',
  `last_seen_at`         DATETIME NULL,
  `last_seen_visibility` VARCHAR(20)  NOT NULL DEFAULT 'contacts' COMMENT 'everyone | contacts | nobody',
  `is_typing_in`         BIGINT UNSIGNED NULL COMMENT 'conversation_id the user is typing in',
  `typing_expires_at`    DATETIME NULL,
  `is_recording_voice`   TINYINT(1)   NOT NULL DEFAULT 0,
  `voice_recording_expires_at` DATETIME NULL,
  `updated_at`           DATETIME NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `ix_user_presence_status` (`status`),
  KEY `ix_user_presence_updated` (`updated_at`),
  CONSTRAINT `fk_presence_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- User Privacy Settings (granular per-user privacy controls)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_privacy_settings` (
  `user_id`                BIGINT UNSIGNED NOT NULL,
  `last_seen_visibility`   VARCHAR(20)  NOT NULL DEFAULT 'contacts' COMMENT 'everyone | contacts | nobody',
  `profile_photo_visibility` VARCHAR(20) NOT NULL DEFAULT 'everyone' COMMENT 'everyone | contacts | nobody',
  `status_visibility`      VARCHAR(20)  NOT NULL DEFAULT 'contacts' COMMENT 'everyone | contacts | nobody',
  `about_visibility`       VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `group_add_permission`   VARCHAR(20)  NOT NULL DEFAULT 'contacts' COMMENT 'everyone | contacts | nobody',
  `read_receipts_enabled`  TINYINT(1)   NOT NULL DEFAULT 1,
  `status_read_receipts_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `who_can_message_me`     VARCHAR(20)  NOT NULL DEFAULT 'everyone' COMMENT 'everyone | contacts | nobody',
  `updated_at`             DATETIME NOT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_privacy_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Blocked Users (who blocks whom)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blocked_users` (
  `blocker_id`  BIGINT UNSIGNED NOT NULL,
  `blocked_id`  BIGINT UNSIGNED NOT NULL,
  `reason`      VARCHAR(255) NULL,
  `created_at`  DATETIME NOT NULL,
  PRIMARY KEY (`blocker_id`, `blocked_id`),
  KEY `ix_blocked_users_blocked` (`blocked_id`),
  CONSTRAINT `fk_bu_blocker` FOREIGN KEY (`blocker_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bu_blocked` FOREIGN KEY (`blocked_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Calls (voice/video call records)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `calls` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id`  BIGINT UNSIGNED NULL,
  `caller_id`        BIGINT UNSIGNED NOT NULL,
  `callee_id`        BIGINT UNSIGNED NULL COMMENT 'NULL for group calls',
  `type`             VARCHAR(16) NOT NULL DEFAULT 'voice' COMMENT 'voice | video',
  `status`           VARCHAR(24) NOT NULL DEFAULT 'initiated' COMMENT 'initiated | ringing | answered | missed | rejected | cancelled | busy | timed_out',
  `started_at`       DATETIME NULL,
  `answered_at`      DATETIME NULL,
  `ended_at`         DATETIME NULL,
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `end_reason`       VARCHAR(40) NULL COMMENT 'caller_hangup | callee_hangup | missed | rejected | busy | timeout | network_error',
  `webrtc_room_id`   VARCHAR(120) NULL COMMENT 'TURN/STUN room identifier',
  `created_at`       DATETIME NOT NULL,
  `updated_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_calls_caller` (`caller_id`, `created_at`),
  KEY `ix_calls_callee` (`callee_id`, `created_at`),
  KEY `ix_calls_conversation` (`conversation_id`),
  KEY `ix_calls_status` (`status`),
  CONSTRAINT `fk_calls_caller` FOREIGN KEY (`caller_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_calls_callee` FOREIGN KEY (`callee_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calls_conv` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Call Participants (who joined a call)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `call_participants` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `call_id`      BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `joined_at`    DATETIME NULL,
  `left_at`      DATETIME NULL,
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_muted`     TINYINT(1) NOT NULL DEFAULT 0,
  `is_video_on`  TINYINT(1) NOT NULL DEFAULT 1,
  `device`       VARCHAR(40) NULL COMMENT 'web | android | ios',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_call_participants` (`call_id`, `user_id`),
  KEY `ix_call_participants_call` (`call_id`),
  KEY `ix_call_participants_user` (`user_id`),
  CONSTRAINT `fk_cp_call` FOREIGN KEY (`call_id`) REFERENCES `calls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Message Reports (reporting specific messages/media/conversations)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `message_reports` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reporter_id`      BIGINT UNSIGNED NOT NULL,
  `message_id`       BIGINT UNSIGNED NULL,
  `conversation_id`  BIGINT UNSIGNED NULL,
  `media_id`         BIGINT UNSIGNED NULL,
  `category_id`      BIGINT UNSIGNED NOT NULL,
  `note`             VARCHAR(1000) NULL,
  `evidence`         TEXT NULL COMMENT 'message text or media reference submitted as evidence',
  `priority`         INT UNSIGNED NOT NULL DEFAULT 50,
  `status`           VARCHAR(20) NOT NULL DEFAULT 'open' COMMENT 'open | under_review | resolved | dismissed',
  `jurisdiction_level` VARCHAR(20) NULL COMMENT 'community | lga | state | system',
  `jurisdiction_id`  BIGINT UNSIGNED NULL,
  `assigned_to`      BIGINT UNSIGNED NULL,
  `resolution`       VARCHAR(255) NULL,
  `created_at`       DATETIME NOT NULL,
  `updated_at`       DATETIME NOT NULL,
  `resolved_at`      DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `ix_message_reports_status` (`status`, `priority`, `created_at`),
  KEY `ix_message_reports_message` (`message_id`),
  KEY `ix_message_reports_conversation` (`conversation_id`),
  KEY `ix_message_reports_reporter` (`reporter_id`),
  KEY `ix_message_reports_jurisdiction` (`jurisdiction_level`, `jurisdiction_id`),
  CONSTRAINT `fk_mr_reporter` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mr_category` FOREIGN KEY (`category_id`) REFERENCES `report_categories` (`id`),
  CONSTRAINT `fk_mr_assignee` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
