-- Migration 003: Provider-agnostic identity verification
--
-- Replaces the single-provider NIN flow with a provider abstraction layer.
-- Raw NIN / vNIN is never stored; only HMAC-SHA256 fingerprints keyed with the
-- application pepper are kept.
--
-- Adds:
--   identity_registry        - ownership of verified real-world identities
--   verification_audit_logs - full audit trail of verification events
--   provider_configurations - configurable verification providers
--
-- And extends user_verifications with fingerprint columns (the old nin /
-- nin_hash columns are left in place for backward compatibility but are no
-- longer written by the new verification flow).

-- New tables ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `identity_registry` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `identity_fingerprint` CHAR(64)      NOT NULL,
  `owning_user_id`      BIGINT UNSIGNED NOT NULL,
  `verification_id`     BIGINT UNSIGNED NULL,
  `reserved_at`         DATETIME        NOT NULL,
  `released_at`         DATETIME        NULL,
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
  `actor_id`    BIGINT UNSIGNED NULL,
  `action`      VARCHAR(40)  NOT NULL,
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
  `provider_key` VARCHAR(32)   NOT NULL,
  `display_name` VARCHAR(120)  NOT NULL,
  `is_active`    TINYINT(1)    NOT NULL DEFAULT 0,
  `priority`     INT UNSIGNED  NOT NULL DEFAULT 100,
  `config`       TEXT          NULL,
  `created_at`   DATETIME      NOT NULL,
  `updated_at`   DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_provider_configurations_key` (`provider_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extend user_verifications with fingerprint columns --------------------

ALTER TABLE `user_verifications`
  ADD COLUMN `provider`            VARCHAR(32)     NOT NULL DEFAULT 'mock' AFTER `user_id`,
  ADD COLUMN `provider_reference`  VARCHAR(120)    NULL AFTER `provider`,
  ADD COLUMN `identity_fingerprint` CHAR(64)      NULL AFTER `provider_reference`,
  ADD COLUMN `phone_fingerprint`   CHAR(64)      NULL AFTER `identity_fingerprint`,
  ADD COLUMN `email_fingerprint`   CHAR(64)      NULL AFTER `phone_fingerprint`,
  ADD COLUMN `verified_at`         DATETIME        NULL AFTER `submitted_at`,
  ADD COLUMN `rejected_at`         DATETIME        NULL AFTER `verified_at`,
  ADD COLUMN `retry_count`         INT UNSIGNED    NOT NULL DEFAULT 0 AFTER `rejected_at`,
  ADD COLUMN `last_error`          VARCHAR(500)    NULL AFTER `retry_count`;

-- Unique indexes on the new fingerprint columns -------------------------

CREATE UNIQUE INDEX `uq_user_verifications_identity` ON `user_verifications` (`identity_fingerprint`);
CREATE UNIQUE INDEX `uq_user_verifications_phone` ON `user_verifications` (`phone_fingerprint`);
CREATE UNIQUE INDEX `uq_user_verifications_email` ON `user_verifications` (`email_fingerprint`);
