-- =====================================================================
--  Migration 010 (SQLite) - Business profiles, advertising and governance
--  Adds the shop-front and its records, the advertising engine with its
--  escrow and settlement, and the opt-in community governance module.
-- =====================================================================

CREATE TABLE IF NOT EXISTS "business_profiles" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "owner_user_id" INTEGER NOT NULL,
  "slug" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "tagline" TEXT,
  "description" TEXT,
  "category" TEXT NOT NULL DEFAULT 'general',
  "logo_media_id" INTEGER,
  "cover_media_id" INTEGER,
  "address" TEXT,
  "city" TEXT,
  "state_id" INTEGER,
  "lga_id" INTEGER,
  "latitude" REAL,
  "longitude" REAL,
  "phone" TEXT,
  "whatsapp" TEXT,
  "email" TEXT,
  "website" TEXT,
  "tax_id" TEXT,
  "registration_number" TEXT,
  "opening_hours" TEXT,
  "skills" TEXT,
  "status" TEXT NOT NULL DEFAULT 'draft',
  "review_note" TEXT,
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "is_primary" INTEGER NOT NULL DEFAULT 0,
  "view_count" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "business_entitlements" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "slot_index" INTEGER NOT NULL DEFAULT 1,
  "source" TEXT NOT NULL DEFAULT 'granted',
  "status" TEXT NOT NULL DEFAULT 'available',
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "granted_by" INTEGER,
  "granted_at" TEXT,
  "paid_txn_id" TEXT,
  "used_by_profile_id" INTEGER,
  "used_at" TEXT,
  "revoked_by" INTEGER,
  "revoked_at" TEXT,
  "note" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_products" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "description" TEXT,
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'NGN',
  "image_media_id" INTEGER,
  "sku" TEXT,
  "category" TEXT,
  "stock" INTEGER,
  "is_service" INTEGER NOT NULL DEFAULT 0,
  "sort_order" INTEGER NOT NULL DEFAULT 0,
  "status" TEXT NOT NULL DEFAULT 'active',
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_portfolio_items" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "media_id" INTEGER,
  "client_name" TEXT,
  "completed_at" TEXT,
  "tags" TEXT,
  "sort_order" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_customers" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "phone" TEXT,
  "email" TEXT,
  "address" TEXT,
  "city" TEXT,
  "tax_id" TEXT,
  "notes" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_staff" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "user_id" INTEGER,
  "name" TEXT NOT NULL,
  "role" TEXT,
  "phone" TEXT,
  "email" TEXT,
  "status" TEXT NOT NULL DEFAULT 'active',
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_documents" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "kind" TEXT NOT NULL DEFAULT 'invoice',
  "number" TEXT NOT NULL,
  "sequence" INTEGER NOT NULL DEFAULT 1,
  "customer_id" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'draft',
  "issue_date" TEXT NOT NULL,
  "due_date" TEXT,
  "currency" TEXT NOT NULL DEFAULT 'NGN',
  "subtotal_units" INTEGER NOT NULL DEFAULT 0,
  "discount_units" INTEGER NOT NULL DEFAULT 0,
  "tax_units" INTEGER NOT NULL DEFAULT 0,
  "total_units" INTEGER NOT NULL DEFAULT 0,
  "tax_label" TEXT NOT NULL DEFAULT 'VAT',
  "tax_percent" REAL NOT NULL DEFAULT 0.00,
  "is_taxable" INTEGER NOT NULL DEFAULT 0,
  "payment_method" TEXT,
  "notes" TEXT,
  "created_by" INTEGER,
  "paid_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_document_items" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "document_id" INTEGER NOT NULL,
  "description" TEXT NOT NULL,
  "quantity" REAL NOT NULL DEFAULT 1.00,
  "unit_price_units" INTEGER NOT NULL DEFAULT 0,
  "line_total_units" INTEGER NOT NULL DEFAULT 0,
  "sort_order" INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS "business_projects" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "customer_id" INTEGER,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "status" TEXT NOT NULL DEFAULT 'planning',
  "progress" INTEGER NOT NULL DEFAULT 0,
  "start_date" TEXT,
  "due_date" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_tasks" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "project_id" INTEGER NOT NULL,
  "assignee_staff_id" INTEGER,
  "title" TEXT NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'todo',
  "due_date" TEXT,
  "sort_order" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_appointments" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "customer_id" INTEGER,
  "staff_id" INTEGER,
  "title" TEXT NOT NULL,
  "starts_at" TEXT NOT NULL,
  "ends_at" TEXT NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'scheduled',
  "notes" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "business_profile_views" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "profile_id" INTEGER NOT NULL,
  "viewer_user_id" INTEGER,
  "source" TEXT NOT NULL DEFAULT 'app',
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_placements" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "key" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "description" TEXT,
  "surface" TEXT NOT NULL DEFAULT 'feed',
  "position" TEXT NOT NULL DEFAULT 'inline',
  "is_active" INTEGER NOT NULL DEFAULT 0,
  "cpm_units" INTEGER NOT NULL DEFAULT 0,
  "cpp_units" INTEGER NOT NULL DEFAULT 0,
  "flat_units" INTEGER NOT NULL DEFAULT 0,
  "allow_cpm" INTEGER NOT NULL DEFAULT 1,
  "allow_cpp" INTEGER NOT NULL DEFAULT 1,
  "allow_flat" INTEGER NOT NULL DEFAULT 0,
  "max_active_campaigns" INTEGER NOT NULL DEFAULT 1,
  "daily_impression_cap" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_campaigns" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "placement_id" INTEGER NOT NULL,
  "advertiser_user_id" INTEGER,
  "source" TEXT NOT NULL DEFAULT 'user',
  "title" TEXT NOT NULL,
  "body" TEXT,
  "image_media_id" INTEGER,
  "target_url" TEXT,
  "pricing_model" TEXT NOT NULL DEFAULT 'cpm',
  "rate_units" INTEGER NOT NULL DEFAULT 0,
  "budget_units" INTEGER NOT NULL DEFAULT 0,
  "spent_units" INTEGER NOT NULL DEFAULT 0,
  "reserved_units" INTEGER NOT NULL DEFAULT 0,
  "impressions" INTEGER NOT NULL DEFAULT 0,
  "reach" INTEGER NOT NULL DEFAULT 0,
  "clicks" INTEGER NOT NULL DEFAULT 0,
  "status" TEXT NOT NULL DEFAULT 'draft',
  "starts_at" TEXT,
  "ends_at" TEXT,
  "review_note" TEXT,
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "escrow_txn_id" TEXT,
  "settlement_txn_id" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_impressions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "campaign_id" INTEGER NOT NULL,
  "placement_id" INTEGER NOT NULL,
  "user_id" INTEGER,
  "cost_units" INTEGER NOT NULL DEFAULT 0,
  "is_viewable" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_reach" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "campaign_id" INTEGER NOT NULL,
  "placement_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "cost_units" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_clicks" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "campaign_id" INTEGER NOT NULL,
  "placement_id" INTEGER NOT NULL,
  "user_id" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_networks" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "key" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "provider" TEXT NOT NULL DEFAULT 'custom',
  "publisher_id" TEXT,
  "snippet" TEXT,
  "is_trusted" INTEGER NOT NULL DEFAULT 0,
  "page_scope" TEXT,
  "transport" TEXT NOT NULL DEFAULT 'none',
  "measurement_id" TEXT,
  "api_secret" TEXT,
  "webhook_url" TEXT,
  "webhook_secret" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 0,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ad_conversions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "network_id" INTEGER,
  "campaign_id" INTEGER,
  "user_id" INTEGER,
  "event_name" TEXT NOT NULL,
  "value_units" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'COIN',
  "transaction_id" TEXT,
  "gclid" TEXT,
  "gbraid" TEXT,
  "wbraid" TEXT,
  "transport" TEXT NOT NULL DEFAULT 'none',
  "status" TEXT NOT NULL DEFAULT 'recorded',
  "detail" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "governance_elections" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "scope_type" TEXT NOT NULL DEFAULT 'ward',
  "scope_id" INTEGER,
  "scope_name" TEXT,
  "status" TEXT NOT NULL DEFAULT 'draft',
  "ballot_secrecy" TEXT NOT NULL DEFAULT 'secret',
  "require_verified" INTEGER NOT NULL DEFAULT 1,
  "nomination_opens_at" TEXT,
  "nomination_closes_at" TEXT,
  "voting_opens_at" TEXT,
  "voting_closes_at" TEXT,
  "results_published_at" TEXT,
  "announcement" TEXT,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "governance_positions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "election_id" INTEGER NOT NULL,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "seats" INTEGER NOT NULL DEFAULT 1,
  "sort_order" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "governance_candidates" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "election_id" INTEGER NOT NULL,
  "position_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "slogan" TEXT,
  "manifesto" TEXT,
  "photo_media_id" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'nominee',
  "note" TEXT,
  "votes_count" INTEGER NOT NULL DEFAULT 0,
  "nominated_at" TEXT NOT NULL,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "governance_votes" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "election_id" INTEGER NOT NULL,
  "position_id" INTEGER NOT NULL,
  "candidate_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "receipt_code" TEXT NOT NULL,
  "integrity_hash" TEXT NOT NULL,
  "previous_hash" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "governance_results" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "election_id" INTEGER NOT NULL,
  "position_id" INTEGER NOT NULL,
  "candidate_id" INTEGER NOT NULL,
  "votes" INTEGER NOT NULL DEFAULT 0,
  "share_percent" REAL NOT NULL DEFAULT 0.00,
  "is_winner" INTEGER NOT NULL DEFAULT 0,
  "computed_at" TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_business_profiles_slug" ON "business_profiles" (`slug`);
