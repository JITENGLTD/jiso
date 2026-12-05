-- =====================================================================
--  Migration 005 - Nigerian Geographic Hierarchy & Jurisdiction
--  Country -> State -> LGA -> Ward -> CommunityUnit (recursive)
--  Temporal user_jurisdictions with relocation history.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Countries (root of the recursive hierarchy)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `countries` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(10)  NOT NULL COMMENT 'ISO 3166-1 alpha-2, e.g. NG',
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_countries_code` (`code`),
  KEY `ix_countries_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Link states to a country
-- ---------------------------------------------------------------------
ALTER TABLE `states` ADD COLUMN `country_id` BIGINT UNSIGNED NULL AFTER `id`;
ALTER TABLE `states` ADD CONSTRAINT `fk_states_country` FOREIGN KEY (`country_id`) REFERENCES `countries` (`id`) ON DELETE SET NULL;

-- ---------------------------------------------------------------------
-- Wards (replace communities; official INEC Registration Areas)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wards` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lga_id`      BIGINT UNSIGNED NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wards_code` (`code`),
  KEY `ix_wards_lga` (`lga_id`),
  KEY `ix_wards_active` (`is_active`),
  CONSTRAINT `fk_wards_lga` FOREIGN KEY (`lga_id`) REFERENCES `lgas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migrate existing communities into wards (if any).
INSERT IGNORE INTO `wards` (`lga_id`, `name`, `code`, `is_active`, `created_at`, `updated_at`)
  SELECT `lga_id`, `name`, `code`, `is_active`, `created_at`, `updated_at` FROM `communities`;

-- ---------------------------------------------------------------------
-- Community Units (user-requested extensions under a Ward)
-- Never create new States, LGAs, or Wards.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `community_units` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ward_id`      BIGINT UNSIGNED NOT NULL,
  `name`         VARCHAR(120) NOT NULL,
  `type`         VARCHAR(32)  NOT NULL DEFAULT 'estate' COMMENT 'estate | village | layout | district | area | colony | settlement | campus | market',
  `status`       VARCHAR(16)  NOT NULL DEFAULT 'pending' COMMENT 'pending | approved | rejected',
  `requested_by` BIGINT UNSIGNED NULL,
  `approved_by`  BIGINT UNSIGNED NULL,
  `approved_at`  DATETIME NULL,
  `rejection_reason` VARCHAR(255) NULL,
  `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL,
  `updated_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_community_units_ward` (`ward_id`),
  KEY `ix_community_units_status` (`status`),
  KEY `ix_community_units_requested_by` (`requested_by`),
  CONSTRAINT `fk_cu_ward` FOREIGN KEY (`ward_id`) REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cu_requester` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cu_approver` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Recursive geographic areas (future-proof backbone)
