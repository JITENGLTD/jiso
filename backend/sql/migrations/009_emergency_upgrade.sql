-- =====================================================================
--  Migration 009 - Emergency service upgrade
--  Voice streaming, add-details-after-activation, delivery log and the
--  non-emergency "request for specific items" flow.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- A request for specific items. This is NOT an emergency: it asks for
-- blood, medicine, food or transport and needs a detailed description.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_requests` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `category`         VARCHAR(40) NOT NULL DEFAULT 'other' COMMENT 'blood | medicine | food | water | shelter | transport | rescue_items | other',
  `title`            VARCHAR(160) NOT NULL,
  `details`          TEXT NOT NULL,
  `urgency`          VARCHAR(16) NOT NULL DEFAULT 'normal' COMMENT 'low | normal | high',
  `quantity_summary` VARCHAR(255) NULL,
  `latitude`         DECIMAL(10, 8) NULL,
  `longitude`        DECIMAL(11, 8) NULL,
  `address`          VARCHAR(500) NULL,
  `contact_phone`    VARCHAR(32) NULL,
  `needed_by`        DATETIME NULL,
  `status`           VARCHAR(24) NOT NULL DEFAULT 'open' COMMENT 'open | accepted | fulfilled | declined | cancelled',
  `event_id`         BIGINT UNSIGNED NULL COMMENT 'the SOS this request was attached to',
  `responded_by`     BIGINT UNSIGNED NULL,
  `responded_at`     DATETIME NULL,
  `response_note`    VARCHAR(500) NULL,
  `notified_contacts` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`       DATETIME NOT NULL,
  `updated_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_requests_user` (`user_id`, `created_at`),
  KEY `ix_emergency_requests_status` (`status`),
  KEY `ix_emergency_requests_category` (`category`),
  CONSTRAINT `fk_erq_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_erq_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_erq_responder` FOREIGN KEY (`responded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The items of a request - one row per line, with a quantity.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_request_items` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `quantity`   INT UNSIGNED NOT NULL DEFAULT 1,
  `unit`       VARCHAR(32) NULL,
  `notes`      VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_request_items_request` (`request_id`),
  CONSTRAINT `fk_eri_request` FOREIGN KEY (`request_id`) REFERENCES `emergency_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Delivery log: every alert we send, with the channel and the result.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_deliveries` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`            BIGINT UNSIGNED NULL,
  `request_id`          BIGINT UNSIGNED NULL,
  `escalation_level`    INT UNSIGNED NOT NULL DEFAULT 0,
  `layer`               VARCHAR(32) NOT NULL DEFAULT 'contacts' COMMENT 'contacts | friends | community | lga | state | ward | volunteers',
  `channel`             VARCHAR(24) NOT NULL DEFAULT 'in_app' COMMENT 'push | in_app | email | sms | none',
  `recipient_user_id`   BIGINT UNSIGNED NULL,
  `recipient_label`     VARCHAR(160) NOT NULL DEFAULT '',
  `recipient_phone`     VARCHAR(32) NULL,
  `status`              VARCHAR(24) NOT NULL DEFAULT 'sent' COMMENT 'sent | failed | skipped',
  `detail`              VARCHAR(255) NULL,
  `payload`             TEXT NULL,
  `created_at`          DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_deliveries_event` (`event_id`),
  KEY `ix_emergency_deliveries_request` (`request_id`),
  KEY `ix_emergency_deliveries_level` (`escalation_level`),
  CONSTRAINT `fk_ed_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ed_request` FOREIGN KEY (`request_id`) REFERENCES `emergency_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Voice stream: one row per uploaded chunk, the stream row points at the
-- latest chunk so a responder can listen to what is being said right now.
-- ---------------------------------------------------------------------
ALTER TABLE `emergency_audio_streams`
  ADD COLUMN `media_id` BIGINT UNSIGNED NULL AFTER `event_id`,
  ADD COLUMN `sequence` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `media_id`,
  ADD COLUMN `is_latest` TINYINT(1) NOT NULL DEFAULT 1 AFTER `sequence`;

-- The event knows whether the victim is currently streaming their voice.
ALTER TABLE `emergency_events`
  ADD COLUMN `voice_streaming` TINYINT(1) NOT NULL DEFAULT 0 AFTER `audio_stream_id`,
  ADD COLUMN `voice_started_at` DATETIME NULL AFTER `voice_streaming`,
  ADD COLUMN `voice_stopped_at` DATETIME NULL AFTER `voice_started_at`,
  ADD COLUMN `details_added_at` DATETIME NULL AFTER `voice_stopped_at`,
  ADD COLUMN `details_source` VARCHAR(24) NULL AFTER `details_added_at`;

SET FOREIGN_KEY_CHECKS = 1;
