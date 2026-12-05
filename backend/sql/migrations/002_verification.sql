-- Migration 002: User verification badge system
ALTER TABLE `users`
  ADD COLUMN `verified`         TINYINT(1)      NOT NULL DEFAULT 0 AFTER `role`,
  ADD COLUMN `badge_colour`     VARCHAR(10)     NULL AFTER `verified`,
  ADD COLUMN `badge_updated_at` DATETIME        NULL AFTER `badge_colour`,
  ADD COLUMN `admin_flagged`    TINYINT(1)      NOT NULL DEFAULT 0 AFTER `badge_updated_at`,
  ADD COLUMN `admin_flagged_at` DATETIME        NULL AFTER `admin_flagged`,
  ADD COLUMN `admin_flagged_by` BIGINT UNSIGNED NULL AFTER `admin_flagged_at`;

CREATE TABLE IF NOT EXISTS `user_verifications` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `nin`          VARCHAR(600)    NOT NULL COMMENT 'AES-256-CBC: iv_hex:ciphertext_base64. Never read by any human.',
  `nin_hash`     CHAR(64)        NOT NULL COMMENT 'SHA-256 HMAC of normalised NIN — uniqueness check only.',
  `status`       VARCHAR(20)     NOT NULL DEFAULT 'pending'   COMMENT 'pending | verified | rejected',
  `submitted_at` DATETIME        NOT NULL,
  `verified_at`  DATETIME        NULL,
  `retry_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
  `last_error`   VARCHAR(500)    NULL,
  `created_at`   DATETIME        NOT NULL,
  `updated_at`   DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_uv_user`     (`user_id`),
  UNIQUE KEY `uq_uv_nin_hash` (`nin_hash`),
  KEY `ix_uv_status`          (`status`, `retry_count`)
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
