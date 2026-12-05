-- Migration 001: Upgrade contacts table for friend invite flow
ALTER TABLE `contacts`
  ADD COLUMN `invited_by`   BIGINT UNSIGNED NULL,
  ADD COLUMN `message`      VARCHAR(500) NULL,
  ADD COLUMN `responded_at` DATETIME NULL,
  ADD COLUMN `updated_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
-- status values: pending_a_to_b | pending_b_to_a | accepted | declined | blocked
-- Canonical row: lower user_id is always owner_id, higher is contact_id