-- Country -> State -> Senatorial District -> LGA -> Ward -> Community -> Estate
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `geographic_areas` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id`   BIGINT UNSIGNED NULL,
  `type`        VARCHAR(32)  NOT NULL COMMENT 'country | state | senatorial_district | lga | ward | community | estate',
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_geographic_areas_code` (`code`),
  KEY `ix_geographic_areas_parent` (`parent_id`),
  KEY `ix_geographic_areas_type` (`type`),
  KEY `ix_geographic_areas_active` (`is_active`),
  CONSTRAINT `fk_ga_parent` FOREIGN KEY (`parent_id`) REFERENCES `geographic_areas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- User Jurisdictions (temporal - one current, many historical)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_jurisdictions` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `state_id`      BIGINT UNSIGNED NOT NULL,
  `lga_id`        BIGINT UNSIGNED NOT NULL,
  `ward_id`       BIGINT UNSIGNED NOT NULL,
  `community_unit_id` BIGINT UNSIGNED NULL,
  `address`       VARCHAR(500) NULL COMMENT 'Optional residential address (public display)',
  `effective_from` DATETIME NOT NULL,
  `effective_to`   DATETIME NULL COMMENT 'NULL = still current',
  `is_current`    TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`    BIGINT UNSIGNED NULL,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_jurisdictions_current` (`user_id`, `is_current`),
  KEY `ix_user_jurisdictions_user` (`user_id`),
  KEY `ix_user_jurisdictions_state` (`state_id`),
  KEY `ix_user_jurisdictions_lga` (`lga_id`),
  KEY `ix_user_jurisdictions_ward` (`ward_id`),
  KEY `ix_user_jurisdictions_community_unit` (`community_unit_id`),
  KEY `ix_user_jurisdictions_current_period` (`is_current`, `effective_from`, `effective_to`),
  CONSTRAINT `fk_uj_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_uj_state`    FOREIGN KEY (`state_id`)    REFERENCES `states` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_uj_lga`      FOREIGN KEY (`lga_id`)      REFERENCES `lgas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_uj_ward`     FOREIGN KEY (`ward_id`)     REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_uj_community_unit` FOREIGN KEY (`community_unit_id`) REFERENCES `community_units` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_uj_creator`  FOREIGN KEY (`created_by`)  REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migrate existing jurisdiction_assignments into user_jurisdictions.
INSERT IGNORE INTO `user_jurisdictions`
  (`user_id`, `state_id`, `lga_id`, `ward_id`, `community_unit_id`, `address`, `effective_from`, `effective_to`, `is_current`, `created_by`, `created_at`, `updated_at`)
SELECT `user_id`, `state_id`, `lga_id`, `community_id`, NULL, NULL, `assigned_at`, NULL, 1, `assigned_by`, `created_at`, `updated_at`
FROM `jurisdiction_assignments`;

-- ---------------------------------------------------------------------
-- Address History (historical residential addresses)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `address_history` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `state_id`         BIGINT UNSIGNED NOT NULL,
  `lga_id`           BIGINT UNSIGNED NOT NULL,
  `ward_id`          BIGINT UNSIGNED NOT NULL,
  `community_unit_id` BIGINT UNSIGNED NULL,
  `address`          VARCHAR(500) NULL,
  `effective_from`   DATETIME NOT NULL,
  `effective_to`     DATETIME NULL,
  `created_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_address_history_user` (`user_id`),
  KEY `ix_address_history_period` (`effective_from`, `effective_to`),
  CONSTRAINT `fk_ah_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_state`    FOREIGN KEY (`state_id`)    REFERENCES `states` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_lga`      FOREIGN KEY (`lga_id`)      REFERENCES `lgas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_ward`     FOREIGN KEY (`ward_id`)     REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_community_unit` FOREIGN KEY (`community_unit_id`) REFERENCES `community_units` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Relocation Requests (pending jurisdiction changes)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `relocation_requests` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `from_state_id`   BIGINT UNSIGNED NULL,
  `from_lga_id`     BIGINT UNSIGNED NULL,
  `from_ward_id`    BIGINT UNSIGNED NULL,
  `to_state_id`     BIGINT UNSIGNED NOT NULL,
  `to_lga_id`       BIGINT UNSIGNED NOT NULL,
  `to_ward_id`      BIGINT UNSIGNED NOT NULL,
  `to_community_unit_id` BIGINT UNSIGNED NULL,
  `to_address`      VARCHAR(500) NULL,
  `reason`          VARCHAR(500) NULL,
  `status`          VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending | approved | rejected | cancelled',
  `requested_at`    DATETIME NOT NULL,
  `reviewed_by`     BIGINT UNSIGNED NULL,
  `reviewed_at`     DATETIME NULL,
  `review_note`     VARCHAR(500) NULL,
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_relocation_requests_user` (`user_id`),
  KEY `ix_relocation_requests_status` (`status`),
  KEY `ix_relocation_requests_to_ward` (`to_ward_id`),
  CONSTRAINT `fk_rr_user`        FOREIGN KEY (`user_id`)        REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_from_state`  FOREIGN KEY (`from_state_id`)  REFERENCES `states` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rr_from_lga`    FOREIGN KEY (`from_lga_id`)    REFERENCES `lgas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rr_from_ward`   FOREIGN KEY (`from_ward_id`)   REFERENCES `wards` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rr_to_state`    FOREIGN KEY (`to_state_id`)    REFERENCES `states` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_to_lga`      FOREIGN KEY (`to_lga_id`)      REFERENCES `lgas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_to_ward`     FOREIGN KEY (`to_ward_id`)     REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_to_community_unit` FOREIGN KEY (`to_community_unit_id`) REFERENCES `community_units` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rr_reviewer`    FOREIGN KEY (`reviewed_by`)    REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