CREATE INDEX IF NOT EXISTS "ix_business_profiles_owner" ON "business_profiles" (`owner_user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_business_profiles_status" ON "business_profiles" (`status`);
CREATE INDEX IF NOT EXISTS "ix_business_profiles_category" ON "business_profiles" (`category`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_business_entitlements_slot" ON "business_entitlements" (`user_id`, `slot_index`);
CREATE INDEX IF NOT EXISTS "ix_business_entitlements_status" ON "business_entitlements" (`status`);
CREATE INDEX IF NOT EXISTS "ix_business_products_profile" ON "business_products" (`profile_id`, `sort_order`);
CREATE INDEX IF NOT EXISTS "ix_business_products_status" ON "business_products" (`status`);
CREATE INDEX IF NOT EXISTS "ix_bpi_profile" ON "business_portfolio_items" (`profile_id`, `sort_order`);
CREATE INDEX IF NOT EXISTS "ix_business_customers_profile" ON "business_customers" (`profile_id`, `name`);
CREATE INDEX IF NOT EXISTS "ix_business_staff_profile" ON "business_staff" (`profile_id`, `status`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_business_documents_number" ON "business_documents" (`profile_id`, `number`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_business_documents_sequence" ON "business_documents" (`profile_id`, `kind`, `sequence`);
CREATE INDEX IF NOT EXISTS "ix_business_documents_profile" ON "business_documents" (`profile_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_business_documents_customer" ON "business_documents" (`customer_id`);
CREATE INDEX IF NOT EXISTS "ix_bdi_document" ON "business_document_items" (`document_id`, `sort_order`);
CREATE INDEX IF NOT EXISTS "ix_business_projects_profile" ON "business_projects" (`profile_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_business_tasks_project" ON "business_tasks" (`project_id`, `sort_order`);
CREATE INDEX IF NOT EXISTS "ix_business_appointments_profile" ON "business_appointments" (`profile_id`, `starts_at`);
CREATE INDEX IF NOT EXISTS "ix_bpv_profile" ON "business_profile_views" (`profile_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_bpv_viewer" ON "business_profile_views" (`viewer_user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_ad_placements_key" ON "ad_placements" (`key`);
CREATE INDEX IF NOT EXISTS "ix_ad_placements_active" ON "ad_placements" (`is_active`, `surface`);
CREATE INDEX IF NOT EXISTS "ix_ad_campaigns_placement" ON "ad_campaigns" (`placement_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_ad_campaigns_advertiser" ON "ad_campaigns" (`advertiser_user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_ad_campaigns_status" ON "ad_campaigns" (`status`);
CREATE INDEX IF NOT EXISTS "ix_ad_impressions_campaign" ON "ad_impressions" (`campaign_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_ad_impressions_placement" ON "ad_impressions" (`placement_id`, `created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_ad_reach_campaign_user" ON "ad_reach" (`campaign_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_ad_reach_placement" ON "ad_reach" (`placement_id`);
CREATE INDEX IF NOT EXISTS "ix_ad_clicks_campaign" ON "ad_clicks" (`campaign_id`, `created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_ad_networks_key" ON "ad_networks" (`key`);
CREATE INDEX IF NOT EXISTS "ix_ad_networks_active" ON "ad_networks" (`is_active`);
CREATE INDEX IF NOT EXISTS "ix_ad_conversions_network" ON "ad_conversions" (`network_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_ad_conversions_status" ON "ad_conversions" (`status`);
CREATE INDEX IF NOT EXISTS "ix_ad_conversions_transaction" ON "ad_conversions" (`transaction_id`);
CREATE INDEX IF NOT EXISTS "ix_governance_elections_status" ON "governance_elections" (`status`);
CREATE INDEX IF NOT EXISTS "ix_governance_elections_scope" ON "governance_elections" (`scope_type`, `scope_id`);
CREATE INDEX IF NOT EXISTS "ix_gov_positions_election" ON "governance_positions" (`election_id`, `sort_order`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_gov_candidates_slot" ON "governance_candidates" (`election_id`, `position_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_gov_candidates_election" ON "governance_candidates" (`election_id`, `position_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_gov_votes_one_per_position" ON "governance_votes" (`election_id`, `position_id`, `user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_gov_votes_receipt" ON "governance_votes" (`receipt_code`);
CREATE INDEX IF NOT EXISTS "ix_gov_votes_election" ON "governance_votes" (`election_id`, `position_id`);
CREATE INDEX IF NOT EXISTS "ix_gov_votes_candidate" ON "governance_votes" (`candidate_id`);
CREATE INDEX IF NOT EXISTS "ix_gov_votes_user" ON "governance_votes" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_gov_results_candidate" ON "governance_results" (`election_id`, `position_id`, `candidate_id`);
CREATE INDEX IF NOT EXISTS "ix_gov_results_position" ON "governance_results" (`election_id`, `position_id`);
