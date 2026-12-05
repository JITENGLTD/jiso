-- Fourth wave: the accounting tables and the money in Naira.
--
-- 1. ledger_commissions keeps every commission as a row of its own, so the
--    platform can be asked what it earned on a sale.
-- 2. payment_requests holds the bank transfers that a member paid and that
--    an administrator still has to confirm.
-- 3. The money is Nigerian Naira, not dollars.

CREATE TABLE IF NOT EXISTS "ledger_commissions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "txn_id" TEXT NOT NULL,
  "sale_type" TEXT NOT NULL DEFAULT 'sale',
  "reference_type" TEXT NOT NULL DEFAULT '',
  "reference_id" INTEGER,
  "gross_units" INTEGER NOT NULL DEFAULT 0,
  "platform_units" INTEGER NOT NULL DEFAULT 0,
  "creator_units" INTEGER NOT NULL DEFAULT 0,
  "referrer_units" INTEGER NOT NULL DEFAULT 0,
  "commission_percent" NUMERIC NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'COIN',
  "note" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "payment_requests" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "payment_id" INTEGER,
  "package_id" INTEGER,
  "coins" INTEGER NOT NULL DEFAULT 0,
  "amount_minor" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'NGN',
  "bank" TEXT,
  "account_name" TEXT,
  "account_number" TEXT,
  "reference" TEXT,
  "paid_at" TEXT,
  "evidence_media_id" INTEGER,
  "note" TEXT,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "review_note" TEXT,
  "resubmissions" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_txn" ON "ledger_commissions" (`txn_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_reference" ON "ledger_commissions" (`reference_type`, `reference_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_sale" ON "ledger_commissions" (`sale_type`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_created" ON "ledger_commissions" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_payment_requests_user" ON "payment_requests" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_payment_requests_status" ON "payment_requests" (`status`, `created_at`);

UPDATE "coin_packages" SET "currency" = 'NGN' WHERE "currency" IS NULL OR "currency" = 'USD';

-- The packages that were priced in dollars are priced in naira now: the
-- same packages, the price that fits the market.
UPDATE "coin_packages" SET "price_minor" = 50000   WHERE "name" = 'Starter' AND "price_minor" = 499;
UPDATE "coin_packages" SET "price_minor" = 150000  WHERE "name" = 'Popular' AND "price_minor" = 1299;
UPDATE "coin_packages" SET "price_minor" = 500000  WHERE "name" = 'Creator' AND "price_minor" = 3999;
UPDATE "coin_packages" SET "price_minor" = 1200000 WHERE "name" = 'Whale'   AND "price_minor" = 9999;
UPDATE "payments" SET "currency" = 'NGN' WHERE "currency" IS NULL OR "currency" = 'USD';
