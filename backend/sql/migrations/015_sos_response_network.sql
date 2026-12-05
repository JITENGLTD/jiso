-- =====================================================================
--  Migration 015 (MySQL) - The SOS module as a result-driven crisis tool
--
--  1. The responders carry a place, a service area and the emergencies they
--     handle, so that "nearby" can be true for the first time.
--  2. An event carries the alert mode (audio, text, both, silent), whether it
--     is only a test, and how it ended.
--  3. The directory of the working numbers of the area.
--  4. The requests for support carry an audience, a visibility, a picture and
--     a fulfilment.
--  5. The brake an administrator can put on one member.
-- =====================================================================

-- ---------------------------------------------------------------------
-- The responders carry a place
-- ---------------------------------------------------------------------
ALTER TABLE `emergency_volunteers`
  ADD COLUMN `latitude` DOUBLE NULL,
  ADD COLUMN `longitude` DOUBLE NULL,
  ADD COLUMN `accuracy_meters` INT NULL,
  ADD COLUMN `service_area` VARCHAR(120) NULL,
  ADD COLUMN `is_on_duty` TINYINT NOT NULL DEFAULT 1,
  ADD COLUMN `handled_types` VARCHAR(255) NULL,
  ADD COLUMN `availability_updated_at` DATETIME NULL,
  ADD COLUMN `verified_note` VARCHAR(500) NULL;

CREATE INDEX `ix_emergency_volunteers_geo` ON `emergency_volunteers` (`latitude`, `longitude`);

-- ---------------------------------------------------------------------
-- The event carries the mode of the alert and its outcome
-- ---------------------------------------------------------------------
ALTER TABLE `emergency_events`
  ADD COLUMN `alert_mode` VARCHAR(24) NOT NULL DEFAULT 'audio_text',
  ADD COLUMN `is_test` TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN `test_label` VARCHAR(80) NULL,
  ADD COLUMN `recipients_audience` VARCHAR(255) NULL,
  ADD COLUMN `conversation_id` BIGINT UNSIGNED NULL,
  ADD COLUMN `outcome_note` VARCHAR(1000) NULL,
  ADD COLUMN `follow_up_sent_at` DATETIME NULL,
  ADD COLUMN `reported_false_alarm_at` DATETIME NULL,
  ADD COLUMN `resolved_by` BIGINT UNSIGNED NULL;

-- ---------------------------------------------------------------------
-- The responders of one event: where they are and how long they need
-- ---------------------------------------------------------------------
ALTER TABLE `emergency_responders`
  ADD COLUMN `eta_minutes` INT NULL,
  ADD COLUMN `shared_location` TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN `cannot_help_note` VARCHAR(500) NULL,
  ADD COLUMN `notified_at` DATETIME NULL,
  ADD COLUMN `en_route_at` DATETIME NULL,
  ADD COLUMN `on_scene_at` DATETIME NULL,
  ADD COLUMN `latitude` DOUBLE NULL,
  ADD COLUMN `longitude` DOUBLE NULL,
  ADD COLUMN `accuracy_meters` INT NULL,
  ADD COLUMN `location_updated_at` DATETIME NULL;

-- ---------------------------------------------------------------------
-- The request for support: who may see it and how it ended
-- ---------------------------------------------------------------------
ALTER TABLE `emergency_requests`
  ADD COLUMN `visibility` VARCHAR(16) NOT NULL DEFAULT 'private',
  ADD COLUMN `audience` VARCHAR(24) NOT NULL DEFAULT 'contacts',
  ADD COLUMN `is_anonymous` TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN `media_id` BIGINT UNSIGNED NULL,
  ADD COLUMN `is_approved` TINYINT NOT NULL DEFAULT 1,
  ADD COLUMN `fulfilled_at` DATETIME NULL,
  ADD COLUMN `thank_you` VARCHAR(1000) NULL,
  ADD COLUMN `contributed_units` BIGINT UNSIGNED NOT NULL DEFAULT 0;

-- ---------------------------------------------------------------------
-- The directory of the working numbers of the area
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_directory` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`              VARCHAR(160) NOT NULL,
  `kind`              VARCHAR(40)  NOT NULL DEFAULT 'ambulance',
  `phone`             VARCHAR(32)  NOT NULL,
  `whatsapp`          VARCHAR(32)  NULL,
  `area`              VARCHAR(120) NULL,
  `ward_id`           BIGINT UNSIGNED NULL,
  `lga_id`            BIGINT UNSIGNED NULL,
  `state_id`          BIGINT UNSIGNED NULL,
  `address`           VARCHAR(255) NULL,
  `notes`             VARCHAR(500) NULL,
  `last_verified_at`  DATETIME     NULL,
  `is_active`         TINYINT      NOT NULL DEFAULT 1,
  `report_count`      INT          NOT NULL DEFAULT 0,
  `created_at`        DATETIME     NOT NULL,
  `updated_at`        DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_directory_area` (`area`),
  KEY `ix_emergency_directory_kind` (`kind`),
  KEY `ix_emergency_directory_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The reports that the directory cleans itself with
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_directory_reports` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `directory_id`  BIGINT UNSIGNED NOT NULL,
  `user_id`       BIGINT UNSIGNED NULL,
  `reason`        VARCHAR(255) NOT NULL DEFAULT '',
  `created_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_directory_reports_entry` (`directory_id`),
  CONSTRAINT `fk_edr_directory` FOREIGN KEY (`directory_id`) REFERENCES `emergency_directory` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_edr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The browser push subscriptions.
--
-- The device_tokens table holds the tokens of the mobile app. A browser
-- subscription is longer than a token (an endpoint and two keys), so it
-- gets a table of its own.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `push_subscriptions` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `endpoint`      VARCHAR(500) NOT NULL,
  `p256dh`        VARCHAR(255) NOT NULL,
  `auth`          VARCHAR(255) NOT NULL,
  `platform`      VARCHAR(16)  NOT NULL DEFAULT 'web',
  `user_agent`    VARCHAR(160) NULL,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `failure_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_seen_at`  DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_push_subscriptions_endpoint` (`endpoint`),
  KEY `ix_push_subscriptions_user` (`user_id`, `is_active`),
  CONSTRAINT `fk_ps_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The brake an administrator can put on one member
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_restrictions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `is_active`   TINYINT      NOT NULL DEFAULT 1,
  `reason`      VARCHAR(500) NOT NULL DEFAULT '',
  `created_by`  BIGINT UNSIGNED NULL,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_restrictions_user` (`user_id`),
  CONSTRAINT `fk_emergency_restrictions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
