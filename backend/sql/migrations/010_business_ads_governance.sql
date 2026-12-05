-- =====================================================================
--  Migration 010 - Business profiles, advertising and community governance
--  Adds the shop-front and its records, the advertising engine with its
--  escrow and settlement, and the opt-in community governance module.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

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
