-- =====================================================================
--  Migration 008 - Emergency SOS Network
--  One-tap emergency/security SOS system that mobilizes trusted
--  contacts, community members, and volunteers during emergencies.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Emergency Event Types
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_event_types` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type_key`    VARCHAR(40) NOT NULL COMMENT 'security | medical | accident | fire | domestic_violence | other',
  `label`       VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) NULL,
  `priority`    INT UNSIGNED NOT NULL DEFAULT 50 COMMENT '1 = highest',
  `is_active`   TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order`  INT UNSIGNED NOT NULL DEFAULT 100,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_event_types_key` (`type_key`),
  KEY `ix_emergency_event_types_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Events (the SOS incident)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_events` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `event_type_id`   BIGINT UNSIGNED NULL,
  `event_type`      VARCHAR(40) NOT NULL COMMENT 'denormalized for fast reads',
  `title`           VARCHAR(160) NOT NULL,
  `description`     TEXT NULL,
  `status`          VARCHAR(24) NOT NULL DEFAULT 'active' COMMENT 'active | acknowledged | resolved | cancelled | false_alarm',
  `latitude`        DECIMAL(10, 8) NULL,
  `longitude`       DECIMAL(11, 8) NULL,
  `accuracy_meters` INT UNSIGNED NULL,
  `address`         VARCHAR(500) NULL COMMENT 'exact address, hidden from public',
  `approximate_location` VARCHAR(255) NULL COMMENT 'approximate location for public viewers',
  `ward_id`         BIGINT UNSIGNED NULL,
  `lga_id`          BIGINT UNSIGNED NULL,
  `state_id`        BIGINT UNSIGNED NULL,
  `audio_stream_id` BIGINT UNSIGNED NULL COMMENT 'reference to active audio stream',
  `escalation_level` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = initial, 1 = 30s, 2 = 60s, 3 = 90s, 4 = 120s',
  `acknowledged_by` BIGINT UNSIGNED NULL COMMENT 'user_id who acknowledged',
  `acknowledged_at` DATETIME NULL,
  `acknowledge_method` VARCHAR(32) NULL COMMENT 'contact | responder | coordinator | manual_cancel',
  `resolved_at`     DATETIME NULL,
  `cancelled_at`    DATETIME NULL,
  `cancelled_by`    BIGINT UNSIGNED NULL,
  `expires_at`      DATETIME NULL COMMENT 'when the emergency session ends',
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_events_user` (`user_id`, `created_at`),
  KEY `ix_emergency_events_status` (`status`),
  KEY `ix_emergency_events_type` (`event_type`),
  KEY `ix_emergency_events_location` (`ward_id`, `lga_id`, `state_id`),
  KEY `ix_emergency_events_escalation` (`escalation_level`, `created_at`),
  CONSTRAINT `fk_ee_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ee_type` FOREIGN KEY (`event_type_id`) REFERENCES `emergency_event_types` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_ward` FOREIGN KEY (`ward_id`) REFERENCES `wards` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_lga` FOREIGN KEY (`lga_id`) REFERENCES `lgas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_ack_by` FOREIGN KEY (`acknowledged_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Contacts (user's priority SOS contacts)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_contacts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `contact_user_id` BIGINT UNSIGNED NULL COMMENT 'if the contact is also a registered user',
  `name`         VARCHAR(120) NOT NULL,
  `phone`        VARCHAR(32) NULL,
  `email`        VARCHAR(190) NULL,
  `category`     VARCHAR(32) NOT NULL DEFAULT 'family' COMMENT 'family | friends | neighbors | community_volunteers | other',
  `priority`     INT UNSIGNED NOT NULL DEFAULT 100 COMMENT 'lower = higher priority',
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `notify_push`  TINYINT(1) NOT NULL DEFAULT 1,
  `notify_in_app` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`   DATETIME NOT NULL,
  `updated_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_contacts_user` (`user_id`),
  KEY `ix_emergency_contacts_category` (`category`),
  KEY `ix_emergency_contacts_priority` (`priority`),
  CONSTRAINT `fk_ec_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ec_contact_user` FOREIGN KEY (`contact_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Acknowledgements (who acknowledged the SOS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_acknowledgements` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`        BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `ack_type`        VARCHAR(32) NOT NULL COMMENT 'contact | responder | coordinator | manual_cancel',
  `acknowledged_at` DATETIME NOT NULL,
  `response_note`   VARCHAR(500) NULL,
  `created_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_acknowledgements` (`event_id`, `user_id`, `ack_type`),
  KEY `ix_emergency_acknowledgements_event` (`event_id`),
  KEY `ix_emergency_acknowledgements_user` (`user_id`),
  CONSTRAINT `fk_ea_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ea_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Responders (verified users who volunteer to respond)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_responders` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NOT NULL,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `volunteer_type`    VARCHAR(40) NOT NULL COMMENT 'security | first_aid | medical | fire | community',
  `status`            VARCHAR(24) NOT NULL DEFAULT 'invited' COMMENT 'invited | accepted | en_route | on_scene | stood_down',
  `distance_meters`   INT UNSIGNED NULL,
  `direction`         VARCHAR(16) NULL COMMENT 'N | NE | E | SE | S | SW | W | NW',
  `accepted_at`       DATETIME NULL,
  `arrived_at`        DATETIME NULL,
  `stood_down_at`     DATETIME NULL,
  `created_at`        DATETIME NOT NULL,
  `updated_at`        DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_responders` (`event_id`, `user_id`),
  KEY `ix_emergency_responders_event` (`event_id`),
  KEY `ix_emergency_responders_user` (`user_id`),
  KEY `ix_emergency_responders_status` (`status`),
  CONSTRAINT `fk_er_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_er_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Location History (continuous GPS tracking during SOS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_location_history` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`    BIGINT UNSIGNED NOT NULL,
  `latitude`    DECIMAL(10, 8) NOT NULL,
  `longitude`   DECIMAL(11, 8) NOT NULL,
  `accuracy_meters` INT UNSIGNED NULL,
  `altitude`    DECIMAL(10, 2) NULL,
  `speed_ms`    DECIMAL(6, 2) NULL,
  `heading`     DECIMAL(6, 2) NULL,
  `recorded_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_location_history_event` (`event_id`, `recorded_at`),
  CONSTRAINT `fk_elh_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Audio Streams (live audio during SOS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_audio_streams` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`     BIGINT UNSIGNED NOT NULL,
  `stream_url`   VARCHAR(500) NULL COMMENT 'signed URL for live audio',
  `mime_type`    VARCHAR(40) NOT NULL DEFAULT 'audio/webm',
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `started_at`   DATETIME NOT NULL,
  `ended_at`     DATETIME NULL,
  `created_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_audio_streams_event` (`event_id`),
  KEY `ix_emergency_audio_streams_active` (`is_active`),
  CONSTRAINT `fk_eas_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Evidence (photo/video uploads during SOS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_evidence` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`    BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL COMMENT 'who uploaded the evidence',
  `media_id`    BIGINT UNSIGNED NULL COMMENT 'reference to media table',
  `type`        VARCHAR(24) NOT NULL COMMENT 'photo | video | audio',
  `caption`     VARCHAR(255) NULL,
  `uploaded_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_evidence_event` (`event_id`),
  KEY `ix_emergency_evidence_user` (`user_id`),
  CONSTRAINT `fk_ev_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Escalations (escalation log for each event)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_escalations` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`         BIGINT UNSIGNED NOT NULL,
  `escalation_level` INT UNSIGNED NOT NULL COMMENT '1 = 30s, 2 = 60s, 3 = 90s, 4 = 120s',
  `triggered_at`     DATETIME NOT NULL,
  `trigger_reason`   VARCHAR(100) NULL COMMENT 'no_acknowledgement | manual_escalate',
  `actions_taken`    TEXT NULL COMMENT 'JSON list of actions taken at this level',
  `notified_user_ids` TEXT NULL COMMENT 'JSON list of user ids notified',
  `created_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_escalations_event` (`event_id`),
  KEY `ix_emergency_escalations_level` (`escalation_level`),
  CONSTRAINT `fk_ese_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Emergency Volunteers (verified users registered to respond to SOS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_volunteers` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`            BIGINT UNSIGNED NOT NULL,
  `volunteer_type`     VARCHAR(40) NOT NULL COMMENT 'security | first_aid | medical | fire | community',
  `certification`      VARCHAR(160) NULL COMMENT 'optional certification number',
  `is_verified`        TINYINT(1) NOT NULL DEFAULT 0,
  `verified_by`        BIGINT UNSIGNED NULL,
  `verified_at`        DATETIME NULL,
  `is_active`          TINYINT(1) NOT NULL DEFAULT 1,
  `max_radius_km`      INT UNSIGNED NOT NULL DEFAULT 5 COMMENT 'maximum response radius',
  `reputation_score`   DECIMAL(3, 2) NOT NULL DEFAULT 5.00 COMMENT 'responder reputation',
  `total_responses`    INT UNSIGNED NOT NULL DEFAULT 0,
  `successful_responses` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`         DATETIME NOT NULL,
  `updated_at`         DATETIME NOT NULL,
  `deleted_at`         DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_volunteers_user` (`user_id`),
  KEY `ix_emergency_volunteers_type` (`volunteer_type`),
  KEY `ix_emergency_volunteers_active` (`is_active`, `is_verified`),
  KEY `ix_emergency_volunteers_reputation` (`reputation_score`),
  CONSTRAINT `fk_ev_vol_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
