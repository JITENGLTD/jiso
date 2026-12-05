-- =====================================================================
--  Migration 004 - RBAC + Jurisdiction (MySQL 8.0 / MariaDB 10.4+)
--  Hierarchical Role-Based Access Control with State -> LGA -> Community
--  jurisdiction scope.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Widen code columns if they were created too narrow by an earlier run.
ALTER TABLE `states` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;
ALTER TABLE `lgas` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;
ALTER TABLE `communities` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;

-- ---------------------------------------------------------------------
-- States
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `states` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL COMMENT 'e.g. LA, NG, AB',
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_states_code` (`code`),
  KEY `ix_states_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Local Government Areas (LGAs)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lgas` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `state_id`    BIGINT UNSIGNED NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lgas_code` (`code`),
  KEY `ix_lgas_state` (`state_id`),
  KEY `ix_lgas_active` (`is_active`),
  CONSTRAINT `fk_lgas_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Communities
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `communities` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lga_id`      BIGINT UNSIGNED NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_communities_code` (`code`),
  KEY `ix_communities_lga` (`lga_id`),
  KEY `ix_communities_active` (`is_active`),
  CONSTRAINT `fk_communities_lga` FOREIGN KEY (`lga_id`) REFERENCES `lgas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Roles (hierarchical)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`           VARCHAR(40)  NOT NULL COMMENT 'e.g. super_admin, admin, state_coordinator, lga_coordinator, community_coordinator, group_moderator, user',
  `name`          VARCHAR(120) NOT NULL,
  `description`   VARCHAR(255) NOT NULL DEFAULT '',
  `scope_level`   VARCHAR(20)  NOT NULL DEFAULT 'system' COMMENT 'system | state | lga | community | group',
  `is_system`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Built-in roles cannot be deleted',
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_key` (`key`),
  KEY `ix_roles_scope` (`scope_level`),
  KEY `ix_roles_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Permissions
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permissions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`         VARCHAR(80)  NOT NULL COMMENT 'e.g. users.read, users.sanction, disputes.resolve, groups.manage',
  `name`        VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `category`    VARCHAR(60)  NOT NULL DEFAULT 'general',
  `scope_level` VARCHAR(20)  NOT NULL DEFAULT 'system' COMMENT 'system | state | lga | community | group',
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_key` (`key`),
  KEY `ix_permissions_category` (`category`),
  KEY `ix_permissions_scope` (`scope_level`),
  KEY `ix_permissions_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Role -> Permissions (many-to-many)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id`       BIGINT UNSIGNED NOT NULL,
  `permission_id` BIGINT UNSIGNED NOT NULL,
  `created_at`    DATETIME NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `ix_role_permissions_permission` (`permission_id`),
  CONSTRAINT `fk_rp_role`   FOREIGN KEY (`role_id`)   REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm`   FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- User -> Role assignments (with jurisdiction scope)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_roles` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role_id`      BIGINT UNSIGNED NOT NULL,
  `scope_type`   VARCHAR(20) NOT NULL DEFAULT 'system' COMMENT 'system | state | lga | community | group',
  `scope_id`     BIGINT UNSIGNED NULL COMMENT 'ID of the scoped resource (state/lga/community/group id)',
  `granted_by`   BIGINT UNSIGNED NULL,
  `granted_at`   DATETIME NOT NULL,
  `expires_at`   DATETIME NULL COMMENT 'NULL = never expires',
  `created_at`   DATETIME NOT NULL,
  `updated_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_roles` (`user_id`, `role_id`, `scope_type`, `scope_id`),
  KEY `ix_user_roles_user` (`user_id`),
  KEY `ix_user_roles_role` (`role_id`),
  KEY `ix_user_roles_scope` (`scope_type`, `scope_id`),
  CONSTRAINT `fk_ur_user`   FOREIGN KEY (`user_id`)   REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_role`   FOREIGN KEY (`role_id`)   REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_grantor` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Jurisdiction Assignments (each user belongs to exactly one State, LGA, Community)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `jurisdiction_assignments` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `state_id`      BIGINT UNSIGNED NOT NULL,
  `lga_id`        BIGINT UNSIGNED NOT NULL,
  `community_id`  BIGINT UNSIGNED NOT NULL,
  `assigned_by`   BIGINT UNSIGNED NULL,
  `assigned_at`   DATETIME NOT NULL,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_jurisdiction_user` (`user_id`),
  KEY `ix_jurisdiction_state` (`state_id`),
  KEY `ix_jurisdiction_lga` (`lga_id`),
  KEY `ix_jurisdiction_community` (`community_id`),
  CONSTRAINT `fk_ja_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ja_state`    FOREIGN KEY (`state_id`)    REFERENCES `states` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ja_lga`      FOREIGN KEY (`lga_id`)      REFERENCES `lgas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ja_community` FOREIGN KEY (`community_id`) REFERENCES `communities` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- User Disputes (moderation disputes between users)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_disputes` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `complainant_id`  BIGINT UNSIGNED NOT NULL,
  `respondent_id`   BIGINT UNSIGNED NOT NULL,
  `community_id`    BIGINT UNSIGNED NULL COMMENT 'Community where the dispute originated',
  `lga_id`          BIGINT UNSIGNED NULL,
  `state_id`        BIGINT UNSIGNED NULL,
  `title`           VARCHAR(160) NOT NULL DEFAULT '',
  `description`     TEXT NULL,
  `status`          VARCHAR(24) NOT NULL DEFAULT 'open' COMMENT 'open | in_review | resolved | escalated | closed | rejected',
  `priority`        INT UNSIGNED NOT NULL DEFAULT 50,
  `resolution`      TEXT NULL,
  `resolved_by`     BIGINT UNSIGNED NULL,
  `resolved_at`     DATETIME NULL,
  `escalated_to`    VARCHAR(20) NULL COMMENT 'lga | state | system',
  `escalated_at`    DATETIME NULL,
  `escalation_reason` VARCHAR(255) NULL,
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_user_disputes_status` (`status`, `created_at`),
  KEY `ix_user_disputes_complainant` (`complainant_id`),
  KEY `ix_user_disputes_respondent` (`respondent_id`),
  KEY `ix_user_disputes_community` (`community_id`),
  KEY `ix_user_disputes_state` (`state_id`),
  CONSTRAINT `fk_ud_complainant` FOREIGN KEY (`complainant_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ud_respondent` FOREIGN KEY (`respondent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ud_community` FOREIGN KEY (`community_id`) REFERENCES `communities` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ud_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Dispute Escalations (audit trail of escalations)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `dispute_escalations` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dispute_id`     BIGINT UNSIGNED NOT NULL,
  `from_level`     VARCHAR(20) NOT NULL COMMENT 'community | lga | state | system',
  `to_level`       VARCHAR(20) NOT NULL COMMENT 'lga | state | system',
  `reason`         VARCHAR(255) NOT NULL DEFAULT '',
  `escalated_by`   BIGINT UNSIGNED NOT NULL,
  `escalated_at`   DATETIME NOT NULL,
  `created_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_de_dispute` (`dispute_id`),
  KEY `ix_de_escalated_by` (`escalated_by`),
  CONSTRAINT `fk_de_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `user_disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_de_escalator` FOREIGN KEY (`escalated_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Sanctions (applied to users by authorized roles)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sanctions` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `applied_by`      BIGINT UNSIGNED NOT NULL,
  `dispute_id`      BIGINT UNSIGNED NULL,
  `type`            VARCHAR(32) NOT NULL COMMENT 'warning | mute | restrict | suspend | ban | freeze_wallet',
  `reason`          VARCHAR(500) NOT NULL DEFAULT '',
  `scope_type`      VARCHAR(20) NOT NULL DEFAULT 'system' COMMENT 'system | state | lga | community | group',
  `scope_id`        BIGINT UNSIGNED NULL,
  `expires_at`      DATETIME NULL COMMENT 'NULL = permanent',
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_sanctions_user` (`user_id`),
  KEY `ix_sanctions_type` (`type`),
  KEY `ix_sanctions_expires` (`expires_at`),
  KEY `ix_sanctions_scope` (`scope_type`, `scope_id`),
  CONSTRAINT `fk_san_user`   FOREIGN KEY (`user_id`)   REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_san_applier` FOREIGN KEY (`applied_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_san_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `user_disputes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Group Memberships (extended roles within groups)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `group_memberships` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`     BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role`         VARCHAR(20) NOT NULL DEFAULT 'member' COMMENT 'owner | admin | moderator | member',
  `status`       VARCHAR(20) NOT NULL DEFAULT 'active' COMMENT 'active | pending | banned | left',
  `joined_at`    DATETIME NOT NULL,
  `left_at`      DATETIME NULL,
  `created_at`   DATETIME NOT NULL,
  `updated_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_memberships` (`group_id`, `user_id`),
  KEY `ix_group_memberships_user` (`user_id`, `status`),
  KEY `ix_group_memberships_group` (`group_id`, `status`, `role`),
  CONSTRAINT `fk_gm_group` FOREIGN KEY (`group_id`) REFERENCES `groups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_gm_user`  FOREIGN KEY (`user_id`)  REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Subgroup Memberships
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `subgroup_memberships` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subgroup_id` BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `role`        VARCHAR(20) NOT NULL DEFAULT 'member' COMMENT 'owner | admin | moderator | member',
  `status`      VARCHAR(20) NOT NULL DEFAULT 'active' COMMENT 'active | pending | banned | left',
  `joined_at`   DATETIME NOT NULL,
  `left_at`     DATETIME NULL,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subgroup_memberships` (`subgroup_id`, `user_id`),
  KEY `ix_subgroup_memberships_user` (`user_id`, `status`),
  KEY `ix_subgroup_memberships_subgroup` (`subgroup_id`, `status`, `role`),
  CONSTRAINT `fk_sm_subgroup` FOREIGN KEY (`subgroup_id`) REFERENCES `subgroups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sm_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
