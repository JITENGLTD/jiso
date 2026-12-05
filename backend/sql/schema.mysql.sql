-- =====================================================================
--  Schema - MySQL 8.0 / MariaDB 10.4+  (canonical)
--  All timestamps are stored in UTC.
--  Engine: InnoDB, charset utf8mb4.
--
--  NOTE: the table `groups` is a reserved word in MySQL 8, so it is always
--  written as `` `groups` ``. The same applies to `comments`.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Applied migrations
-- ---------------------------------------------------------------------
-- The installer records the migrations it applied here.
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(120) NOT NULL,
  `applied_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schema_migrations_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Accounts
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`            VARCHAR(190) NULL,
  `phone`            VARCHAR(32)  NULL,
  `username`         VARCHAR(40)  NULL,
  `password_hash`    VARCHAR(255) NOT NULL,
  `role`             VARCHAR(20)  NOT NULL DEFAULT 'user',
  `verified`         TINYINT(1)   NOT NULL DEFAULT 0,
  `badge_colour`     VARCHAR(10)  NULL,
  `badge_updated_at` DATETIME     NULL,
  `admin_flagged`    TINYINT(1)   NOT NULL DEFAULT 0,
  `admin_flagged_at` DATETIME     NULL,
  `admin_flagged_by` BIGINT UNSIGNED NULL,
  `status`           VARCHAR(20)  NOT NULL DEFAULT 'active',
  `email_verified_at` DATETIME    NULL,
  `phone_verified_at` DATETIME    NULL,
  `token_version`    INT UNSIGNED NOT NULL DEFAULT 1,
  `failed_attempts`  INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`     DATETIME     NULL,
  `referrer_id`      BIGINT UNSIGNED NULL,
  `referral_code`    VARCHAR(24)  NULL,
  `last_seen_at`     DATETIME     NULL,
  `deleted_at`       DATETIME     NULL,
  `created_at`       DATETIME     NOT NULL,
  `updated_at`       DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_phone` (`phone`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_referral_code` (`referral_code`),
  KEY `ix_users_status` (`status`),
  KEY `ix_users_referrer` (`referrer_id`),
  KEY `ix_users_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `profiles` (
  `user_id`                BIGINT UNSIGNED NOT NULL,
  `display_name`           VARCHAR(80)  NOT NULL DEFAULT '',
  `about`                  VARCHAR(255) NOT NULL DEFAULT '',
  `avatar_path`            VARCHAR(255) NULL,
  `cover_path`             VARCHAR(255) NULL,
  `last_seen_visibility`   VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `profile_photo_visibility` VARCHAR(20) NOT NULL DEFAULT 'everyone',
  `status_visibility`      VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `group_add_permission`   VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `locale`                 VARCHAR(12)  NOT NULL DEFAULT 'en',
  `data_saver`             TINYINT(1)   NOT NULL DEFAULT 0,
  `push_enabled`           TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`             DATETIME     NOT NULL,
  `updated_at`             DATETIME     NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `ix_profiles_display_name` (`display_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `refresh_token_hash` CHAR(64)    NOT NULL,
  `device_id`         VARCHAR(64)  NOT NULL DEFAULT 'web',
  `device_name`       VARCHAR(120) NOT NULL DEFAULT '',
  `ip`                VARCHAR(45)  NULL,
  `user_agent`        VARCHAR(255) NULL,
  `expires_at`        DATETIME     NOT NULL,
  `revoked_at`        DATETIME     NULL,
  `revoked_reason`    VARCHAR(64)  NULL,
  `created_at`        DATETIME     NOT NULL,
  `last_used_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sessions_refresh` (`refresh_token_hash`),
  KEY `ix_sessions_user` (`user_id`, `revoked_at`),
  KEY `ix_sessions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64)    NOT NULL,
  `expires_at` DATETIME     NOT NULL,
  `used_at`    DATETIME     NULL,
  `ip`         VARCHAR(45)  NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_password_resets_token` (`token_hash`),
  KEY `ix_password_resets_user` (`user_id`),
  KEY `ix_password_resets_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time codes: email verification, phone OTP, passwordless sign-in.
CREATE TABLE IF NOT EXISTS `verification_codes` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NULL,
  `destination` VARCHAR(190) NOT NULL,
  `channel`     VARCHAR(10)  NOT NULL DEFAULT 'email',
  `purpose`     VARCHAR(20)  NOT NULL DEFAULT 'verify',
  `code_hash`   CHAR(64)     NOT NULL,
  `attempts`    INT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at`  DATETIME     NOT NULL,
  `used_at`     DATETIME     NULL,
  `ip`          VARCHAR(45)  NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_verification_lookup` (`destination`, `purpose`, `expires_at`),
  KEY `ix_verification_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contacts` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_id`   BIGINT UNSIGNED NOT NULL,
  `contact_id` BIGINT UNSIGNED NOT NULL,
  `nickname`   VARCHAR(80)  NULL,
  `invited_by` BIGINT UNSIGNED NULL,
  `message`    VARCHAR(500) NULL,
  `status`     VARCHAR(20)  NOT NULL DEFAULT 'accepted',
  `responded_at` DATETIME   NULL,
  `created_at` DATETIME     NOT NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contacts_pair` (`owner_id`, `contact_id`),
  KEY `ix_contacts_contact` (`contact_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_blocks` (
  `blocker_id` BIGINT UNSIGNED NOT NULL,
  `blocked_id` BIGINT UNSIGNED NOT NULL,
  `reason`     VARCHAR(255) NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`blocker_id`, `blocked_id`),
  KEY `ix_user_blocks_blocked` (`blocked_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Settings registry + feature flags
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings_meta` (
  `key`        VARCHAR(40) NOT NULL,
  `value`      TEXT        NULL,
  `updated_at` DATETIME    NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feature_flags` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `flag_key`      VARCHAR(80)  NOT NULL,
  `label`         VARCHAR(120) NOT NULL DEFAULT '',
  `description`   VARCHAR(255) NOT NULL DEFAULT '',
  `category`      VARCHAR(60)  NOT NULL DEFAULT 'general',
  `module`        VARCHAR(60)  NOT NULL DEFAULT '',
  `value_type`    VARCHAR(16)  NOT NULL DEFAULT 'bool',
  `default_value` VARCHAR(255) NULL,
  `mode`          VARCHAR(16)  NOT NULL DEFAULT 'on',
  `is_premium`    TINYINT(1)   NOT NULL DEFAULT 0,
  `sort_order`    INT UNSIGNED NOT NULL DEFAULT 100,
  `version`       INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  `updated_by`    BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_feature_flags_key` (`flag_key`),
  KEY `ix_feature_flags_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feature_flag_users` (
  `flag_id`    BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`flag_id`, `user_id`),
  KEY `ix_feature_flag_users_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feature_flag_groups` (
  `flag_id`    BIGINT UNSIGNED NOT NULL,
  `group_id`   BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`flag_id`, `group_id`),
  KEY `ix_feature_flag_groups_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_feature_overrides` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `flag_id`    BIGINT UNSIGNED NOT NULL,
  `mode`       VARCHAR(16)  NOT NULL DEFAULT 'grant',
  `value`      VARCHAR(255) NULL,
  `created_at` DATETIME     NOT NULL,
  `updated_at` DATETIME     NOT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_feature_overrides` (`user_id`, `flag_id`),
  KEY `ix_user_feature_overrides_flag` (`flag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key`  VARCHAR(96)  NOT NULL,
  `label`        VARCHAR(140) NOT NULL DEFAULT '',
  `description`  VARCHAR(255) NOT NULL DEFAULT '',
  `category`     VARCHAR(60)  NOT NULL DEFAULT 'general',
  `value_type`   VARCHAR(16)  NOT NULL DEFAULT 'string',
  `default_value` TEXT        NULL,
  `value`        TEXT        NULL,
  `scope`        VARCHAR(16)  NOT NULL DEFAULT 'global',
  `min_value`    VARCHAR(64)  NULL,
  `max_value`    VARCHAR(64)  NULL,
  `options`      TEXT         NULL,
  `is_secret`    TINYINT(1)   NOT NULL DEFAULT 0,
  `version`      INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL,
  `updated_at`   DATETIME     NOT NULL,
  `updated_by`   BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_settings_key` (`setting_key`),
  KEY `ix_settings_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `setting_user_values` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_id` BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `value`      TEXT        NULL,
  `updated_at` DATETIME    NOT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_setting_user_values` (`setting_id`, `user_id`),
  KEY `ix_setting_user_values_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `setting_group_values` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_id` BIGINT UNSIGNED NOT NULL,
  `group_id`   BIGINT UNSIGNED NOT NULL,
  `value`      TEXT        NULL,
  `updated_at` DATETIME    NOT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_setting_group_values` (`setting_id`, `group_id`),
  KEY `ix_setting_group_values_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings_history` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_id`  BIGINT UNSIGNED NOT NULL,
  `setting_key` VARCHAR(96)  NOT NULL,
  `old_value`   TEXT         NULL,
  `new_value`   TEXT         NULL,
  `reason`      VARCHAR(255) NULL,
  `changed_by`  BIGINT UNSIGNED NULL,
  `changed_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_settings_history_key` (`setting_key`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Conversations + messages
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `conversations` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`              VARCHAR(20)  NOT NULL DEFAULT 'direct',
  `title`             VARCHAR(120) NULL,
  `avatar_path`       VARCHAR(255) NULL,
  `description`       VARCHAR(255) NULL,
  `created_by`        BIGINT UNSIGNED NULL,
  `owner_id`          BIGINT UNSIGNED NULL,
  `group_id`          BIGINT UNSIGNED NULL,
  `broadcast_id`      BIGINT UNSIGNED NULL,
  `last_message_id`   BIGINT UNSIGNED NULL,
  `last_activity_at`  DATETIME     NOT NULL,
  `created_at`        DATETIME     NOT NULL,
  `updated_at`        DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_conversations_activity` (`last_activity_at`),
  KEY `ix_conversations_type` (`type`),
  KEY `ix_conversations_owner` (`owner_id`),
  KEY `ix_conversations_group` (`group_id`),
  KEY `ix_conversations_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `conversation_members` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id`      BIGINT UNSIGNED NOT NULL,
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `role`                 VARCHAR(20)  NOT NULL DEFAULT 'member',
  `status`               VARCHAR(20)  NOT NULL DEFAULT 'active',
  `joined_at`            DATETIME     NOT NULL,
  `left_at`              DATETIME     NULL,
  `last_read_message_id` BIGINT UNSIGNED NULL,
  `muted_until`          DATETIME     NULL,
  `archived`             TINYINT(1)   NOT NULL DEFAULT 0,
  `pinned`               TINYINT(1)   NOT NULL DEFAULT 0,
  `notification_level`   VARCHAR(20)  NOT NULL DEFAULT 'all',
  `created_at`           DATETIME     NOT NULL,
  `updated_at`           DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_conversation_members` (`conversation_id`, `user_id`),
  KEY `ix_conversation_members_user` (`user_id`, `status`),
  KEY `ix_conversation_members_conv` (`conversation_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `sender_id`       BIGINT UNSIGNED NULL,
  `type`            VARCHAR(20)  NOT NULL DEFAULT 'text',
  `body`            TEXT         NULL,
  `body_ciphertext` MEDIUMTEXT   NULL,
  `nonce`           VARCHAR(80)  NULL,
  `e2e`             TINYINT(1)   NOT NULL DEFAULT 0,
  `reply_to_id`     BIGINT UNSIGNED NULL,
  `forwarded_from_message_id` BIGINT UNSIGNED NULL,
  `origin_id`       BIGINT UNSIGNED NULL,
  `media_id`        BIGINT UNSIGNED NULL,
  `meta`            TEXT         NULL,
  `is_pinned`       TINYINT(1)   NOT NULL DEFAULT 0,
  `client_msg_id`  VARCHAR(64)  NULL,
  `edited_at`       DATETIME     NULL,
  `deleted_at`      DATETIME     NULL,
  `deleted_by`      BIGINT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_messages_conversation` (`conversation_id`, `id`),
  KEY `ix_messages_sender` (`sender_id`, `id`),
  KEY `ix_messages_created` (`created_at`),
  KEY `ix_messages_origin` (`origin_id`),
   KEY `ix_messages_reply` (`reply_to_id`),
  UNIQUE KEY `ux_messages_client_msg_id` (`sender_id`, `client_msg_id`),
   FULLTEXT KEY `ft_messages_body` (`body`)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_media` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `media_id`   BIGINT UNSIGNED NOT NULL,
  `position`   INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_message_media_message` (`message_id`),
  KEY `ix_message_media_media` (`media_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_receipts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id`   BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `delivered_at` DATETIME     NULL,
  `read_at`      DATETIME     NULL,
  `created_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_message_receipts` (`message_id`, `user_id`),
  KEY `ix_message_receipts_user` (`user_id`, `message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_stars` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_message_stars` (`message_id`, `user_id`),
  KEY `ix_message_stars_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_drafts` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `body`            TEXT        NULL,
  `updated_at`      DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_message_drafts` (`user_id`, `conversation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `scheduled_messages` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `body`            TEXT        NULL,
  `type`            VARCHAR(20) NOT NULL DEFAULT 'text',
  `media_id`        BIGINT UNSIGNED NULL,
  `send_at`         DATETIME    NOT NULL,
  `status`          VARCHAR(20) NOT NULL DEFAULT 'pending',
  `sent_message_id` BIGINT UNSIGNED NULL,
  `created_at`      DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_scheduled_messages_due` (`status`, `send_at`),
  KEY `ix_scheduled_messages_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Media library (files live outside the web root)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `media` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_id`       BIGINT UNSIGNED NOT NULL,
  `kind`           VARCHAR(16)  NOT NULL DEFAULT 'image',
  `original_name`  VARCHAR(255) NOT NULL DEFAULT '',
  `mime_type`      VARCHAR(120) NOT NULL DEFAULT '',
  `size_bytes`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `width`          INT UNSIGNED NULL,
  `height`         INT UNSIGNED NULL,
  `duration_ms`    INT UNSIGNED NULL,
  `storage_path`   VARCHAR(255) NOT NULL,
  `thumb_path`     VARCHAR(255) NULL,
  `sha256`         CHAR(64)     NULL,
  `phash`          VARCHAR(32)  NULL,
  `origin_id`      BIGINT UNSIGNED NULL,
  `visibility`     VARCHAR(16)  NOT NULL DEFAULT 'private',
  `is_locked`      TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`     DATETIME     NOT NULL,
  `deleted_at`     DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_media_owner` (`owner_id`, `id`),
  KEY `ix_media_sha256` (`sha256`),
  KEY `ix_media_origin` (`origin_id`),
  KEY `ix_media_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Groups (extended) + subgroups + group content
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `groups` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_id`         BIGINT UNSIGNED NOT NULL,
  `name`             VARCHAR(120) NOT NULL,
  `description`      VARCHAR(255) NULL,
  `rules`            TEXT         NULL,
  `avatar_path`      VARCHAR(255) NULL,
  `privacy`          VARCHAR(16)  NOT NULL DEFAULT 'public',
  `who_can_post`     VARCHAR(20)  NOT NULL DEFAULT 'all',
  `max_members`      INT UNSIGNED NOT NULL DEFAULT 500,
  `join_price_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `is_premium`       TINYINT(1)   NOT NULL DEFAULT 0,
  `member_limit`     INT UNSIGNED NOT NULL DEFAULT 500,
  `created_at`       DATETIME     NOT NULL,
  `updated_at`       DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_groups_owner` (`owner_id`),
  KEY `ix_groups_premium` (`is_premium`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_members` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`     BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role`         VARCHAR(20)  NOT NULL DEFAULT 'member',
  `status`       VARCHAR(20)  NOT NULL DEFAULT 'active',
  `premium_paid` TINYINT(1)   NOT NULL DEFAULT 0,
  `approved_by`  BIGINT UNSIGNED NULL,
  `joined_at`    DATETIME     NOT NULL,
  `left_at`      DATETIME     NULL,
  `created_at`   DATETIME     NOT NULL,
  `updated_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_members` (`group_id`, `user_id`),
  KEY `ix_group_members_user` (`user_id`, `status`),
  KEY `ix_group_members_group` (`group_id`, `status`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subgroups` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`    BIGINT UNSIGNED NOT NULL,
  `parent_id`   BIGINT UNSIGNED NULL,
  `name`        VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NULL,
  `is_private`  TINYINT(1)   NOT NULL DEFAULT 0,
  `created_by`  BIGINT UNSIGNED NOT NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_subgroups_group` (`group_id`),
  KEY `ix_subgroups_parent` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subgroup_members` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subgroup_id` BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `role`        VARCHAR(20)  NOT NULL DEFAULT 'member',
  `joined_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subgroup_members` (`subgroup_id`, `user_id`),
  KEY `ix_subgroup_members_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_media` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`      BIGINT UNSIGNED NOT NULL,
  `media_id`      BIGINT UNSIGNED NOT NULL,
  `uploaded_by`   BIGINT UNSIGNED NOT NULL,
  `title`         VARCHAR(160) NULL,
  `is_premium`    TINYINT(1)   NOT NULL DEFAULT 0,
  `price_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_group_media_group` (`group_id`),
  KEY `ix_group_media_media` (`media_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_podcasts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`     BIGINT UNSIGNED NOT NULL,
  `media_id`     BIGINT UNSIGNED NULL,
  `title`        VARCHAR(160) NOT NULL,
  `description`  VARCHAR(255) NULL,
  `episode_no`   INT UNSIGNED NOT NULL DEFAULT 1,
  `is_premium`   TINYINT(1)   NOT NULL DEFAULT 0,
  `price_units`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_by`   BIGINT UNSIGNED NOT NULL,
  `published_at` DATETIME     NULL,
  `created_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_group_podcasts_group` (`group_id`, `published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_announcements` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`   BIGINT UNSIGNED NOT NULL,
  `body`       TEXT        NOT NULL,
  `created_by` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_group_announcements_group` (`group_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Broadcast lists
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `broadcasts` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sender_id`       BIGINT UNSIGNED NOT NULL,
  `name`            VARCHAR(120) NOT NULL DEFAULT '',
  `recipient_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      DATETIME     NOT NULL,
  `updated_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_broadcasts_sender` (`sender_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `broadcast_recipients` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `broadcast_id`    BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `conversation_id` BIGINT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_broadcast_recipients` (`broadcast_id`, `user_id`),
  KEY `ix_broadcast_recipients_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status (24h stories)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `statuses` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `type`          VARCHAR(16)  NOT NULL DEFAULT 'text',
  `body`          TEXT         NULL,
  `caption`       VARCHAR(255) NULL,
  `media_id`      BIGINT UNSIGNED NULL,
  `background`    VARCHAR(32)  NULL,
  `story_group_id` VARCHAR(64)  NULL,
  `sequence_number` INT UNSIGNED NOT NULL DEFAULT 1,
  `privacy_mode`  VARCHAR(32)  NOT NULL DEFAULT 'contacts',
  `origin_id`     BIGINT UNSIGNED NULL,
  `shared_post_id` BIGINT UNSIGNED NULL,
  `is_public`     TINYINT(1)   NOT NULL DEFAULT 1,
  `expires_at`    DATETIME     NOT NULL,
  `created_at`    DATETIME     NOT NULL,
  `edited_at`     DATETIME     NULL,
  `deleted_at`    DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_statuses_user` (`user_id`, `id`),
  KEY `ix_statuses_expires` (`expires_at`),
  KEY `ix_statuses_group` (`story_group_id`, `sequence_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_views` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`  BIGINT UNSIGNED NOT NULL,
  `viewer_id`  BIGINT UNSIGNED NOT NULL,
  `viewed_at`  DATETIME     NOT NULL,
  `duration_ms` INT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_views` (`status_id`, `viewer_id`),
  KEY `ix_status_views_viewer` (`viewer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_mutes` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `target_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_mutes` (`user_id`, `target_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status media (multiple items per status / story sequence)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_media` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`      BIGINT UNSIGNED NOT NULL,
  `media_id`       BIGINT UNSIGNED NOT NULL,
  `position`       INT UNSIGNED NOT NULL DEFAULT 0,
  `duration_ms`    INT UNSIGNED NULL,
  `created_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_media` (`status_id`, `position`),
  KEY `ix_status_media_status` (`status_id`),
  CONSTRAINT `fk_sm_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sm_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status reactions (emoji reactions on statuses)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_reactions` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`  BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `emoji`      VARCHAR(10) NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_reaction` (`status_id`, `user_id`, `emoji`),
  KEY `ix_status_reactions_status` (`status_id`),
  KEY `ix_status_reactions_user` (`user_id`),
  CONSTRAINT `fk_sr_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status replies (direct replies to a status)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_replies` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`   BIGINT UNSIGNED NOT NULL,
  `reply_to_id` BIGINT UNSIGNED NOT NULL,
  `body`        TEXT          NOT NULL,
  `media_id`    BIGINT UNSIGNED NULL,
  `created_at`  DATETIME      NOT NULL,
  `deleted_at`  DATETIME      NULL,
  PRIMARY KEY (`id`),
  KEY `ix_status_replies_status` (`status_id`),
  KEY `ix_status_replies_reply_to` (`reply_to_id`),
  CONSTRAINT `fk_srp_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_srp_reply_to` FOREIGN KEY (`reply_to_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_srp_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status mentions (users tagged/mentioned in a status)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_mentions` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`  BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_mention` (`status_id`, `user_id`),
  KEY `ix_status_mentions_status` (`status_id`),
  KEY `ix_status_mentions_user` (`user_id`),
  CONSTRAINT `fk_smen_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_smen_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status privacy settings (granular per-user privacy)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_privacy_settings` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`        BIGINT UNSIGNED NOT NULL,
  `privacy_mode`   VARCHAR(32) NOT NULL DEFAULT 'contacts',
  `updated_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_privacy_user` (`user_id`),
  CONSTRAINT `fk_sps_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status privacy exclusions/inclusions (friends_except / only_share_with)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_privacy_lists` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `list_type`     VARCHAR(16) NOT NULL, -- 'except' | 'only'
  `target_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_status_privacy_list` (`user_id`, `list_type`, `target_user_id`),
  KEY `ix_status_privacy_lists_user` (`user_id`),
  KEY `ix_status_privacy_lists_target` (`target_user_id`),
  CONSTRAINT `fk_spl_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_spl_target` FOREIGN KEY (`target_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Status reports (moderation reports)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_reports` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status_id`    BIGINT UNSIGNED NOT NULL,
  `reporter_id`  BIGINT UNSIGNED NOT NULL,
  `reason`       VARCHAR(60)   NOT NULL,
  `note`         VARCHAR(1000) NULL,
  `status`       VARCHAR(16)   NOT NULL DEFAULT 'open',
  `reviewed_by`  BIGINT UNSIGNED NULL,
  `reviewed_at`  DATETIME      NULL,
  `review_note`  VARCHAR(1000) NULL,
  `created_at`   DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_status_reports_status` (`status_id`),
  KEY `ix_status_reports_reporter` (`reporter_id`),
  KEY `ix_status_reports_status_col` (`status`),
  CONSTRAINT `fk_srep_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_srep_reporter` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_srep_reviewed_by` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Feed: posts, comments, reactions
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `posts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `author_id`    BIGINT UNSIGNED NOT NULL,
  `body`         TEXT         NULL,
  `visibility`   VARCHAR(16)  NOT NULL DEFAULT 'friends',
  `origin_id`    BIGINT UNSIGNED NULL,
  `shared_post_id` BIGINT UNSIGNED NULL,
  `comment_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `like_count`   INT UNSIGNED NOT NULL DEFAULT 0,
  `share_count`  INT UNSIGNED NOT NULL DEFAULT 0,
  `view_count`   INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL,
  `updated_at`   DATETIME     NOT NULL,
  `edited_at`    DATETIME     NULL,
  `deleted_at`   DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_posts_author` (`author_id`, `id`),
  KEY `ix_posts_created` (`created_at`),
  KEY `ix_posts_visibility` (`visibility`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `post_media` (
  `id`       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `post_id`  BIGINT UNSIGNED NOT NULL,
  `media_id` BIGINT UNSIGNED NOT NULL,
  `position` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_post_media_post` (`post_id`),
  KEY `ix_post_media_media` (`media_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comments` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `post_id`    BIGINT UNSIGNED NOT NULL,
  `author_id`  BIGINT UNSIGNED NOT NULL,
  `parent_id`  BIGINT UNSIGNED NULL,
  `body`       TEXT         NULL,
  `origin_id`  BIGINT UNSIGNED NULL,
  `like_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL,
  `updated_at` DATETIME     NOT NULL,
  `edited_at`  DATETIME     NULL,
  `deleted_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_comments_post` (`post_id`, `id`),
  KEY `ix_comments_parent` (`parent_id`),
  KEY `ix_comments_author` (`author_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reactions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_type` VARCHAR(16)  NOT NULL,
  `target_id`   BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `reaction`    VARCHAR(16)  NOT NULL DEFAULT 'like',
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reactions` (`target_type`, `target_id`, `user_id`),
  KEY `ix_reactions_target` (`target_type`, `target_id`),
  KEY `ix_reactions_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Calls (WebRTC signalling, rooms, logs)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rooms` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_code`     VARCHAR(64)  NOT NULL,
  `owner_id`      BIGINT UNSIGNED NOT NULL,
  `participant_id` BIGINT UNSIGNED NULL,
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'waiting',
  `kind`          VARCHAR(16)  NOT NULL DEFAULT 'video',
  `started_at`    DATETIME     NULL,
  `ended_at`      DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rooms_code` (`room_code`),
  KEY `ix_rooms_status` (`status`, `created_at`),
  KEY `ix_rooms_owner` (`owner_id`),
  KEY `ix_rooms_participant` (`participant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `room_participants` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id`    BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `role`       VARCHAR(16)  NOT NULL DEFAULT 'caller',
  `joined_at`  DATETIME     NOT NULL,
  `left_at`    DATETIME     NULL,
  `sdp`        TEXT         NULL,
  `ice`        TEXT         NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_room_participants` (`room_id`, `user_id`),
  KEY `ix_room_participants_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `signals` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id`     BIGINT UNSIGNED NOT NULL,
  `from_user_id` BIGINT UNSIGNED NOT NULL,
  `to_user_id`  BIGINT UNSIGNED NOT NULL,
  `type`        VARCHAR(20)  NOT NULL DEFAULT 'candidate',
  `payload`     TEXT         NULL,
  `consumed`    TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`  DATETIME     NOT NULL,
  `expires_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_signals_room` (`room_id`, `id`),
  KEY `ix_signals_to_user` (`to_user_id`, `id`),
  KEY `ix_signals_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `call_logs` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id`         BIGINT UNSIGNED NULL,
  `caller_id`       BIGINT UNSIGNED NULL,
  `callee_id`       BIGINT UNSIGNED NULL,
  `status`          VARCHAR(20)  NOT NULL DEFAULT 'completed',
  `network_type`    VARCHAR(20)  NULL,
  `end_reason`      VARCHAR(40)  NULL,
  `started_at`      DATETIME     NULL,
  `answered_at`     DATETIME     NULL,
  `ended_at`        DATETIME     NULL,
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_call_logs_caller` (`caller_id`, `created_at`),
  KEY `ix_call_logs_callee` (`callee_id`, `created_at`),
  KEY `ix_call_logs_room` (`room_id`),
  KEY `ix_call_logs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Origin & ownership (content fingerprinting, reshares, disputes)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `origin_records` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `content_hash`    CHAR(64)     NOT NULL,
  `content_type`    VARCHAR(32)  NOT NULL DEFAULT 'file',
  `media_id`        BIGINT UNSIGNED NULL,
  `first_sender_id` BIGINT UNSIGNED NOT NULL,
  `first_shared_at` DATETIME     NOT NULL,
  `visibility`      VARCHAR(16)  NOT NULL DEFAULT 'private',
  `is_disputed`     TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`      DATETIME     NOT NULL,
  `updated_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_origin_records_hash` (`content_hash`),
  KEY `ix_origin_records_sender` (`first_sender_id`),
  KEY `ix_origin_records_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `content_fingerprints` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `origin_id`  BIGINT UNSIGNED NOT NULL,
  `kind`       VARCHAR(16)  NOT NULL DEFAULT 'phash',
  `fingerprint` VARCHAR(80) NULL,
  `distance`   INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_content_fingerprints_origin` (`origin_id`),
  KEY `ix_content_fingerprints_kind` (`kind`, `fingerprint`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `origin_links` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `origin_id`  BIGINT UNSIGNED NOT NULL,
  `message_id` BIGINT UNSIGNED NULL,
  `media_id`   BIGINT UNSIGNED NULL,
  `post_id`    BIGINT UNSIGNED NULL,
  `comment_id` BIGINT UNSIGNED NULL,
  `link_type`  VARCHAR(16)  NOT NULL DEFAULT 'reshare',
  `created_by` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_origin_links_origin` (`origin_id`),
  KEY `ix_origin_links_message` (`message_id`),
  KEY `ix_origin_links_post` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `disputes` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `origin_id`          BIGINT UNSIGNED NOT NULL,
  `claimant_id`        BIGINT UNSIGNED NOT NULL,
  `original_creator_id` BIGINT UNSIGNED NULL,
  `status`             VARCHAR(24)  NOT NULL DEFAULT 'open',
  `reason`             VARCHAR(255) NOT NULL DEFAULT '',
  `evidence`           TEXT         NULL,
  `resolution_note`    TEXT         NULL,
  `resolved_by`        BIGINT UNSIGNED NULL,
  `created_at`         DATETIME     NOT NULL,
  `updated_at`         DATETIME     NOT NULL,
  `resolved_at`        DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_disputes_origin` (`origin_id`),
  KEY `ix_disputes_claimant` (`claimant_id`),
  KEY `ix_disputes_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quote_links` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id`        BIGINT UNSIGNED NOT NULL,
  `original_message_id` BIGINT UNSIGNED NOT NULL,
  `origin_id`         BIGINT UNSIGNED NULL,
  `quoted_text`       TEXT         NULL,
  `created_at`        DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_quote_links_message` (`message_id`),
  KEY `ix_quote_links_original` (`original_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Wallet: double-entry ledger
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wallets` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `currency`             VARCHAR(8)   NOT NULL DEFAULT 'COIN',
  `balance_units`        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `lifetime_earned_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `lifetime_spent_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `is_frozen`            TINYINT(1)   NOT NULL DEFAULT 0,
  `frozen_reason`        VARCHAR(255) NULL,
  `created_at`           DATETIME     NOT NULL,
  `updated_at`           DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wallets_user` (`user_id`, `currency`),
  KEY `ix_wallets_balance` (`balance_units`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ledger_entries` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `txn_id`         VARCHAR(40)  NOT NULL,
  `account`        VARCHAR(64)  NOT NULL,
  `user_id`        BIGINT UNSIGNED NULL,
  `direction`      VARCHAR(8)   NOT NULL,
  `amount_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `balance_after_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `currency`       VARCHAR(8)   NOT NULL DEFAULT 'COIN',
  `reference_type` VARCHAR(40)  NULL,
  `reference_id`   BIGINT UNSIGNED NULL,
  `note`           VARCHAR(255) NULL,
  `created_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ledger_txn` (`txn_id`),
  KEY `ix_ledger_user` (`user_id`, `id`),
  KEY `ix_ledger_reference` (`reference_type`, `reference_id`),
  KEY `ix_ledger_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `coin_packages` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(80)  NOT NULL,
  `coins`         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `bonus_coins`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `price_minor`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `currency`      VARCHAR(8)   NOT NULL DEFAULT 'NGN',
  `is_popular`    TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`    INT UNSIGNED NOT NULL DEFAULT 100,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_coin_packages_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `provider`         VARCHAR(32)  NOT NULL DEFAULT 'mock',
  `provider_reference` VARCHAR(120) NULL,
  `idempotency_key`  VARCHAR(80)  NULL,
  `package_id`       BIGINT UNSIGNED NULL,
  `coins`            BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `amount_minor`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `currency`         VARCHAR(8)   NOT NULL DEFAULT 'NGN',
  `status`           VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `raw_payload`      TEXT         NULL,
  `paid_at`          DATETIME     NULL,
  `created_at`       DATETIME     NOT NULL,
  `updated_at`       DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payments_provider_ref` (`provider`, `provider_reference`),
  UNIQUE KEY `uq_payments_idempotency` (`idempotency_key`),
  KEY `ix_payments_user` (`user_id`, `created_at`),
  KEY `ix_payments_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_requests` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `payment_id`        BIGINT UNSIGNED NULL,
  `package_id`        BIGINT UNSIGNED NULL,
  `coins`             BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `amount_minor`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `currency`          VARCHAR(8)   NOT NULL DEFAULT 'NGN',
  `bank`              VARCHAR(80)  NULL,
  `account_name`      VARCHAR(120) NULL,
  `account_number`    VARCHAR(40)  NULL,
  `reference`         VARCHAR(120) NULL,
  `paid_at`           DATETIME     NULL,
  `evidence_media_id` BIGINT UNSIGNED NULL,
  `note`              VARCHAR(500) NULL,
  `status`            VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `reviewed_by`       BIGINT UNSIGNED NULL,
  `reviewed_at`       DATETIME     NULL,
  `review_note`       VARCHAR(500) NULL,
  `resubmissions`     INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`        DATETIME     NOT NULL,
  `updated_at`        DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_payment_requests_user` (`user_id`, `created_at`),
  KEY `ix_payment_requests_status` (`status`, `created_at`),
  CONSTRAINT `fk_payment_requests_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ledger_commissions` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `txn_id`            VARCHAR(40)  NOT NULL,
  `sale_type`         VARCHAR(40)  NOT NULL DEFAULT 'sale',
  `reference_type`    VARCHAR(40)  NOT NULL DEFAULT '',
  `reference_id`      BIGINT UNSIGNED NULL,
  `gross_units`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `platform_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `creator_units`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `referrer_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `commission_percent` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `currency`          VARCHAR(8)   NOT NULL DEFAULT 'COIN',
  `note`              VARCHAR(255) NULL,
  `created_at`        DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ledger_commissions_txn` (`txn_id`),
  KEY `ix_ledger_commissions_reference` (`reference_type`, `reference_id`),
  KEY `ix_ledger_commissions_sale` (`sale_type`),
  KEY `ix_ledger_commissions_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `withdrawals` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `amount_units`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `fee_units`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `net_units`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status`        VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `method`        VARCHAR(32)  NOT NULL DEFAULT 'bank',
  `details`       TEXT         NULL,
  `note`          VARCHAR(255) NULL,
  `requested_at`  DATETIME     NOT NULL,
  `reviewed_by`   BIGINT UNSIGNED NULL,
  `reviewed_at`   DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_withdrawals_user` (`user_id`, `created_at`),
  KEY `ix_withdrawals_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `commission_rules` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(120) NOT NULL,
  `scope`         VARCHAR(16)  NOT NULL DEFAULT 'global',
  `sale_type`     VARCHAR(40)  NOT NULL DEFAULT 'all',
  `percent`       DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `fixed_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `min_units`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `creator_id`    BIGINT UNSIGNED NULL,
  `priority`      INT UNSIGNED NOT NULL DEFAULT 100,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_commission_rules_lookup` (`sale_type`, `scope`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `referrals` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `referrer_id` BIGINT UNSIGNED NOT NULL,
  `referee_id`  BIGINT UNSIGNED NOT NULL,
  `code`        VARCHAR(24)  NOT NULL DEFAULT '',
  `status`      VARCHAR(20)  NOT NULL DEFAULT 'active',
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_referrals_referee` (`referee_id`),
  KEY `ix_referrals_referrer` (`referrer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `referral_earnings` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `referral_id`  BIGINT UNSIGNED NOT NULL,
  `transaction_id` VARCHAR(40) NULL,
  `units`        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status`       VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `created_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_referral_earnings_referral` (`referral_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `trade_requests` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sender_id`       BIGINT UNSIGNED NOT NULL,
  `receiver_id`     BIGINT UNSIGNED NOT NULL,
  `amount_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `fee_units`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status`          VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `note`            VARCHAR(255) NULL,
  `conversation_id` BIGINT UNSIGNED NULL,
  `message_id`      BIGINT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL,
  `responded_at`    DATETIME     NULL,
  `completed_at`    DATETIME     NULL,
  `updated_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_trade_requests_sender` (`sender_id`, `created_at`),
  KEY `ix_trade_requests_receiver` (`receiver_id`, `created_at`),
  KEY `ix_trade_requests_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Premium content
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `premium_items` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id`     BIGINT UNSIGNED NOT NULL,
  `item_type`      VARCHAR(24)  NOT NULL DEFAULT 'post',
  `ref_id`         BIGINT UNSIGNED NOT NULL,
  `title`          VARCHAR(160) NULL,
  `price_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `access_mode`    VARCHAR(16)  NOT NULL DEFAULT 'permanent',
  `duration_hours` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_bundle`      TINYINT(1)   NOT NULL DEFAULT 0,
  `bundle_key`     VARCHAR(60)  NULL,
  `watermark`      TINYINT(1)   NOT NULL DEFAULT 0,
  `currency`       VARCHAR(8)   NOT NULL DEFAULT 'COIN',
  `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`     DATETIME     NOT NULL,
  `updated_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_premium_items_creator` (`creator_id`),
  KEY `ix_premium_items_ref` (`item_type`, `ref_id`),
  KEY `ix_premium_items_bundle` (`bundle_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `unlocks` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `premium_item_id` BIGINT UNSIGNED NOT NULL,
  `cost_units`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `unlocked_at`     DATETIME     NOT NULL,
  `expires_at`      DATETIME     NULL,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_unlocks_user_item` (`user_id`, `premium_item_id`),
  KEY `ix_unlocks_item` (`premium_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `premium_purchases` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `item_type`  VARCHAR(24)  NOT NULL,
  `ref_id`     BIGINT UNSIGNED NOT NULL,
  `units`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_premium_purchases_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subscription_plans` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `plan_key`     VARCHAR(40)  NOT NULL,
  `name`         VARCHAR(80)  NOT NULL,
  `price_units`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `duration_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `features`     TEXT         NULL,
  `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL,
  `updated_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subscription_plans_key` (`plan_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_subscriptions` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `plan_id`    BIGINT UNSIGNED NULL,
  `plan_key`   VARCHAR(40)  NOT NULL DEFAULT '',
  `starts_at`  DATETIME     NOT NULL,
  `expires_at` DATETIME     NULL,
  `status`     VARCHAR(20)  NOT NULL DEFAULT 'active',
  `created_at` DATETIME     NOT NULL,
  `updated_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_user_subscriptions_user` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Reporting, moderation, appeals
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `report_categories` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `cat_key`     VARCHAR(40)  NOT NULL,
  `label`       VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `priority`    INT UNSIGNED NOT NULL DEFAULT 50,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`  INT UNSIGNED NOT NULL DEFAULT 100,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_report_categories_key` (`cat_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reports` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reporter_id`   BIGINT UNSIGNED NOT NULL,
  `target_type`   VARCHAR(24)  NOT NULL,
  `target_id`     BIGINT UNSIGNED NOT NULL,
  `category_id`   BIGINT UNSIGNED NOT NULL,
  `note`          VARCHAR(1000) NULL,
  `evidence`      TEXT         NULL,
  `priority`      INT UNSIGNED NOT NULL DEFAULT 50,
  `status`        VARCHAR(20)  NOT NULL DEFAULT 'open',
  `assigned_to`   BIGINT UNSIGNED NULL,
  `resolution`    VARCHAR(255) NULL,
  `block_requester` TINYINT(1) NOT NULL DEFAULT 0,
  `reported_user_id` BIGINT UNSIGNED NULL,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  `resolved_at`   DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_reports_queue` (`status`, `priority`, `created_at`),
  KEY `ix_reports_target` (`target_type`, `target_id`),
  KEY `ix_reports_reporter` (`reporter_id`, `created_at`),
  KEY `ix_reports_reported_user` (`reported_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_actions` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `report_id`  BIGINT UNSIGNED NOT NULL,
  `admin_id`   BIGINT UNSIGNED NOT NULL,
  `action`     VARCHAR(32)  NOT NULL,
  `detail`     VARCHAR(500) NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_report_actions_report` (`report_id`),
  KEY `ix_report_actions_admin` (`admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `appeals` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `report_id`   BIGINT UNSIGNED NULL,
  `subject`     VARCHAR(160) NOT NULL DEFAULT '',
  `body`        TEXT         NULL,
  `status`      VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `resolution`  VARCHAR(255) NULL,
  `reviewed_by` BIGINT UNSIGNED NULL,
  `created_at`  DATETIME     NOT NULL,
  `reviewed_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_appeals_status` (`status`, `created_at`),
  KEY `ix_appeals_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Social graph, badges, link previews
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `follows` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `follower_id` BIGINT UNSIGNED NOT NULL,
  `followee_id` BIGINT UNSIGNED NOT NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_follows_pair` (`follower_id`, `followee_id`),
  KEY `ix_follows_followee` (`followee_id`),
  KEY `ix_follows_follower` (`follower_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_badges` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `badge_key`  VARCHAR(40)  NOT NULL,
  `granted_by` BIGINT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_badges` (`user_id`, `badge_key`),
  KEY `ix_user_badges_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Identity verification (NIN / vNIN) - provider-agnostic
-- Raw NIN / vNIN is NEVER stored. Only HMAC-SHA256 fingerprints keyed
-- with the application pepper are kept, so no real-world identity can be
-- read from the database.
-- ---------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `user_verifications` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`             BIGINT UNSIGNED NOT NULL,
  `provider`            VARCHAR(32)     NOT NULL DEFAULT 'mock',
  `provider_reference`  VARCHAR(120)    NULL,
  `status`              VARCHAR(20)     NOT NULL DEFAULT 'pending' COMMENT 'pending | verified | rejected',
  `identity_fingerprint` CHAR(64)      NULL COMMENT 'HMAC-SHA256(pepper, normalised NIN/vNIN) — unique per real identity',
  `phone_fingerprint`   CHAR(64)      NULL COMMENT 'HMAC-SHA256(pepper, phone) — unique when provided',
  `email_fingerprint`   CHAR(64)      NULL COMMENT 'HMAC-SHA256(pepper, email) — unique when provided',
  `submitted_at`        DATETIME        NOT NULL,
  `verified_at`         DATETIME        NULL,
  `rejected_at`         DATETIME        NULL,
  `retry_count`         INT UNSIGNED    NOT NULL DEFAULT 0,
  `last_error`          VARCHAR(500)    NULL,
  `created_at`          DATETIME        NOT NULL,
  `updated_at`          DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_verifications_user` (`user_id`),
  UNIQUE KEY `uq_user_verifications_identity` (`identity_fingerprint`),
  UNIQUE KEY `uq_user_verifications_phone` (`phone_fingerprint`),
  UNIQUE KEY `uq_user_verifications_email` (`email_fingerprint`),
  KEY `ix_user_verifications_status` (`status`),
  KEY `ix_user_verifications_user` (`user_id`),
  KEY `ix_user_verifications_provider` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `identity_registry` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `identity_fingerprint` CHAR(64)      NOT NULL COMMENT 'Reserved real-world identity',
  `owning_user_id`      BIGINT UNSIGNED NOT NULL COMMENT 'Account that holds the verified identity',
  `verification_id`     BIGINT UNSIGNED NULL COMMENT 'Verification row that reserved the identity',
  `reserved_at`         DATETIME        NOT NULL,
  `released_at`         DATETIME        NULL COMMENT 'When the reservation was released',
  `created_at`          DATETIME        NOT NULL,
  `updated_at`          DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_identity_registry_fingerprint` (`identity_fingerprint`),
  KEY `ix_identity_registry_owner` (`owning_user_id`),
  KEY `ix_identity_registry_verification` (`verification_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `verification_audit_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NULL,
  `actor_id`    BIGINT UNSIGNED NULL COMMENT 'Administrator who acted, if any',
  `action`      VARCHAR(40)  NOT NULL COMMENT 'submit | verify | reject | badge_change | flag | unflag | petition | reserve | release',
  `provider`    VARCHAR(32)  NULL,
  `detail`      TEXT         NULL,
  `ip`          VARCHAR(45)  NULL,
  `user_agent`  VARCHAR(255) NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_verification_audit_user` (`user_id`),
  KEY `ix_verification_audit_action` (`action`, `created_at`),
  KEY `ix_verification_audit_actor` (`actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `provider_configurations` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider_key` VARCHAR(32)   NOT NULL COMMENT 'prembly | dojah | verifyme | smile_identity | nimc | mock',
  `display_name` VARCHAR(120)  NOT NULL,
  `is_active`    TINYINT(1)    NOT NULL DEFAULT 0,
  `priority`     INT UNSIGNED  NOT NULL DEFAULT 100 COMMENT 'Lower = tried first',
  `config`       TEXT          NULL COMMENT 'Provider credentials / endpoints (encrypted at rest)',
  `created_at`   DATETIME      NOT NULL,
  `updated_at`   DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_provider_configurations_key` (`provider_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `link_previews` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `url_hash`    CHAR(64)     NOT NULL,
  `url`         VARCHAR(1000) NOT NULL,
  `title`       VARCHAR(255) NULL,
  `description` VARCHAR(500) NULL,
  `image_url`   VARCHAR(500) NULL,
  `site_name`   VARCHAR(120) NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_link_previews_hash` (`url_hash`),
  KEY `ix_link_previews_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Notifications, push tokens, encryption keys
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notifications` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `type`            VARCHAR(40)  NOT NULL DEFAULT 'system',
  `title`           VARCHAR(160) NOT NULL DEFAULT '',
  `body`            VARCHAR(500) NOT NULL DEFAULT '',
  `data`            TEXT         NULL,
  `actor_id`        BIGINT UNSIGNED NULL,
  `conversation_id` BIGINT UNSIGNED NULL,
  `message_id`      BIGINT UNSIGNED NULL,
  `read_at`         DATETIME     NULL,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_notifications_user` (`user_id`, `id`),
  KEY `ix_notifications_unread` (`user_id`, `read_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_settings` (
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `feature`       VARCHAR(40)  NOT NULL DEFAULT 'all',
  `level`         VARCHAR(20)  NOT NULL DEFAULT 'all',
  `quiet_start`   TIME         NULL,
  `quiet_end`     TIME         NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`user_id`, `feature`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `device_tokens` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `token`        VARCHAR(255) NOT NULL,
  `platform`     VARCHAR(16)  NOT NULL DEFAULT 'android',
  `app_version`  VARCHAR(24)  NULL,
  `device_name`  VARCHAR(120) NULL,
  `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
  `last_seen_at` DATETIME     NULL,
  `created_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_tokens_token` (`token`),
  KEY `ix_device_tokens_user` (`user_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `encryption_keys` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `device_id`   VARCHAR(64)  NOT NULL,
  `public_key`  TEXT         NOT NULL,
  `key_type`    VARCHAR(24)  NOT NULL DEFAULT 'x25519',
  `fingerprint` VARCHAR(80)  NULL,
  `created_at`  DATETIME     NOT NULL,
  `revoked_at`  DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_encryption_keys_device` (`user_id`, `device_id`),
  KEY `ix_encryption_keys_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `device_keys` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `device_id`    VARCHAR(64)  NOT NULL,
  `device_name`  VARCHAR(120) NULL,
  `identity_key` TEXT         NULL,
  `signed_prekey` TEXT        NULL,
  `verified`     TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL,
  `last_seen_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_keys_device` (`user_id`, `device_id`),
  KEY `ix_device_keys_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `encrypted_key_backups` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `device_id`        VARCHAR(64)  NOT NULL DEFAULT '',
  `encrypted_backup` TEXT         NOT NULL,
  `salt`             VARCHAR(128) NULL,
  `iv`               VARCHAR(64)  NULL,
  `kdf`              VARCHAR(32)  NOT NULL DEFAULT 'PBKDF2',
  `kdf_params`       TEXT         NULL,
  `created_at`       DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_encrypted_key_backups_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Legal pages, help centre, languages
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `page_versions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `page_key`     VARCHAR(48)  NOT NULL,
  `version`      INT UNSIGNED NOT NULL DEFAULT 1,
  `title`        VARCHAR(160) NOT NULL DEFAULT '',
  `body`         MEDIUMTEXT   NOT NULL,
  `summary`      VARCHAR(500) NULL,
  `is_default`   TINYINT(1)   NOT NULL DEFAULT 0,
  `published_at` DATETIME     NOT NULL,
  `created_by`   BIGINT UNSIGNED NULL,
  `created_at`   DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_page_versions` (`page_key`, `version`),
  KEY `ix_page_versions_page` (`page_key`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `page_acceptances` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `page_key`    VARCHAR(48)  NOT NULL,
  `version`     INT UNSIGNED NOT NULL,
  `accepted_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_page_acceptances` (`user_id`, `page_key`, `version`),
  KEY `ix_page_acceptances_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `help_articles` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug`       VARCHAR(120) NOT NULL,
  `title`      VARCHAR(160) NOT NULL,
  `body`       MEDIUMTEXT   NOT NULL,
  `category`   VARCHAR(60)  NOT NULL DEFAULT 'general',
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 100,
  `is_published` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME     NOT NULL,
  `updated_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_help_articles_slug` (`slug`),
  KEY `ix_help_articles_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `languages` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(12) NOT NULL,
  `name`        VARCHAR(80) NOT NULL,
  `native_name` VARCHAR(80) NULL,
  `is_default`  TINYINT(1)  NOT NULL DEFAULT 0,
  `translations` TEXT        NULL,
  `created_at`  DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_languages_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- System: announcements, audit, jobs, analytics
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `announcements` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`      VARCHAR(160) NOT NULL,
  `body`       VARCHAR(1000) NOT NULL DEFAULT '',
  `level`      VARCHAR(16)  NOT NULL DEFAULT 'info',
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
  `starts_at`  DATETIME     NULL,
  `ends_at`    DATETIME     NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_announcements_active` (`is_active`, `starts_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id`   BIGINT UNSIGNED NULL,
  `actor_role` VARCHAR(24)  NULL,
  `action`     VARCHAR(80)  NOT NULL,
  `target_type` VARCHAR(40) NULL,
  `target_id` VARCHAR(64)  NULL,
  `meta`       TEXT         NULL,
  `ip`         VARCHAR(45)  NULL,
  `user_agent` VARCHAR(255) NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_audit_actor` (`actor_id`, `id`),
  KEY `ix_audit_action` (`action`, `id`),
  KEY `ix_audit_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `job_queue` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `job_type`    VARCHAR(48)  NOT NULL,
  `payload`     TEXT         NULL,
  `status`      VARCHAR(16)  NOT NULL DEFAULT 'pending',
  `attempts`    INT UNSIGNED NOT NULL DEFAULT 0,
  `run_at`      DATETIME     NOT NULL,
  `locked_at`   DATETIME     NULL,
  `last_error`  VARCHAR(500) NULL,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_job_queue_due` (`status`, `run_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analytics_daily` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `metric_date`     DATE         NOT NULL,
  `metric_key`      VARCHAR(64)  NOT NULL,
  `dimension`       VARCHAR(32)  NOT NULL DEFAULT 'total',
  `dimension_value` VARCHAR(64)  NOT NULL DEFAULT '',
  `value`           DECIMAL(20,4) NOT NULL DEFAULT 0,
  `created_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_analytics_daily` (`metric_date`, `metric_key`, `dimension`, `dimension_value`),
  KEY `ix_analytics_daily_key` (`metric_key`, `metric_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `host_metrics` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `metric`     VARCHAR(64)  NOT NULL,
  `value`      VARCHAR(255) NOT NULL DEFAULT '0',
  `recorded_at` DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_host_metrics` (`metric`, `recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `slow_queries` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `path`        VARCHAR(160) NOT NULL DEFAULT '',
  `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `captured_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_slow_queries_time` (`captured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `data_requests` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `request_type` VARCHAR(24)  NOT NULL DEFAULT 'export',
  `status`       VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `file_path`    VARCHAR(255) NULL,
  `requested_at` DATETIME     NOT NULL,
  `completed_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `ix_data_requests_user` (`user_id`, `request_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- RBAC + Jurisdiction (Migration 004 & 005)
-- ---------------------------------------------------------------------

-- Countries (root of the recursive geographic hierarchy)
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

CREATE TABLE IF NOT EXISTS `states` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `country_id`  BIGINT UNSIGNED NULL,
  `name`        VARCHAR(120) NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_states_code` (`code`),
  KEY `ix_states_country` (`country_id`),
  KEY `ix_states_active` (`is_active`),
  CONSTRAINT `fk_states_country` FOREIGN KEY (`country_id`) REFERENCES `countries` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- Wards (official INEC Registration Areas; replaces `communities`)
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

-- Community Units (user-requested extensions under a Ward)
CREATE TABLE IF NOT EXISTS `community_units` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ward_id`              BIGINT UNSIGNED NOT NULL,
  `name`                 VARCHAR(120) NOT NULL,
  `type`                 VARCHAR(32)  NOT NULL DEFAULT 'estate',
  `status`               VARCHAR(16)  NOT NULL DEFAULT 'pending',
  `requested_by`         BIGINT UNSIGNED NULL,
  `approved_by`          BIGINT UNSIGNED NULL,
  `approved_at`          DATETIME NULL,
  `rejection_reason`     VARCHAR(255) NULL,
  `is_active`            TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`           DATETIME     NOT NULL,
  `updated_at`           DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_community_units_ward` (`ward_id`),
  KEY `ix_community_units_status` (`status`),
  KEY `ix_community_units_requested_by` (`requested_by`),
  CONSTRAINT `fk_cu_ward` FOREIGN KEY (`ward_id`) REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cu_requester` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cu_approver` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recursive geographic areas (future-proof backbone)
CREATE TABLE IF NOT EXISTS `geographic_areas` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id`   BIGINT UNSIGNED NULL,
  `type`        VARCHAR(32)  NOT NULL,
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

-- User Jurisdictions (temporal - one current, many historical)
CREATE TABLE IF NOT EXISTS `user_jurisdictions` (
  `id`                        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`                   BIGINT UNSIGNED NOT NULL,
  `state_id`                  BIGINT UNSIGNED NOT NULL,
  `lga_id`                    BIGINT UNSIGNED NOT NULL,
  `ward_id`                   BIGINT UNSIGNED NOT NULL,
  `community_unit_id`         BIGINT UNSIGNED NULL,
  `address`                   VARCHAR(500) NULL,
  `effective_from`            DATETIME NOT NULL,
  `effective_to`              DATETIME NULL,
  `is_current`                TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`                BIGINT UNSIGNED NULL,
  `created_at`                DATETIME NOT NULL,
  `updated_at`                DATETIME NOT NULL,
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

-- Address History (historical residential addresses)
CREATE TABLE IF NOT EXISTS `address_history` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `state_id`             BIGINT UNSIGNED NOT NULL,
  `lga_id`               BIGINT UNSIGNED NOT NULL,
  `ward_id`              BIGINT UNSIGNED NOT NULL,
  `community_unit_id`    BIGINT UNSIGNED NULL,
  `address`              VARCHAR(500) NULL,
  `effective_from`       DATETIME NOT NULL,
  `effective_to`         DATETIME NULL,
  `created_at`           DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_address_history_user` (`user_id`),
  KEY `ix_address_history_period` (`effective_from`, `effective_to`),
  CONSTRAINT `fk_ah_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_state`    FOREIGN KEY (`state_id`)    REFERENCES `states` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_lga`      FOREIGN KEY (`lga_id`)      REFERENCES `lgas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_ward`     FOREIGN KEY (`ward_id`)     REFERENCES `wards` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ah_community_unit` FOREIGN KEY (`community_unit_id`) REFERENCES `community_units` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relocation Requests (pending jurisdiction changes)
CREATE TABLE IF NOT EXISTS `relocation_requests` (
  `id`                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`                 BIGINT UNSIGNED NOT NULL,
  `from_state_id`           BIGINT UNSIGNED NULL,
  `from_lga_id`             BIGINT UNSIGNED NULL,
  `from_ward_id`            BIGINT UNSIGNED NULL,
  `to_state_id`             BIGINT UNSIGNED NOT NULL,
  `to_lga_id`               BIGINT UNSIGNED NOT NULL,
  `to_ward_id`              BIGINT UNSIGNED NOT NULL,
  `to_community_unit_id`    BIGINT UNSIGNED NULL,
  `to_address`              VARCHAR(500) NULL,
  `reason`                  VARCHAR(500) NULL,
  `status`                  VARCHAR(16) NOT NULL DEFAULT 'pending',
  `requested_at`            DATETIME NOT NULL,
  `reviewed_by`             BIGINT UNSIGNED NULL,
  `reviewed_at`             DATETIME NULL,
  `review_note`             VARCHAR(500) NULL,
  `created_at`              DATETIME NOT NULL,
  `updated_at`              DATETIME NOT NULL,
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

-- These three tables are also created by the migration chain (002/004). They
-- belong here as well so that a fresh install is complete - the data
-- migration below needs jurisdiction_assignments to exist.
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

CREATE TABLE IF NOT EXISTS `user_flag_petitions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `type`        VARCHAR(20)     NOT NULL COMMENT 'red_flag | yellow_badge',
  `body`        TEXT            NOT NULL,
  `status`      VARCHAR(20)     NOT NULL DEFAULT 'pending',
  `reviewed_by` BIGINT UNSIGNED NULL,
  `reviewed_at` DATETIME        NULL,
  `review_note` VARCHAR(500)    NULL,
  `created_at`  DATETIME        NOT NULL,
  `updated_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ufp_user`   (`user_id`),
  KEY `ix_ufp_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migrate existing jurisdiction_assignments into user_jurisdictions.
INSERT IGNORE INTO `user_jurisdictions`
  (`user_id`, `state_id`, `lga_id`, `ward_id`, `community_unit_id`, `address`, `effective_from`, `effective_to`, `is_current`, `created_by`, `created_at`, `updated_at`)
SELECT `user_id`, `state_id`, `lga_id`, `community_id`, NULL, NULL, `assigned_at`, NULL, 1, `assigned_by`, `created_at`, `updated_at`
FROM `jurisdiction_assignments`;

-- Widen code columns if an earlier run created them too narrow.
ALTER TABLE `states` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;
ALTER TABLE `lgas` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;
ALTER TABLE `wards` MODIFY COLUMN `code` VARCHAR(20) NOT NULL;

CREATE TABLE IF NOT EXISTS `roles` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`           VARCHAR(40)  NOT NULL,
  `name`          VARCHAR(120) NOT NULL,
  `description`   VARCHAR(255) NOT NULL DEFAULT '',
  `scope_level`   VARCHAR(20)  NOT NULL DEFAULT 'system',
  `is_system`     TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL,
  `updated_at`    DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_key` (`key`),
  KEY `ix_roles_scope` (`scope_level`),
  KEY `ix_roles_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`         VARCHAR(80)  NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `category`    VARCHAR(60)  NOT NULL DEFAULT 'general',
  `scope_level` VARCHAR(20)  NOT NULL DEFAULT 'system',
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL,
  `updated_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_key` (`key`),
  KEY `ix_permissions_category` (`category`),
  KEY `ix_permissions_scope` (`scope_level`),
  KEY `ix_permissions_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id`       BIGINT UNSIGNED NOT NULL,
  `permission_id` BIGINT UNSIGNED NOT NULL,
  `created_at`    DATETIME NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `ix_role_permissions_permission` (`permission_id`),
  CONSTRAINT `fk_rp_role`   FOREIGN KEY (`role_id`)   REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm`   FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_roles` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role_id`      BIGINT UNSIGNED NOT NULL,
  `scope_type`   VARCHAR(20) NOT NULL DEFAULT 'system',
  `scope_id`     BIGINT UNSIGNED NULL,
  `granted_by`   BIGINT UNSIGNED NULL,
  `granted_at`   DATETIME NOT NULL,
  `expires_at`   DATETIME NULL,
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

CREATE TABLE IF NOT EXISTS `user_disputes` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `complainant_id`  BIGINT UNSIGNED NOT NULL,
  `respondent_id`   BIGINT UNSIGNED NOT NULL,
  `ward_id`         BIGINT UNSIGNED NULL,
  `community_unit_id` BIGINT UNSIGNED NULL,
  `lga_id`          BIGINT UNSIGNED NULL,
  `state_id`        BIGINT UNSIGNED NULL,
  `title`           VARCHAR(160) NOT NULL DEFAULT '',
  `description`     TEXT NULL,
  `status`          VARCHAR(24) NOT NULL DEFAULT 'open',
  `priority`        INT UNSIGNED NOT NULL DEFAULT 50,
  `resolution`      TEXT NULL,
  `resolved_by`     BIGINT UNSIGNED NULL,
  `resolved_at`     DATETIME NULL,
  `escalated_to`    VARCHAR(20) NULL,
  `escalated_at`    DATETIME NULL,
  `escalation_reason` VARCHAR(255) NULL,
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_user_disputes_status` (`status`, `created_at`),
  KEY `ix_user_disputes_complainant` (`complainant_id`),
  KEY `ix_user_disputes_respondent` (`respondent_id`),
  KEY `ix_user_disputes_ward` (`ward_id`),
  KEY `ix_user_disputes_state` (`state_id`),
  CONSTRAINT `fk_ud_complainant` FOREIGN KEY (`complainant_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ud_respondent` FOREIGN KEY (`respondent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ud_ward` FOREIGN KEY (`ward_id`) REFERENCES `wards` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ud_community_unit` FOREIGN KEY (`community_unit_id`) REFERENCES `community_units` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ud_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dispute_escalations` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dispute_id`     BIGINT UNSIGNED NOT NULL,
  `from_level`     VARCHAR(20) NOT NULL,
  `to_level`       VARCHAR(20) NOT NULL,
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

CREATE TABLE IF NOT EXISTS `sanctions` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `applied_by`      BIGINT UNSIGNED NOT NULL,
  `dispute_id`      BIGINT UNSIGNED NULL,
  `type`            VARCHAR(32) NOT NULL,
  `reason`          VARCHAR(500) NOT NULL DEFAULT '',
  `scope_type`      VARCHAR(20) NOT NULL DEFAULT 'system',
  `scope_id`        BIGINT UNSIGNED NULL,
  `expires_at`      DATETIME NULL,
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

CREATE TABLE IF NOT EXISTS `group_memberships` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id`     BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role`         VARCHAR(20) NOT NULL DEFAULT 'member',
  `status`       VARCHAR(20) NOT NULL DEFAULT 'active',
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

CREATE TABLE IF NOT EXISTS `subgroup_memberships` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subgroup_id` BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `role`        VARCHAR(20) NOT NULL DEFAULT 'member',
  `status`      VARCHAR(20) NOT NULL DEFAULT 'active',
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

-- ---------------------------------------------------------------------
-- Migration 006 - Community Statuses
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `community_statuses` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `publisher_type`  VARCHAR(20) NOT NULL,
  `publisher_id`    BIGINT UNSIGNED NOT NULL,
  `title`           VARCHAR(160) NOT NULL,
  `body`            TEXT NULL,
  `media_id`        BIGINT UNSIGNED NULL,
  `jurisdiction_level` VARCHAR(20) NOT NULL,
  `jurisdiction_id` BIGINT UNSIGNED NOT NULL,
  `expires_at`      DATETIME NULL,
  `is_pinned`       TINYINT(1) NOT NULL DEFAULT 0,
  `is_active`       TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`      BIGINT UNSIGNED NOT NULL,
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

CREATE TABLE IF NOT EXISTS `organizations` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`             VARCHAR(160) NOT NULL,
  `slug`             VARCHAR(160) NOT NULL,
  `description`      TEXT NULL,
  `avatar_path`      VARCHAR(255) NULL,
  `registration_no`  VARCHAR(80) NULL,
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

CREATE TABLE IF NOT EXISTS `organization_members` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organization_id` BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `role`            VARCHAR(32) NOT NULL DEFAULT 'member',
  `joined_at`       DATETIME NOT NULL,
  `left_at`         DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_organization_members` (`organization_id`, `user_id`),
  KEY `ix_organization_members_user` (`user_id`),
  KEY `ix_organization_members_org` (`organization_id`),
  CONSTRAINT `fk_om_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_om_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Migration 007 - WhatsApp Chat Enhancements
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_presence` (
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `status`               VARCHAR(20)  NOT NULL DEFAULT 'offline',
  `last_seen_at`         DATETIME NULL,
  `last_seen_visibility` VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `is_typing_in`         BIGINT UNSIGNED NULL,
  `typing_expires_at`    DATETIME NULL,
  `is_recording_voice`   TINYINT(1)   NOT NULL DEFAULT 0,
  `voice_recording_expires_at` DATETIME NULL,
  `updated_at`           DATETIME NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `ix_user_presence_status` (`status`),
  KEY `ix_user_presence_updated` (`updated_at`),
  CONSTRAINT `fk_presence_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_privacy_settings` (
  `user_id`                BIGINT UNSIGNED NOT NULL,
  `last_seen_visibility`   VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `profile_photo_visibility` VARCHAR(20) NOT NULL DEFAULT 'everyone',
  `status_visibility`      VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `about_visibility`       VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `group_add_permission`   VARCHAR(20)  NOT NULL DEFAULT 'contacts',
  `read_receipts_enabled`  TINYINT(1)   NOT NULL DEFAULT 1,
  `status_read_receipts_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `who_can_message_me`     VARCHAR(20)  NOT NULL DEFAULT 'everyone',
  `updated_at`             DATETIME NOT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_privacy_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `calls` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id`  BIGINT UNSIGNED NULL,
  `caller_id`        BIGINT UNSIGNED NOT NULL,
  `callee_id`        BIGINT UNSIGNED NULL,
  `type`             VARCHAR(16) NOT NULL DEFAULT 'voice',
  `status`           VARCHAR(24) NOT NULL DEFAULT 'initiated',
  `started_at`       DATETIME NULL,
  `answered_at`      DATETIME NULL,
  `ended_at`         DATETIME NULL,
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `end_reason`       VARCHAR(40) NULL,
  `webrtc_room_id`   VARCHAR(120) NULL,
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

CREATE TABLE IF NOT EXISTS `call_participants` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `call_id`      BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `joined_at`    DATETIME NULL,
  `left_at`      DATETIME NULL,
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_muted`     TINYINT(1) NOT NULL DEFAULT 0,
  `is_video_on`  TINYINT(1) NOT NULL DEFAULT 1,
  `device`       VARCHAR(40) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_call_participants` (`call_id`, `user_id`),
  KEY `ix_call_participants_call` (`call_id`),
  KEY `ix_call_participants_user` (`user_id`),
  CONSTRAINT `fk_cp_call` FOREIGN KEY (`call_id`) REFERENCES `calls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_reports` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reporter_id`      BIGINT UNSIGNED NOT NULL,
  `message_id`       BIGINT UNSIGNED NULL,
  `conversation_id`  BIGINT UNSIGNED NULL,
  `media_id`         BIGINT UNSIGNED NULL,
  `category_id`      BIGINT UNSIGNED NOT NULL,
  `note`             VARCHAR(1000) NULL,
  `evidence`         TEXT NULL,
  `priority`         INT UNSIGNED NOT NULL DEFAULT 50,
  `status`           VARCHAR(20) NOT NULL DEFAULT 'open',
  `jurisdiction_level` VARCHAR(20) NULL,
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

-- ---------------------------------------------------------------------
-- Migration 008 - Emergency SOS Network
-- ---------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `emergency_event_types` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type_key`    VARCHAR(40) NOT NULL,
  `label`       VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) NULL,
  `priority`    INT UNSIGNED NOT NULL DEFAULT 50,
  `is_active`   TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order`  INT UNSIGNED NOT NULL DEFAULT 100,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_event_types_key` (`type_key`),
  KEY `ix_emergency_event_types_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_events` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `event_type_id`   BIGINT UNSIGNED NULL,
  `event_type`      VARCHAR(40) NOT NULL,
  `title`           VARCHAR(160) NOT NULL,
  `description`     TEXT NULL,
  `status`          VARCHAR(24) NOT NULL DEFAULT 'active',
  `latitude`        DECIMAL(10, 8) NULL,
  `longitude`       DECIMAL(11, 8) NULL,
  `accuracy_meters` INT UNSIGNED NULL,
  `address`         VARCHAR(500) NULL,
  `approximate_location` VARCHAR(255) NULL,
  `ward_id`         BIGINT UNSIGNED NULL,
  `lga_id`          BIGINT UNSIGNED NULL,
  `state_id`        BIGINT UNSIGNED NULL,
  `audio_stream_id` BIGINT UNSIGNED NULL,
  `voice_streaming` TINYINT(1) NOT NULL DEFAULT 0,
  `voice_started_at` DATETIME NULL,
  `voice_stopped_at` DATETIME NULL,
  `details_added_at` DATETIME NULL,
  `details_source` VARCHAR(24) NULL,
  `escalation_level` INT UNSIGNED NOT NULL DEFAULT 0,
  `acknowledged_by` BIGINT UNSIGNED NULL,
  `acknowledged_at` DATETIME NULL,
  `acknowledge_method` VARCHAR(32) NULL,
  `resolved_at`     DATETIME NULL,
  `cancelled_at`    DATETIME NULL,
  `cancelled_by`    BIGINT UNSIGNED NULL,
  `alert_mode`      VARCHAR(24) NOT NULL DEFAULT 'audio_text',
  `is_test`         TINYINT(1) NOT NULL DEFAULT 0,
  `test_label`      VARCHAR(80) NULL,
  `recipients_audience` VARCHAR(255) NULL,
  `conversation_id` BIGINT UNSIGNED NULL,
  `outcome_note`    VARCHAR(1000) NULL,
  `follow_up_sent_at` DATETIME NULL,
  `reported_false_alarm_at` DATETIME NULL,
  `resolved_by`     BIGINT UNSIGNED NULL,
  `expires_at`      DATETIME NULL,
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
  CONSTRAINT `fk_ee_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ee_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_contacts` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `contact_user_id` BIGINT UNSIGNED NULL,
  `name`          VARCHAR(120) NOT NULL,
  `phone`         VARCHAR(32) NULL,
  `email`         VARCHAR(190) NULL,
  `category`      VARCHAR(32) NOT NULL DEFAULT 'family',
  `priority`      INT UNSIGNED NOT NULL DEFAULT 100,
  `is_active`     TINYINT(1) NOT NULL DEFAULT 1,
  `notify_push`   TINYINT(1) NOT NULL DEFAULT 1,
  `notify_in_app` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_contacts_user` (`user_id`),
  KEY `ix_emergency_contacts_category` (`category`),
  KEY `ix_emergency_contacts_priority` (`priority`),
  CONSTRAINT `fk_ec_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ec_contact_user` FOREIGN KEY (`contact_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_acknowledgements` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`        BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `ack_type`        VARCHAR(32) NOT NULL,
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

CREATE TABLE IF NOT EXISTS `emergency_responders` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NOT NULL,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `volunteer_type`    VARCHAR(40) NOT NULL,
  `status`            VARCHAR(24) NOT NULL DEFAULT 'invited',
  `distance_meters`   INT UNSIGNED NULL,
  `direction`         VARCHAR(16) NULL,
  `accepted_at`       DATETIME NULL,
  `arrived_at`        DATETIME NULL,
  `stood_down_at`     DATETIME NULL,
  `eta_minutes`       INT UNSIGNED NULL,
  `shared_location`   TINYINT(1) NOT NULL DEFAULT 0,
  `cannot_help_note`  VARCHAR(500) NULL,
  `notified_at`       DATETIME NULL,
  `en_route_at`       DATETIME NULL,
  `on_scene_at`       DATETIME NULL,
  `latitude`          DOUBLE NULL,
  `longitude`         DOUBLE NULL,
  `accuracy_meters`   INT UNSIGNED NULL,
  `location_updated_at` DATETIME NULL,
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

CREATE TABLE IF NOT EXISTS `emergency_location_history` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`        BIGINT UNSIGNED NOT NULL,
  `latitude`        DECIMAL(10, 8) NOT NULL,
  `longitude`       DECIMAL(11, 8) NOT NULL,
  `accuracy_meters` INT UNSIGNED NULL,
  `altitude`        DECIMAL(10, 2) NULL,
  `speed_ms`        DECIMAL(6, 2) NULL,
  `heading`         DECIMAL(6, 2) NULL,
  `recorded_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_location_history_event` (`event_id`, `recorded_at`),
  CONSTRAINT `fk_elh_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_audio_streams` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`         BIGINT UNSIGNED NOT NULL,
  `media_id`         BIGINT UNSIGNED NULL,
  `sequence`         INT UNSIGNED NOT NULL DEFAULT 0,
  `is_latest`        TINYINT(1) NOT NULL DEFAULT 1,
  `stream_url`       VARCHAR(500) NULL,
  `mime_type`        VARCHAR(40) NOT NULL DEFAULT 'audio/webm',
  `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
  `started_at`       DATETIME NOT NULL,
  `ended_at`         DATETIME NULL,
  `created_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_audio_streams_event` (`event_id`),
  KEY `ix_emergency_audio_streams_active` (`is_active`),
  CONSTRAINT `fk_eas_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_evidence` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`    BIGINT UNSIGNED NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `media_id`    BIGINT UNSIGNED NULL,
  `type`        VARCHAR(24) NOT NULL,
  `caption`     VARCHAR(255) NULL,
  `uploaded_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_evidence_event` (`event_id`),
  KEY `ix_emergency_evidence_user` (`user_id`),
  CONSTRAINT `fk_ev_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_escalations` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`         BIGINT UNSIGNED NOT NULL,
  `escalation_level` INT UNSIGNED NOT NULL,
  `triggered_at`     DATETIME NOT NULL,
  `trigger_reason`   VARCHAR(100) NULL,
  `actions_taken`    TEXT NULL,
  `notified_user_ids` TEXT NULL,
  `created_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_escalations_event` (`event_id`),
  KEY `ix_emergency_escalations_level` (`escalation_level`),
  CONSTRAINT `fk_ese_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_volunteers` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`            BIGINT UNSIGNED NOT NULL,
  `volunteer_type`     VARCHAR(40) NOT NULL,
  `certification`      VARCHAR(160) NULL,
  `is_verified`        TINYINT(1) NOT NULL DEFAULT 0,
  `verified_by`        BIGINT UNSIGNED NULL,
  `verified_at`        DATETIME NULL,
  `is_active`          TINYINT(1) NOT NULL DEFAULT 1,
  `max_radius_km`      INT UNSIGNED NOT NULL DEFAULT 5,
  `reputation_score`   DECIMAL(3, 2) NOT NULL DEFAULT 5.00,
  `total_responses`    INT UNSIGNED NOT NULL DEFAULT 0,
  `successful_responses` INT UNSIGNED NOT NULL DEFAULT 0,
  `latitude`           DOUBLE NULL,
  `longitude`          DOUBLE NULL,
  `accuracy_meters`    INT UNSIGNED NULL,
  `service_area`       VARCHAR(120) NULL,
  `is_on_duty`         TINYINT(1) NOT NULL DEFAULT 1,
  `handled_types`      VARCHAR(255) NULL,
  `availability_updated_at` DATETIME NULL,
  `verified_note`      VARCHAR(500) NULL,
  `created_at`         DATETIME NOT NULL,
  `updated_at`         DATETIME NOT NULL,
  `deleted_at`         DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emergency_volunteers_user` (`user_id`),
  KEY `ix_emergency_volunteers_type` (`volunteer_type`),
  KEY `ix_emergency_volunteers_active` (`is_active`, `is_verified`),
  KEY `ix_emergency_volunteers_reputation` (`reputation_score`),
  KEY `ix_emergency_volunteers_geo` (`latitude`, `longitude`),
  -- MySQL needs the name of a foreign key to be unique in the whole
  -- database, so this one cannot be called fk_ev_user: the evidence of an
  -- emergency already carries that name.
  CONSTRAINT `fk_ev_vol_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ev_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A request for specific items. This is NOT an emergency: it asks for
-- blood, medicine, food or transport and needs a detailed description.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `emergency_requests` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `category`          VARCHAR(40) NOT NULL DEFAULT 'other' COMMENT 'blood | medicine | food | water | shelter | transport | rescue_items | other',
  `title`             VARCHAR(160) NOT NULL,
  `details`           TEXT NOT NULL,
  `urgency`           VARCHAR(16) NOT NULL DEFAULT 'normal' COMMENT 'low | normal | high',
  `quantity_summary`  VARCHAR(255) NULL,
  `latitude`          DECIMAL(10, 8) NULL,
  `longitude`         DECIMAL(11, 8) NULL,
  `address`           VARCHAR(500) NULL,
  `contact_phone`     VARCHAR(32) NULL,
  `needed_by`         DATETIME NULL,
  `status`            VARCHAR(24) NOT NULL DEFAULT 'open' COMMENT 'open | accepted | fulfilled | declined | cancelled',
  `event_id`          BIGINT UNSIGNED NULL COMMENT 'the SOS this request was attached to',
  `responded_by`      BIGINT UNSIGNED NULL,
  `responded_at`      DATETIME NULL,
  `response_note`     VARCHAR(500) NULL,
  `notified_contacts` TINYINT(1) NOT NULL DEFAULT 0,
  `visibility`        VARCHAR(16) NOT NULL DEFAULT 'private',
  `audience`          VARCHAR(24) NOT NULL DEFAULT 'contacts',
  `is_anonymous`      TINYINT(1) NOT NULL DEFAULT 0,
  `media_id`          BIGINT UNSIGNED NULL,
  `is_approved`       TINYINT(1) NOT NULL DEFAULT 1,
  `fulfilled_at`      DATETIME NULL,
  `thank_you`         VARCHAR(1000) NULL,
  `contributed_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`        DATETIME NOT NULL,
  `updated_at`        DATETIME NOT NULL,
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
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NULL,
  `request_id`        BIGINT UNSIGNED NULL,
  `escalation_level`  INT UNSIGNED NOT NULL DEFAULT 0,
  `layer`             VARCHAR(32) NOT NULL DEFAULT 'contacts' COMMENT 'contacts | friends | community | lga | state | ward | volunteers',
  `channel`           VARCHAR(24) NOT NULL DEFAULT 'in_app' COMMENT 'push | in_app | email | sms | none',
  `recipient_user_id` BIGINT UNSIGNED NULL,
  `recipient_label`   VARCHAR(160) NOT NULL DEFAULT '',
  `recipient_phone`   VARCHAR(32) NULL,
  `status`            VARCHAR(24) NOT NULL DEFAULT 'sent' COMMENT 'sent | failed | skipped',
  `detail`            VARCHAR(255) NULL,
  `payload`           TEXT NULL,
  `created_at`        DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_emergency_deliveries_event` (`event_id`),
  KEY `ix_emergency_deliveries_request` (`request_id`),
  KEY `ix_emergency_deliveries_level` (`escalation_level`),
  CONSTRAINT `fk_ed_event` FOREIGN KEY (`event_id`) REFERENCES `emergency_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ed_request` FOREIGN KEY (`request_id`) REFERENCES `emergency_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- The directory of the working numbers of the area: the ambulances, the
-- hospitals, the police divisions and the fire stations that answer.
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
-- The reports that keep the directory honest.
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
-- The brake an administrator can put on one member.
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

-- ---------------------------------------------------------------------
-- The browser push subscriptions.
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

-- =====================================================================
--  Business profiles, advertising and community governance
-- =====================================================================

-- ---------------------------------------------------------------------
-- A business profile: the shop-front a user owns. It is NOT the
-- platform profile (identity, avatar, followers); it is a commercial
-- object with a catalogue, a portfolio and a working set of records.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_profiles` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_user_id`      BIGINT UNSIGNED NOT NULL,
  `slug`               VARCHAR(120) NOT NULL,
  `name`               VARCHAR(160) NOT NULL,
  `tagline`            VARCHAR(200) NULL,
  `description`        TEXT NULL,
  `category`           VARCHAR(60)  NOT NULL DEFAULT 'general',
  `logo_media_id`      BIGINT UNSIGNED NULL,
  `cover_media_id`     BIGINT UNSIGNED NULL,
  `address`            VARCHAR(500) NULL,
  `city`               VARCHAR(120) NULL,
  `state_id`           BIGINT UNSIGNED NULL,
  `lga_id`             BIGINT UNSIGNED NULL,
  `latitude`           DECIMAL(10, 8) NULL,
  `longitude`          DECIMAL(11, 8) NULL,
  `phone`              VARCHAR(32)  NULL,
  `whatsapp`           VARCHAR(32)  NULL,
  `email`              VARCHAR(190) NULL,
  `website`            VARCHAR(255) NULL,
  `tax_id`             VARCHAR(40)  NULL COMMENT 'NRS Tax ID (13 digits since 2026-01-01)',
  `registration_number` VARCHAR(80) NULL COMMENT 'CAC registration number',
  `opening_hours`      VARCHAR(500) NULL,
  `skills`             TEXT NULL COMMENT 'comma separated list of skills',
  `status`             VARCHAR(24)  NOT NULL DEFAULT 'draft' COMMENT 'draft | pending_review | active | suspended',
  `review_note`        VARCHAR(500) NULL,
  `reviewed_by`        BIGINT UNSIGNED NULL,
  `reviewed_at`        DATETIME NULL,
  `is_primary`         TINYINT(1)   NOT NULL DEFAULT 0,
  `view_count`         INT UNSIGNED  NOT NULL DEFAULT 0,
  `created_at`         DATETIME NOT NULL,
  `updated_at`         DATETIME NOT NULL,
  `deleted_at`         DATETIME NULL COMMENT 'a closed profile keeps its documents and its numbers',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_business_profiles_slug` (`slug`),
  KEY `ix_business_profiles_owner` (`owner_user_id`, `status`),
  KEY `ix_business_profiles_status` (`status`),
  KEY `ix_business_profiles_category` (`category`),
  CONSTRAINT `fk_bp_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bp_logo`  FOREIGN KEY (`logo_media_id`)  REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bp_cover` FOREIGN KEY (`cover_media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bp_state` FOREIGN KEY (`state_id`) REFERENCES `states` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bp_lga`   FOREIGN KEY (`lga_id`)   REFERENCES `lgas` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Slots. The first profile is free; every extra one needs BOTH an
-- administrator grant and a wallet payment, which is why this table
-- records the source of the slot separately from its payment.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_entitlements` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `slot_index`        INT UNSIGNED  NOT NULL DEFAULT 1,
  `source`            VARCHAR(24)  NOT NULL DEFAULT 'granted' COMMENT 'free | granted | purchased',
  `status`            VARCHAR(24)  NOT NULL DEFAULT 'available' COMMENT 'available | used | revoked',
  `price_units`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `granted_by`        BIGINT UNSIGNED NULL,
  `granted_at`        DATETIME NULL,
  `paid_txn_id`       VARCHAR(64)  NULL,
  `used_by_profile_id` BIGINT UNSIGNED NULL,
  `used_at`           DATETIME NULL,
  `revoked_by`        BIGINT UNSIGNED NULL,
  `revoked_at`        DATETIME NULL,
  `note`              VARCHAR(255) NULL,
  `created_at`        DATETIME NOT NULL,
  `updated_at`        DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_business_entitlements_slot` (`user_id`, `slot_index`),
  KEY `ix_business_entitlements_status` (`status`),
  CONSTRAINT `fk_be_user`    FOREIGN KEY (`user_id`)    REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_be_granted` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_be_revoked` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_be_profile` FOREIGN KEY (`used_by_profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The catalogue: goods and services the business sells.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_products` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`    BIGINT UNSIGNED NOT NULL,
  `name`          VARCHAR(160) NOT NULL,
  `description`   TEXT NULL,
  `price_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'price in coin units; 0 = ask for a price',
  `currency`      VARCHAR(8)   NOT NULL DEFAULT 'NGN',
  `image_media_id` BIGINT UNSIGNED NULL,
  `sku`           VARCHAR(64)  NULL,
  `category`      VARCHAR(60)  NULL,
  `stock`         INT NULL,
  `is_service`    TINYINT(1)   NOT NULL DEFAULT 0,
  `sort_order`    INT UNSIGNED  NOT NULL DEFAULT 0,
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active | hidden',
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_products_profile` (`profile_id`, `sort_order`),
  KEY `ix_business_products_status` (`status`),
  CONSTRAINT `fk_bp_prod_profile` FOREIGN KEY (`profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bp_prod_image`   FOREIGN KEY (`image_media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The portfolio: completed work the business shows off.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_portfolio_items` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`    BIGINT UNSIGNED NOT NULL,
  `title`         VARCHAR(160) NOT NULL,
  `description`   TEXT NULL,
  `media_id`      BIGINT UNSIGNED NULL,
  `client_name`   VARCHAR(160) NULL,
  `completed_at`  DATE NULL,
  `tags`          VARCHAR(255) NULL,
  `sort_order`    INT UNSIGNED  NOT NULL DEFAULT 0,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_bpi_profile` (`profile_id`, `sort_order`),
  CONSTRAINT `fk_bpi_profile` FOREIGN KEY (`profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bpi_media`   FOREIGN KEY (`media_id`)    REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Customers of the business.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_customers` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id` BIGINT UNSIGNED NOT NULL,
  `name`       VARCHAR(160) NOT NULL,
  `phone`      VARCHAR(32)  NULL,
  `email`      VARCHAR(190) NULL,
  `address`    VARCHAR(500) NULL,
  `city`       VARCHAR(120) NULL,
  `tax_id`     VARCHAR(40)  NULL,
  `notes`      VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_customers_profile` (`profile_id`, `name`),
  CONSTRAINT `fk_bc_profile` FOREIGN KEY (`profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Staff of the business.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_staff` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id` BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NULL,
  `name`       VARCHAR(160) NOT NULL,
  `role`       VARCHAR(120) NULL,
  `phone`      VARCHAR(32)  NULL,
  `email`      VARCHAR(190) NULL,
  `status`     VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active | inactive',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_staff_profile` (`profile_id`, `status`),
  CONSTRAINT `fk_bs_profile` FOREIGN KEY (`profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bs_user`    FOREIGN KEY (`user_id`)    REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Documents: an invoice, a receipt or a quote. The number is allocated
-- sequentially per profile because Nigerian tax law requires sequential
-- invoice numbering; the sequence column is what guarantees it.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_documents` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`     BIGINT UNSIGNED NOT NULL,
  `kind`           VARCHAR(16)  NOT NULL DEFAULT 'invoice' COMMENT 'invoice | receipt | quote',
  `number`         VARCHAR(64)  NOT NULL,
  `sequence`       INT UNSIGNED  NOT NULL DEFAULT 1,
  `customer_id`    BIGINT UNSIGNED NULL,
  `status`         VARCHAR(24)  NOT NULL DEFAULT 'draft' COMMENT 'draft | issued | paid | overdue | cancelled',
  `issue_date`     DATE NOT NULL,
  `due_date`       DATE NULL,
  `currency`       VARCHAR(8)   NOT NULL DEFAULT 'NGN',
  `subtotal_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `discount_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `tax_units`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `total_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `tax_label`      VARCHAR(16)  NOT NULL DEFAULT 'VAT',
  `tax_percent`    DECIMAL(6, 2) NOT NULL DEFAULT 0.00,
  `is_taxable`     TINYINT(1)   NOT NULL DEFAULT 0,
  `payment_method` VARCHAR(32)  NULL,
  `notes`          VARCHAR(500) NULL,
  `created_by`     BIGINT UNSIGNED NULL,
  `paid_at`        DATETIME NULL,
  `created_at`     DATETIME NOT NULL,
  `updated_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_business_documents_number` (`profile_id`, `number`),
  UNIQUE KEY `uq_business_documents_sequence` (`profile_id`, `kind`, `sequence`),
  KEY `ix_business_documents_profile` (`profile_id`, `status`),
  KEY `ix_business_documents_customer` (`customer_id`),
  CONSTRAINT `fk_bd_profile`  FOREIGN KEY (`profile_id`)  REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bd_customer` FOREIGN KEY (`customer_id`) REFERENCES `business_customers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bd_creator`  FOREIGN KEY (`created_by`)  REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The lines of a document.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_document_items` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`      BIGINT UNSIGNED NOT NULL,
  `description`      VARCHAR(255) NOT NULL,
  `quantity`         DECIMAL(12, 2) NOT NULL DEFAULT 1.00,
  `unit_price_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `line_total_units` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sort_order`       INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_bdi_document` (`document_id`, `sort_order`),
  CONSTRAINT `fk_bdi_document` FOREIGN KEY (`document_id`) REFERENCES `business_documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A project the business runs, with its workflow.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_projects` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`  BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `title`       VARCHAR(160) NOT NULL,
  `description` TEXT NULL,
  `status`      VARCHAR(24) NOT NULL DEFAULT 'planning' COMMENT 'planning | active | on_hold | completed | cancelled',
  `progress`    TINYINT(1)  NOT NULL DEFAULT 0,
  `start_date`  DATE NULL,
  `due_date`    DATE NULL,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_projects_profile` (`profile_id`, `status`),
  CONSTRAINT `fk_bpr_profile`  FOREIGN KEY (`profile_id`)  REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bpr_customer` FOREIGN KEY (`customer_id`) REFERENCES `business_customers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A task of a project.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_tasks` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`       BIGINT UNSIGNED NOT NULL,
  `assignee_staff_id` BIGINT UNSIGNED NULL,
  `title`            VARCHAR(200) NOT NULL,
  `status`           VARCHAR(16) NOT NULL DEFAULT 'todo' COMMENT 'todo | doing | done',
  `due_date`         DATE NULL,
  `sort_order`       INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`       DATETIME NOT NULL,
  `updated_at`       DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_tasks_project` (`project_id`, `sort_order`),
  CONSTRAINT `fk_bt_project` FOREIGN KEY (`project_id`) REFERENCES `business_projects` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bt_staff`   FOREIGN KEY (`assignee_staff_id`) REFERENCES `business_staff` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- An appointment on the business schedule.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_appointments` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`  BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `staff_id`    BIGINT UNSIGNED NULL,
  `title`       VARCHAR(160) NOT NULL,
  `starts_at`   DATETIME NOT NULL,
  `ends_at`     DATETIME NOT NULL,
  `status`      VARCHAR(16) NOT NULL DEFAULT 'scheduled' COMMENT 'scheduled | confirmed | done | cancelled',
  `notes`       VARCHAR(500) NULL,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_business_appointments_profile` (`profile_id`, `starts_at`),
  CONSTRAINT `fk_ba_profile`  FOREIGN KEY (`profile_id`)  REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ba_customer` FOREIGN KEY (`customer_id`) REFERENCES `business_customers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ba_staff`    FOREIGN KEY (`staff_id`)    REFERENCES `business_staff` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Who looked at a business profile, so the owner can see the reach.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_profile_views` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`     BIGINT UNSIGNED NOT NULL,
  `viewer_user_id` BIGINT UNSIGNED NULL,
  `source`         VARCHAR(16) NOT NULL DEFAULT 'app' COMMENT 'app | web | share',
  `created_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_bpv_profile` (`profile_id`, `created_at`),
  KEY `ix_bpv_viewer` (`viewer_user_id`),
  CONSTRAINT `fk_bpv_profile` FOREIGN KEY (`profile_id`) REFERENCES `business_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bpv_viewer`  FOREIGN KEY (`viewer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
--  Advertising
-- =====================================================================

-- ---------------------------------------------------------------------
-- A placement: a slot on a surface together with its rate card. The
-- administrator owns the placement; a buyer buys against it.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_placements` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`                 VARCHAR(64)  NOT NULL,
  `name`                VARCHAR(120) NOT NULL,
  `description`         VARCHAR(255) NULL,
  `surface`             VARCHAR(40)  NOT NULL DEFAULT 'feed' COMMENT 'feed | chats | groups | profile | business_page',
  `position`            VARCHAR(40)  NOT NULL DEFAULT 'inline' COMMENT 'inline | top | bottom',
  `is_active`           TINYINT(1)   NOT NULL DEFAULT 0,
  `cpm_units`           BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'price per 1000 impressions',
  `cpp_units`           BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'price per unique person reached',
  `flat_units`          BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'price for a fixed placement',
  `allow_cpm`           TINYINT(1)   NOT NULL DEFAULT 1,
  `allow_cpp`           TINYINT(1)   NOT NULL DEFAULT 1,
  `allow_flat`          TINYINT(1)   NOT NULL DEFAULT 0,
  `max_active_campaigns` INT UNSIGNED NOT NULL DEFAULT 1,
  `daily_impression_cap` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = no cap',
  `created_at`          DATETIME NOT NULL,
  `updated_at`          DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ad_placements_key` (`key`),
  KEY `ix_ad_placements_active` (`is_active`, `surface`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A campaign: one buyer's intent to fill a placement. `source` is
-- `user` when a verified user paid for it and `admin` when the
-- platform placed it directly.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_campaigns` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `placement_id`      BIGINT UNSIGNED NOT NULL,
  `advertiser_user_id` BIGINT UNSIGNED NULL,
  `source`            VARCHAR(16)  NOT NULL DEFAULT 'user' COMMENT 'user | admin',
  `title`             VARCHAR(160) NOT NULL,
  `body`              VARCHAR(500) NULL,
  `image_media_id`    BIGINT UNSIGNED NULL,
  `target_url`        VARCHAR(500) NULL,
  `pricing_model`     VARCHAR(16)  NOT NULL DEFAULT 'cpm' COMMENT 'cpm | cpp | flat',
  `rate_units`        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `budget_units`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `spent_units`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `reserved_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'held in escrow, not yet recognised',
  `impressions`       INT UNSIGNED  NOT NULL DEFAULT 0,
  `reach`             INT UNSIGNED  NOT NULL DEFAULT 0,
  `clicks`            INT UNSIGNED  NOT NULL DEFAULT 0,
  `status`            VARCHAR(24)  NOT NULL DEFAULT 'draft' COMMENT 'draft | pending_review | approved | rejected | live | paused | ended',
  `starts_at`         DATETIME NULL,
  `ends_at`           DATETIME NULL,
  `review_note`       VARCHAR(500) NULL,
  `reviewed_by`       BIGINT UNSIGNED NULL,
  `reviewed_at`       DATETIME NULL,
  `escrow_txn_id`     VARCHAR(64)  NULL,
  `settlement_txn_id` VARCHAR(64)  NULL,
  `created_at`        DATETIME NOT NULL,
  `updated_at`        DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ad_campaigns_placement` (`placement_id`, `status`),
  KEY `ix_ad_campaigns_advertiser` (`advertiser_user_id`, `status`),
  KEY `ix_ad_campaigns_status` (`status`),
  CONSTRAINT `fk_adc_placement` FOREIGN KEY (`placement_id`) REFERENCES `ad_placements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adc_advertiser` FOREIGN KEY (`advertiser_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adc_image`     FOREIGN KEY (`image_media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adc_reviewer`  FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- One row per rendered ad.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_impressions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_id`  BIGINT UNSIGNED NOT NULL,
  `placement_id` BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NULL,
  `cost_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `is_viewable`  TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ad_impressions_campaign` (`campaign_id`, `created_at`),
  KEY `ix_ad_impressions_placement` (`placement_id`, `created_at`),
  CONSTRAINT `fk_adi_campaign`  FOREIGN KEY (`campaign_id`)  REFERENCES `ad_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adi_placement` FOREIGN KEY (`placement_id`) REFERENCES `ad_placements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adi_user`      FOREIGN KEY (`user_id`)      REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- One row per person who saw a campaign. The unique key is what makes
-- reach countable and what enforces a per-person frequency cap.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_reach` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_id`  BIGINT UNSIGNED NOT NULL,
  `placement_id` BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `cost_units`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ad_reach_campaign_user` (`campaign_id`, `user_id`),
  KEY `ix_ad_reach_placement` (`placement_id`),
  CONSTRAINT `fk_adr_campaign`  FOREIGN KEY (`campaign_id`)  REFERENCES `ad_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adr_placement` FOREIGN KEY (`placement_id`) REFERENCES `ad_placements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adr_user`      FOREIGN KEY (`user_id`)      REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Clicks on an ad.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_clicks` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_id`  BIGINT UNSIGNED NOT NULL,
  `placement_id` BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NULL,
  `created_at`   DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ad_clicks_campaign` (`campaign_id`, `created_at`),
  CONSTRAINT `fk_adclk_campaign`  FOREIGN KEY (`campaign_id`)  REFERENCES `ad_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adclk_placement` FOREIGN KEY (`placement_id`) REFERENCES `ad_placements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adclk_user`      FOREIGN KEY (`user_id`)      REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- An external ad network (Google AdSense, Google Ads, or any other).
-- The snippet is trusted code: only a super administrator may add one.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_networks` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`           VARCHAR(64)  NOT NULL,
  `name`          VARCHAR(120) NOT NULL,
  `provider`      VARCHAR(40)  NOT NULL DEFAULT 'custom' COMMENT 'google_adsense | google_ads | custom',
  `publisher_id`  VARCHAR(120) NULL,
  `snippet`       MEDIUMTEXT   NULL COMMENT 'trusted code, super administrator only',
  `is_trusted`    TINYINT(1)   NOT NULL DEFAULT 0,
  `page_scope`    VARCHAR(255) NULL COMMENT 'comma separated public page keys',
  `transport`     VARCHAR(32)  NOT NULL DEFAULT 'none' COMMENT 'ga4 | webhook | none',
  `measurement_id` VARCHAR(64) NULL,
  `api_secret`    VARCHAR(190) NULL,
  `webhook_url`   VARCHAR(500) NULL,
  `webhook_secret` VARCHAR(190) NULL,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 0,
  `created_by`    BIGINT UNSIGNED NULL,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ad_networks_key` (`key`),
  KEY `ix_ad_networks_active` (`is_active`),
  CONSTRAINT `fk_adn_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Conversions: an action that we hand back to the ad network. The
-- click identifiers are kept so the conversion can be attributed.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ad_conversions` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `network_id`     BIGINT UNSIGNED NULL,
  `campaign_id`    BIGINT UNSIGNED NULL,
  `user_id`        BIGINT UNSIGNED NULL,
  `event_name`     VARCHAR(40)  NOT NULL,
  `value_units`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `currency`       VARCHAR(8)   NOT NULL DEFAULT 'COIN',
  `transaction_id` VARCHAR(80)  NULL,
  `gclid`          VARCHAR(120) NULL,
  `gbraid`         VARCHAR(120) NULL,
  `wbraid`         VARCHAR(120) NULL,
  `transport`      VARCHAR(32)  NOT NULL DEFAULT 'none',
  `status`         VARCHAR(24)  NOT NULL DEFAULT 'recorded' COMMENT 'recorded | sent | failed | skipped',
  `detail`         VARCHAR(255) NULL,
  `created_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ad_conversions_network` (`network_id`, `created_at`),
  KEY `ix_ad_conversions_status` (`status`),
  KEY `ix_ad_conversions_transaction` (`transaction_id`),
  CONSTRAINT `fk_adc_network`  FOREIGN KEY (`network_id`)  REFERENCES `ad_networks` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adc_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `ad_campaigns` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adc_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
--  Community governance
-- =====================================================================

-- ---------------------------------------------------------------------
-- An election for community leaders at state, LGA or ward level. It is
-- an internal community process and has no statutory status.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `governance_elections` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`               VARCHAR(160) NOT NULL,
  `description`         TEXT NULL,
  `scope_type`          VARCHAR(16)  NOT NULL DEFAULT 'ward' COMMENT 'state | lga | ward',
  `scope_id`            BIGINT UNSIGNED NULL,
  `scope_name`          VARCHAR(120) NULL,
  `status`              VARCHAR(24)  NOT NULL DEFAULT 'draft' COMMENT 'draft | nomination_open | voting_open | closed | published',
  `ballot_secrecy`      VARCHAR(16)  NOT NULL DEFAULT 'secret' COMMENT 'secret | transparent',
  `require_verified`    TINYINT(1)   NOT NULL DEFAULT 1,
  `nomination_opens_at` DATETIME NULL,
  `nomination_closes_at` DATETIME NULL,
  `voting_opens_at`     DATETIME NULL,
  `voting_closes_at`    DATETIME NULL,
  `results_published_at` DATETIME NULL,
  `announcement`        VARCHAR(1000) NULL,
  `created_by`          BIGINT UNSIGNED NULL,
  `created_at`          DATETIME NOT NULL,
  `updated_at`          DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_governance_elections_status` (`status`),
  KEY `ix_governance_elections_scope` (`scope_type`, `scope_id`),
  CONSTRAINT `fk_goe_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A position that is being filled. There are no party primaries here:
-- candidates are individuals.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `governance_positions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `election_id` BIGINT UNSIGNED NOT NULL,
  `title`       VARCHAR(160) NOT NULL,
  `description` VARCHAR(500) NULL,
  `seats`       INT UNSIGNED  NOT NULL DEFAULT 1,
  `sort_order`  INT UNSIGNED  NOT NULL DEFAULT 0,
  `created_at`  DATETIME NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_gov_positions_election` (`election_id`, `sort_order`),
  CONSTRAINT `fk_govp_election` FOREIGN KEY (`election_id`) REFERENCES `governance_elections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A candidate. One person may stand for a position once.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `governance_candidates` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `election_id`   BIGINT UNSIGNED NOT NULL,
  `position_id`   BIGINT UNSIGNED NOT NULL,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `name`          VARCHAR(160) NOT NULL,
  `slogan`        VARCHAR(200) NULL,
  `manifesto`     TEXT NULL,
  `photo_media_id` BIGINT UNSIGNED NULL,
  `status`        VARCHAR(24)  NOT NULL DEFAULT 'nominee' COMMENT 'nominee | withdrawn | disqualified | elected',
  `note`          VARCHAR(255) NULL,
  `votes_count`   INT UNSIGNED  NOT NULL DEFAULT 0,
  `nominated_at`  DATETIME NOT NULL,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gov_candidates_slot` (`election_id`, `position_id`, `user_id`),
  KEY `ix_gov_candidates_election` (`election_id`, `position_id`),
  CONSTRAINT `fk_govc_election` FOREIGN KEY (`election_id`) REFERENCES `governance_elections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govc_position` FOREIGN KEY (`position_id`) REFERENCES `governance_positions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govc_user`     FOREIGN KEY (`user_id`)     REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govc_photo`    FOREIGN KEY (`photo_media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- A ballot. The unique key is what enforces one person one vote per
-- position even when a phone retries the request. The hash chain makes
-- a later edit detectable without revealing the choice.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `governance_votes` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `election_id`    BIGINT UNSIGNED NOT NULL,
  `position_id`    BIGINT UNSIGNED NOT NULL,
  `candidate_id`   BIGINT UNSIGNED NOT NULL,
  `user_id`        BIGINT UNSIGNED NOT NULL,
  `receipt_code`   VARCHAR(40)  NOT NULL,
  `integrity_hash` VARCHAR(64)  NOT NULL,
  `previous_hash`  VARCHAR(64)  NULL,
  `created_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gov_votes_one_per_position` (`election_id`, `position_id`, `user_id`),
  UNIQUE KEY `uq_gov_votes_receipt` (`receipt_code`),
  KEY `ix_gov_votes_election` (`election_id`, `position_id`),
  KEY `ix_gov_votes_candidate` (`candidate_id`),
  KEY `ix_gov_votes_user` (`user_id`),
  CONSTRAINT `fk_govv_election`  FOREIGN KEY (`election_id`)  REFERENCES `governance_elections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govv_position`  FOREIGN KEY (`position_id`)  REFERENCES `governance_positions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govv_candidate` FOREIGN KEY (`candidate_id`) REFERENCES `governance_candidates` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govv_user`      FOREIGN KEY (`user_id`)      REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- The published tally, one row per candidate.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `governance_results` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `election_id`    BIGINT UNSIGNED NOT NULL,
  `position_id`    BIGINT UNSIGNED NOT NULL,
  `candidate_id`   BIGINT UNSIGNED NOT NULL,
  `votes`          INT UNSIGNED  NOT NULL DEFAULT 0,
  `share_percent`  DECIMAL(6, 2) NOT NULL DEFAULT 0.00,
  `is_winner`      TINYINT(1)   NOT NULL DEFAULT 0,
  `computed_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gov_results_candidate` (`election_id`, `position_id`, `candidate_id`),
  KEY `ix_gov_results_position` (`election_id`, `position_id`),
  CONSTRAINT `fk_govr_election`  FOREIGN KEY (`election_id`)  REFERENCES `governance_elections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govr_position`  FOREIGN KEY (`position_id`)  REFERENCES `governance_positions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_govr_candidate` FOREIGN KEY (`candidate_id`) REFERENCES `governance_candidates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
