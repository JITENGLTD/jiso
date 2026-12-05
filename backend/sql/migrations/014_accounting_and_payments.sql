-- Fourth wave: the accounting tables and the money in Naira.
--
-- 1. ledger_commissions keeps every commission as a row of its own, so the
--    platform can be asked what it earned on a sale.
-- 2. payment_requests holds the bank transfers that a member paid and that
--    an administrator still has to confirm.
-- 3. The money is Nigerian Naira, not dollars.

-- ---------------------------------------------------------------------
-- The commission of a sale
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- The bank transfers that wait for a confirmation
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- The money is Naira
-- ---------------------------------------------------------------------
UPDATE `coin_packages` SET `currency` = 'NGN' WHERE `currency` IS NULL OR `currency` = 'USD';

-- The packages that were priced in dollars are priced in naira now: the
-- same packages, the price that fits the market.
UPDATE `coin_packages` SET `price_minor` = 50000   WHERE `name` = 'Starter' AND `price_minor` = 499;
UPDATE `coin_packages` SET `price_minor` = 150000  WHERE `name` = 'Popular' AND `price_minor` = 1299;
UPDATE `coin_packages` SET `price_minor` = 500000  WHERE `name` = 'Creator' AND `price_minor` = 3999;
UPDATE `coin_packages` SET `price_minor` = 1200000 WHERE `name` = 'Whale'   AND `price_minor` = 9999;
UPDATE `payments` SET `currency` = 'NGN' WHERE `currency` IS NULL OR `currency` = 'USD';
