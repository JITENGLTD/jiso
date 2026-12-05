-- =====================================================================
--  Migration 006 - Community Statuses
--  Verified Community, LGA, State Coordinators, Groups and Organizations
--  can publish official status updates visible to members within
--  their jurisdiction.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Community Statuses (official updates from verified entities)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `community_statuses` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `publisher_type`  VARCHAR(20) NOT NULL COMMENT 'community | lga | state | group | organization',
  `publisher_id`    BIGINT UNSIGNED NOT NULL COMMENT 'references community_units.id, lgas.id, states.id, groups.id, organizations.id',
  `title`           VARCHAR(160) NOT NULL,
  `body`            TEXT NULL,
  `media_id`        BIGINT UNSIGNED NULL COMMENT 'optional attached media',
  `jurisdiction_level` VARCHAR(20) NOT NULL COMMENT 'community | lga | state',
  `jurisdiction_id` BIGINT UNSIGNED NOT NULL COMMENT 'ward_id, lga_id or state_id',
  `expires_at`      DATETIME NULL COMMENT 'when the status expires (like stories)',
  `is_pinned`       TINYINT(1) NOT NULL DEFAULT 0,
  `is_active`       TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`      BIGINT UNSIGNED NOT NULL COMMENT 'the coordinator/user who published it',
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  `deleted_at`      DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `ix_community_statuses_publisher` (`publisher_type`, `publisher_id`),
  KEY `ix_community_statuses_jurisdiction` (`jurisdiction_level`, `jurisdiction_id`),
  KEY `ix_community_statuses_active` (`is_active`, `expires_at`),
  KEY `ix_community_statuses_created` (`created_at`),
  CONSTRAINT `fk_cs_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cs_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Community Status Views (who saw which community status)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `community_status_views` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`    BIGINT UNSIGNED NOT NULL,
  `viewer_id`    BIGINT UNSIGNED NOT NULL,
  `viewed_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_community_status_views` (`status_id`, `viewer_id`),
  KEY `ix_community_status_views_status` (`status_id`),
  KEY `ix_community_status_views_viewer` (`viewer_id`),
  CONSTRAINT `fk_csv_status` FOREIGN KEY (`status_id`) REFERENCES `community_statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_csv_viewer` FOREIGN KEY (`viewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Organizations (verified organizations that can publish community statuses)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `organizations` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`             VARCHAR(160) NOT NULL,
  `slug`             VARCHAR(160) NOT NULL,
  `description`      TEXT NULL,
  `avatar_path`      VARCHAR(255) NULL,
  `registration_no`  VARCHAR(80) NULL COMMENT 'CAC registration number or similar',
  `verified`         TINYINT(1) NOT NULL DEFAULT 0,
  `verified_at`      DATETIME NULL,
  `verified_by`      BIGINT UNSIGNED NULL,
  `state_id`         BIGINT UNSIGNED NULL,
  `lga_id`           BIGINT UNSIGNED NULL,
  `ward_id`          BIGINT UNSIGNED NULL,
  `website`          VARCHAR(255) NULL,
  `contact_email`    VARCHAR(190) NULL,
  `contact_phone`    VARCHAR(32) NULL,
  `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`       BIGINT UNSIGNED NULL,
  `created_at`       DATETIME NOT NULL,
  `updated_at`       DATETIME NOT NULL,
  `deleted_at`       DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_organizations_slug` (`slug`),
  KEY `ix_organizations_verified` (`verified`),
  KEY `ix_organizations_state` (`state_id`),
  KEY `ix_organizations_lga` (`lga_id`),
  KEY `ix_organizations_ward` (`ward_id`),
  CONSTRAINT `fk_org_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_org_lga` FOREIGN KEY (`lga_id`) REFERENCES `lgas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_org_ward` FOREIGN KEY (`ward_id`) REFERENCES `wards` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_org_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_org_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Organization members (who belongs to an organization)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `organization_members` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `role`            VARCHAR(32) NOT NULL DEFAULT 'member' COMMENT 'admin | member',
  `joined_at`       DATETIME NOT NULL,
  `left_at`         DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_organization_members` (`organization_id`, `user_id`),
  KEY `ix_organization_members_user` (`user_id`),
  KEY `ix_organization_members_org` (`organization_id`),
  CONSTRAINT `fk_om_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_om_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
