-- =====================================================================
--  Schema - SQLite (auto-generated from sql/schema.mysql.sql by
--  scripts/mysql_to_sqlite.php - do not edit by hand).
--
--  Used for the automated test-suite and for local development.
--  Production deployments use sql/schema.mysql.sql.
-- =====================================================================
CREATE TABLE IF NOT EXISTS "schema_migrations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL,
  "applied_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "users" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "email" TEXT,
  "phone" TEXT,
  "username" TEXT,
  "password_hash" TEXT NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'user',
  "verified" INTEGER NOT NULL DEFAULT 0,
  "badge_colour" TEXT,
  "badge_updated_at" TEXT,
  "admin_flagged" INTEGER NOT NULL DEFAULT 0,
  "admin_flagged_at" TEXT,
  "admin_flagged_by" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'active',
  "email_verified_at" TEXT,
  "phone_verified_at" TEXT,
  "token_version" INTEGER NOT NULL DEFAULT 1,
  "failed_attempts" INTEGER NOT NULL DEFAULT 0,
  "locked_until" TEXT,
  "referrer_id" INTEGER,
  "referral_code" TEXT,
  "last_seen_at" TEXT,
  "deleted_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "profiles" (
  "user_id" INTEGER NOT NULL,
  "display_name" TEXT NOT NULL DEFAULT '',
  "about" TEXT NOT NULL DEFAULT '',
  "avatar_path" TEXT,
  "cover_path" TEXT,
  "last_seen_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "profile_photo_visibility" TEXT NOT NULL DEFAULT 'everyone',
  "status_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "group_add_permission" TEXT NOT NULL DEFAULT 'contacts',
  "locale" TEXT NOT NULL DEFAULT 'en',
  "data_saver" INTEGER NOT NULL DEFAULT 0,
  "push_enabled" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  PRIMARY KEY (`user_id`)
);

CREATE TABLE IF NOT EXISTS "sessions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "refresh_token_hash" TEXT NOT NULL,
  "device_id" TEXT NOT NULL DEFAULT 'web',
  "device_name" TEXT NOT NULL DEFAULT '',
  "ip" TEXT,
  "user_agent" TEXT,
  "expires_at" TEXT NOT NULL,
  "revoked_at" TEXT,
  "revoked_reason" TEXT,
  "created_at" TEXT NOT NULL,
  "last_used_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "password_resets" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "token_hash" TEXT NOT NULL,
  "expires_at" TEXT NOT NULL,
  "used_at" TEXT,
  "ip" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "verification_codes" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER,
  "destination" TEXT NOT NULL,
  "channel" TEXT NOT NULL DEFAULT 'email',
  "purpose" TEXT NOT NULL DEFAULT 'verify',
  "code_hash" TEXT NOT NULL,
  "attempts" INTEGER NOT NULL DEFAULT 0,
  "expires_at" TEXT NOT NULL,
  "used_at" TEXT,
  "ip" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "contacts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "owner_id" INTEGER NOT NULL,
  "contact_id" INTEGER NOT NULL,
  "nickname" TEXT,
  "invited_by" INTEGER,
  "message" TEXT,
  "status" TEXT NOT NULL DEFAULT 'accepted',
  "responded_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_blocks" (
  "blocker_id" INTEGER NOT NULL,
  "blocked_id" INTEGER NOT NULL,
  "reason" TEXT,
  "created_at" TEXT NOT NULL,
  PRIMARY KEY (`blocker_id`, `blocked_id`)
);

CREATE TABLE IF NOT EXISTS "settings_meta" (
  "key" TEXT NOT NULL,
  "value" TEXT,
  "updated_at" TEXT NOT NULL,
  PRIMARY KEY (`key`)
);

CREATE TABLE IF NOT EXISTS "feature_flags" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "flag_key" TEXT NOT NULL,
  "label" TEXT NOT NULL DEFAULT '',
  "description" TEXT NOT NULL DEFAULT '',
  "category" TEXT NOT NULL DEFAULT 'general',
  "module" TEXT NOT NULL DEFAULT '',
  "value_type" TEXT NOT NULL DEFAULT 'bool',
  "default_value" TEXT,
  "mode" TEXT NOT NULL DEFAULT 'on',
  "is_premium" INTEGER NOT NULL DEFAULT 0,
  "sort_order" INTEGER NOT NULL DEFAULT 100,
  "version" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "updated_by" INTEGER
);

CREATE TABLE IF NOT EXISTS "feature_flag_users" (
  "flag_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL,
  PRIMARY KEY (`flag_id`, `user_id`)
);

CREATE TABLE IF NOT EXISTS "feature_flag_groups" (
  "flag_id" INTEGER NOT NULL,
  "group_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL,
  PRIMARY KEY (`flag_id`, `group_id`)
);

CREATE TABLE IF NOT EXISTS "user_feature_overrides" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "flag_id" INTEGER NOT NULL,
  "mode" TEXT NOT NULL DEFAULT 'grant',
  "value" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "updated_by" INTEGER
);

CREATE TABLE IF NOT EXISTS "settings" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "setting_key" TEXT NOT NULL,
  "label" TEXT NOT NULL DEFAULT '',
  "description" TEXT NOT NULL DEFAULT '',
  "category" TEXT NOT NULL DEFAULT 'general',
  "value_type" TEXT NOT NULL DEFAULT 'string',
  "default_value" TEXT,
  "value" TEXT,
  "scope" TEXT NOT NULL DEFAULT 'global',
  "min_value" TEXT,
  "max_value" TEXT,
  "options" TEXT,
  "is_secret" INTEGER NOT NULL DEFAULT 0,
  "version" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "updated_by" INTEGER
);

CREATE TABLE IF NOT EXISTS "setting_user_values" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "setting_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "value" TEXT,
  "updated_at" TEXT NOT NULL,
  "updated_by" INTEGER
);

CREATE TABLE IF NOT EXISTS "setting_group_values" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "setting_id" INTEGER NOT NULL,
  "group_id" INTEGER NOT NULL,
  "value" TEXT,
  "updated_at" TEXT NOT NULL,
  "updated_by" INTEGER
);

CREATE TABLE IF NOT EXISTS "settings_history" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "setting_id" INTEGER NOT NULL,
  "setting_key" TEXT NOT NULL,
  "old_value" TEXT,
  "new_value" TEXT,
  "reason" TEXT,
  "changed_by" INTEGER,
  "changed_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "conversations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "type" TEXT NOT NULL DEFAULT 'direct',
  "title" TEXT,
  "avatar_path" TEXT,
  "description" TEXT,
  "created_by" INTEGER,
  "owner_id" INTEGER,
  "group_id" INTEGER,
  "broadcast_id" INTEGER,
  "last_message_id" INTEGER,
  "last_activity_at" TEXT NOT NULL,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "conversation_members" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "conversation_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "status" TEXT NOT NULL DEFAULT 'active',
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT,
  "last_read_message_id" INTEGER,
  "muted_until" TEXT,
  "archived" INTEGER NOT NULL DEFAULT 0,
  "pinned" INTEGER NOT NULL DEFAULT 0,
  "notification_level" TEXT NOT NULL DEFAULT 'all',
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "messages" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "conversation_id" INTEGER NOT NULL,
  "sender_id" INTEGER,
  "type" TEXT NOT NULL DEFAULT 'text',
  "body" TEXT,
  "body_ciphertext" TEXT,
  "nonce" TEXT,
  "e2e" INTEGER NOT NULL DEFAULT 0,
  "reply_to_id" INTEGER,
  "forwarded_from_message_id" INTEGER,
  "origin_id" INTEGER,
  "media_id" INTEGER,
  "meta" TEXT,
  "is_pinned" INTEGER NOT NULL DEFAULT 0,
  "client_msg_id" TEXT,
  "edited_at" TEXT,
  "deleted_at" TEXT,
  "deleted_by" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "message_media" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "message_id" INTEGER NOT NULL,
  "media_id" INTEGER NOT NULL,
  "position" INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS "message_receipts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "message_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "delivered_at" TEXT,
  "read_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "message_stars" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "message_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "message_drafts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "conversation_id" INTEGER NOT NULL,
  "body" TEXT,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "scheduled_messages" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "conversation_id" INTEGER NOT NULL,
  "body" TEXT,
  "type" TEXT NOT NULL DEFAULT 'text',
  "media_id" INTEGER,
  "send_at" TEXT NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "sent_message_id" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "media" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "owner_id" INTEGER NOT NULL,
  "kind" TEXT NOT NULL DEFAULT 'image',
  "original_name" TEXT NOT NULL DEFAULT '',
  "mime_type" TEXT NOT NULL DEFAULT '',
  "size_bytes" INTEGER NOT NULL DEFAULT 0,
  "width" INTEGER,
  "height" INTEGER,
  "duration_ms" INTEGER,
  "storage_path" TEXT NOT NULL,
  "thumb_path" TEXT,
  "sha256" TEXT,
  "phash" TEXT,
  "origin_id" INTEGER,
  "visibility" TEXT NOT NULL DEFAULT 'private',
  "is_locked" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "groups" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "owner_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "description" TEXT,
  "rules" TEXT,
  "avatar_path" TEXT,
  "privacy" TEXT NOT NULL DEFAULT 'public',
  "who_can_post" TEXT NOT NULL DEFAULT 'all',
  "max_members" INTEGER NOT NULL DEFAULT 500,
  "join_price_units" INTEGER NOT NULL DEFAULT 0,
  "is_premium" INTEGER NOT NULL DEFAULT 0,
  "member_limit" INTEGER NOT NULL DEFAULT 500,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "group_members" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "status" TEXT NOT NULL DEFAULT 'active',
  "premium_paid" INTEGER NOT NULL DEFAULT 0,
  "approved_by" INTEGER,
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "subgroups" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "parent_id" INTEGER,
  "name" TEXT NOT NULL,
  "description" TEXT,
  "is_private" INTEGER NOT NULL DEFAULT 0,
  "created_by" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "subgroup_members" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "subgroup_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "joined_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "group_media" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "media_id" INTEGER NOT NULL,
  "uploaded_by" INTEGER NOT NULL,
  "title" TEXT,
  "is_premium" INTEGER NOT NULL DEFAULT 0,
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "group_podcasts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "media_id" INTEGER,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "episode_no" INTEGER NOT NULL DEFAULT 1,
  "is_premium" INTEGER NOT NULL DEFAULT 0,
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "created_by" INTEGER NOT NULL,
  "published_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "group_announcements" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "body" TEXT NOT NULL,
  "created_by" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "broadcasts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "sender_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL DEFAULT '',
  "recipient_count" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "broadcast_recipients" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "broadcast_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "conversation_id" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "statuses" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "type" TEXT NOT NULL DEFAULT 'text',
  "body" TEXT,
  "caption" TEXT,
  "media_id" INTEGER,
  "background" TEXT,
  "story_group_id" TEXT,
  "sequence_number" INTEGER NOT NULL DEFAULT 1,
  "privacy_mode" TEXT NOT NULL DEFAULT 'contacts',
  "origin_id" INTEGER,
  "shared_post_id" INTEGER,
  "is_public" INTEGER NOT NULL DEFAULT 1,
  "expires_at" TEXT NOT NULL,
  "created_at" TEXT NOT NULL,
  "edited_at" TEXT,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "status_views" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "viewer_id" INTEGER NOT NULL,
  "viewed_at" TEXT NOT NULL,
  "duration_ms" INTEGER
);

CREATE TABLE IF NOT EXISTS "status_mutes" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "target_user_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_media" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "media_id" INTEGER NOT NULL,
  "position" INTEGER NOT NULL DEFAULT 0,
  "duration_ms" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_reactions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "emoji" TEXT NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_replies" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "reply_to_id" INTEGER NOT NULL,
  "body" TEXT NOT NULL,
  "media_id" INTEGER,
  "created_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "status_mentions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_privacy_settings" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "privacy_mode" TEXT NOT NULL DEFAULT 'contacts',
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_privacy_lists" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "list_type" TEXT NOT NULL,
  -- 'except' | 'only'
  `target_user_id` BIGINT UNSIGNED NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "status_reports" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "reporter_id" INTEGER NOT NULL,
  "reason" TEXT NOT NULL,
  "note" TEXT,
  "status" TEXT NOT NULL DEFAULT 'open',
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "review_note" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "posts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "author_id" INTEGER NOT NULL,
  "body" TEXT,
  "visibility" TEXT NOT NULL DEFAULT 'friends',
  "origin_id" INTEGER,
  "shared_post_id" INTEGER,
  "comment_count" INTEGER NOT NULL DEFAULT 0,
  "like_count" INTEGER NOT NULL DEFAULT 0,
  "share_count" INTEGER NOT NULL DEFAULT 0,
  "view_count" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "edited_at" TEXT,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "post_media" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "post_id" INTEGER NOT NULL,
  "media_id" INTEGER NOT NULL,
  "position" INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS "comments" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "post_id" INTEGER NOT NULL,
  "author_id" INTEGER NOT NULL,
  "parent_id" INTEGER,
  "body" TEXT,
  "origin_id" INTEGER,
  "like_count" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "edited_at" TEXT,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "reactions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "target_type" TEXT NOT NULL,
  "target_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "reaction" TEXT NOT NULL DEFAULT 'like',
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "rooms" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "room_code" TEXT NOT NULL,
  "owner_id" INTEGER NOT NULL,
  "participant_id" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'waiting',
  "kind" TEXT NOT NULL DEFAULT 'video',
  "started_at" TEXT,
  "ended_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "room_participants" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "room_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'caller',
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT,
  "sdp" TEXT,
  "ice" TEXT
);

CREATE TABLE IF NOT EXISTS "signals" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "room_id" INTEGER NOT NULL,
  "from_user_id" INTEGER NOT NULL,
  "to_user_id" INTEGER NOT NULL,
  "type" TEXT NOT NULL DEFAULT 'candidate',
  "payload" TEXT,
  "consumed" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "expires_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "call_logs" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "room_id" INTEGER,
  "caller_id" INTEGER,
  "callee_id" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'completed',
  "network_type" TEXT,
  "end_reason" TEXT,
  "started_at" TEXT,
  "answered_at" TEXT,
  "ended_at" TEXT,
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "origin_records" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "content_hash" TEXT NOT NULL,
  "content_type" TEXT NOT NULL DEFAULT 'file',
  "media_id" INTEGER,
  "first_sender_id" INTEGER NOT NULL,
  "first_shared_at" TEXT NOT NULL,
  "visibility" TEXT NOT NULL DEFAULT 'private',
  "is_disputed" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "content_fingerprints" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "origin_id" INTEGER NOT NULL,
  "kind" TEXT NOT NULL DEFAULT 'phash',
  "fingerprint" TEXT,
  "distance" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "origin_links" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "origin_id" INTEGER NOT NULL,
  "message_id" INTEGER,
  "media_id" INTEGER,
  "post_id" INTEGER,
  "comment_id" INTEGER,
  "link_type" TEXT NOT NULL DEFAULT 'reshare',
  "created_by" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "disputes" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "origin_id" INTEGER NOT NULL,
  "claimant_id" INTEGER NOT NULL,
  "original_creator_id" INTEGER,
  "status" TEXT NOT NULL DEFAULT 'open',
  "reason" TEXT NOT NULL DEFAULT '',
  "evidence" TEXT,
  "resolution_note" TEXT,
  "resolved_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "resolved_at" TEXT
);

CREATE TABLE IF NOT EXISTS "quote_links" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "message_id" INTEGER NOT NULL,
  "original_message_id" INTEGER NOT NULL,
  "origin_id" INTEGER,
  "quoted_text" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "wallets" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "currency" TEXT NOT NULL DEFAULT 'COIN',
  "balance_units" INTEGER NOT NULL DEFAULT 0,
  "lifetime_earned_units" INTEGER NOT NULL DEFAULT 0,
  "lifetime_spent_units" INTEGER NOT NULL DEFAULT 0,
  "is_frozen" INTEGER NOT NULL DEFAULT 0,
  "frozen_reason" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "ledger_entries" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "txn_id" TEXT NOT NULL,
  "account" TEXT NOT NULL,
  "user_id" INTEGER,
  "direction" TEXT NOT NULL,
  "amount_units" INTEGER NOT NULL DEFAULT 0,
  "balance_after_units" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'COIN',
  "reference_type" TEXT,
  "reference_id" INTEGER,
  "note" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "coin_packages" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL,
  "coins" INTEGER NOT NULL DEFAULT 0,
  "bonus_coins" INTEGER NOT NULL DEFAULT 0,
  "price_minor" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'NGN',
  "is_popular" INTEGER NOT NULL DEFAULT 0,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "sort_order" INTEGER NOT NULL DEFAULT 100,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "payments" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "provider" TEXT NOT NULL DEFAULT 'mock',
  "provider_reference" TEXT,
  "idempotency_key" TEXT,
  "package_id" INTEGER,
  "coins" INTEGER NOT NULL DEFAULT 0,
  "amount_minor" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'NGN',
  "status" TEXT NOT NULL DEFAULT 'pending',
  "raw_payload" TEXT,
  "paid_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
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

CREATE TABLE IF NOT EXISTS "withdrawals" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "amount_units" INTEGER NOT NULL DEFAULT 0,
  "fee_units" INTEGER NOT NULL DEFAULT 0,
  "net_units" INTEGER NOT NULL DEFAULT 0,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "method" TEXT NOT NULL DEFAULT 'bank',
  "details" TEXT,
  "note" TEXT,
  "requested_at" TEXT NOT NULL,
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "commission_rules" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL,
  "scope" TEXT NOT NULL DEFAULT 'global',
  "sale_type" TEXT NOT NULL DEFAULT 'all',
  "percent" REAL NOT NULL DEFAULT 0.00,
  "fixed_units" INTEGER NOT NULL DEFAULT 0,
  "min_units" INTEGER NOT NULL DEFAULT 0,
  "creator_id" INTEGER,
  "priority" INTEGER NOT NULL DEFAULT 100,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "referrals" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "referrer_id" INTEGER NOT NULL,
  "referee_id" INTEGER NOT NULL,
  "code" TEXT NOT NULL DEFAULT '',
  "status" TEXT NOT NULL DEFAULT 'active',
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "referral_earnings" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "referral_id" INTEGER NOT NULL,
  "transaction_id" TEXT,
  "units" INTEGER NOT NULL DEFAULT 0,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "trade_requests" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "sender_id" INTEGER NOT NULL,
  "receiver_id" INTEGER NOT NULL,
  "amount_units" INTEGER NOT NULL DEFAULT 0,
  "fee_units" INTEGER NOT NULL DEFAULT 0,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "note" TEXT,
  "conversation_id" INTEGER,
  "message_id" INTEGER,
  "created_at" TEXT NOT NULL,
  "responded_at" TEXT,
  "completed_at" TEXT,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "premium_items" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "creator_id" INTEGER NOT NULL,
  "item_type" TEXT NOT NULL DEFAULT 'post',
  "ref_id" INTEGER NOT NULL,
  "title" TEXT,
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "access_mode" TEXT NOT NULL DEFAULT 'permanent',
  "duration_hours" INTEGER NOT NULL DEFAULT 0,
  "is_bundle" INTEGER NOT NULL DEFAULT 0,
  "bundle_key" TEXT,
  "watermark" INTEGER NOT NULL DEFAULT 0,
  "currency" TEXT NOT NULL DEFAULT 'COIN',
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "unlocks" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "premium_item_id" INTEGER NOT NULL,
  "cost_units" INTEGER NOT NULL DEFAULT 0,
  "unlocked_at" TEXT NOT NULL,
  "expires_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "premium_purchases" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "item_type" TEXT NOT NULL,
  "ref_id" INTEGER NOT NULL,
  "units" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "subscription_plans" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "plan_key" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "price_units" INTEGER NOT NULL DEFAULT 0,
  "duration_days" INTEGER NOT NULL DEFAULT 30,
  "features" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_subscriptions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "plan_id" INTEGER,
  "plan_key" TEXT NOT NULL DEFAULT '',
  "starts_at" TEXT NOT NULL,
  "expires_at" TEXT,
  "status" TEXT NOT NULL DEFAULT 'active',
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "report_categories" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "cat_key" TEXT NOT NULL,
  "label" TEXT NOT NULL,
  "description" TEXT NOT NULL DEFAULT '',
  "priority" INTEGER NOT NULL DEFAULT 50,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "sort_order" INTEGER NOT NULL DEFAULT 100,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "reports" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "reporter_id" INTEGER NOT NULL,
  "target_type" TEXT NOT NULL,
  "target_id" INTEGER NOT NULL,
  "category_id" INTEGER NOT NULL,
  "note" TEXT,
  "evidence" TEXT,
  "priority" INTEGER NOT NULL DEFAULT 50,
  "status" TEXT NOT NULL DEFAULT 'open',
  "assigned_to" INTEGER,
  "resolution" TEXT,
  "block_requester" INTEGER NOT NULL DEFAULT 0,
  "reported_user_id" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "resolved_at" TEXT
);

CREATE TABLE IF NOT EXISTS "report_actions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "report_id" INTEGER NOT NULL,
  "admin_id" INTEGER NOT NULL,
  "action" TEXT NOT NULL,
  "detail" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "appeals" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "report_id" INTEGER,
  "subject" TEXT NOT NULL DEFAULT '',
  "body" TEXT,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "resolution" TEXT,
  "reviewed_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "reviewed_at" TEXT
);

CREATE TABLE IF NOT EXISTS "follows" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "follower_id" INTEGER NOT NULL,
  "followee_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_badges" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "badge_key" TEXT NOT NULL,
  "granted_by" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_verifications" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "provider" TEXT NOT NULL DEFAULT 'mock',
  "provider_reference" TEXT,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "identity_fingerprint" TEXT,
  "phone_fingerprint" TEXT,
  "email_fingerprint" TEXT,
  "submitted_at" TEXT NOT NULL,
  "verified_at" TEXT,
  "rejected_at" TEXT,
  "retry_count" INTEGER NOT NULL DEFAULT 0,
  "last_error" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "identity_registry" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "identity_fingerprint" TEXT NOT NULL,
  "owning_user_id" INTEGER NOT NULL,
  "verification_id" INTEGER,
  "reserved_at" TEXT NOT NULL,
  "released_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "verification_audit_logs" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER,
  "actor_id" INTEGER,
  "action" TEXT NOT NULL,
  "provider" TEXT,
  "detail" TEXT,
  "ip" TEXT,
  "user_agent" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "provider_configurations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "provider_key" TEXT NOT NULL,
  "display_name" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 0,
  "priority" INTEGER NOT NULL DEFAULT 100,
  "config" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "link_previews" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "url_hash" TEXT NOT NULL,
  "url" TEXT NOT NULL,
  "title" TEXT,
  "description" TEXT,
  "image_url" TEXT,
  "site_name" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "notifications" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "type" TEXT NOT NULL DEFAULT 'system',
  "title" TEXT NOT NULL DEFAULT '',
  "body" TEXT NOT NULL DEFAULT '',
  "data" TEXT,
  "actor_id" INTEGER,
  "conversation_id" INTEGER,
  "message_id" INTEGER,
  "read_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "notification_settings" (
  "user_id" INTEGER NOT NULL,
  "feature" TEXT NOT NULL DEFAULT 'all',
  "level" TEXT NOT NULL DEFAULT 'all',
  "quiet_start" TEXT,
  "quiet_end" TEXT,
  "updated_at" TEXT NOT NULL,
  PRIMARY KEY (`user_id`, `feature`)
);

CREATE TABLE IF NOT EXISTS "device_tokens" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "token" TEXT NOT NULL,
  "platform" TEXT NOT NULL DEFAULT 'android',
  "app_version" TEXT,
  "device_name" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "last_seen_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "encryption_keys" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "device_id" TEXT NOT NULL,
  "public_key" TEXT NOT NULL,
  "key_type" TEXT NOT NULL DEFAULT 'x25519',
  "fingerprint" TEXT,
  "created_at" TEXT NOT NULL,
  "revoked_at" TEXT
);

CREATE TABLE IF NOT EXISTS "device_keys" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "device_id" TEXT NOT NULL,
  "device_name" TEXT,
  "identity_key" TEXT,
  "signed_prekey" TEXT,
  "verified" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "last_seen_at" TEXT
);

CREATE TABLE IF NOT EXISTS "encrypted_key_backups" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "device_id" TEXT NOT NULL DEFAULT '',
  "encrypted_backup" TEXT NOT NULL,
  "salt" TEXT,
  "iv" TEXT,
  "kdf" TEXT NOT NULL DEFAULT 'PBKDF2',
  "kdf_params" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "page_versions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "page_key" TEXT NOT NULL,
  "version" INTEGER NOT NULL DEFAULT 1,
  "title" TEXT NOT NULL DEFAULT '',
  "body" TEXT NOT NULL,
  "summary" TEXT,
  "is_default" INTEGER NOT NULL DEFAULT 0,
  "published_at" TEXT NOT NULL,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "page_acceptances" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "page_key" TEXT NOT NULL,
  "version" INTEGER NOT NULL,
  "accepted_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "help_articles" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "slug" TEXT NOT NULL,
  "title" TEXT NOT NULL,
  "body" TEXT NOT NULL,
  "category" TEXT NOT NULL DEFAULT 'general',
  "sort_order" INTEGER NOT NULL DEFAULT 100,
  "is_published" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "languages" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "code" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "native_name" TEXT,
  "is_default" INTEGER NOT NULL DEFAULT 0,
  "translations" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "announcements" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "title" TEXT NOT NULL,
  "body" TEXT NOT NULL DEFAULT '',
  "level" TEXT NOT NULL DEFAULT 'info',
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "starts_at" TEXT,
  "ends_at" TEXT,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "audit_log" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "actor_id" INTEGER,
  "actor_role" TEXT,
  "action" TEXT NOT NULL,
  "target_type" TEXT,
  "target_id" TEXT,
  "meta" TEXT,
  "ip" TEXT,
  "user_agent" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "job_queue" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "job_type" TEXT NOT NULL,
  "payload" TEXT,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "attempts" INTEGER NOT NULL DEFAULT 0,
  "run_at" TEXT NOT NULL,
  "locked_at" TEXT,
  "last_error" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "analytics_daily" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "metric_date" TEXT NOT NULL,
  "metric_key" TEXT NOT NULL,
  "dimension" TEXT NOT NULL DEFAULT 'total',
  "dimension_value" TEXT NOT NULL DEFAULT '',
  "value" REAL NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "host_metrics" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "metric" TEXT NOT NULL,
  "value" TEXT NOT NULL DEFAULT '0',
  "recorded_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "slow_queries" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "path" TEXT NOT NULL DEFAULT '',
  "duration_ms" INTEGER NOT NULL DEFAULT 0,
  "captured_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "data_requests" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "request_type" TEXT NOT NULL DEFAULT 'export',
  "status" TEXT NOT NULL DEFAULT 'pending',
  "file_path" TEXT,
  "requested_at" TEXT NOT NULL,
  "completed_at" TEXT
);

CREATE TABLE IF NOT EXISTS "countries" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "states" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "country_id" INTEGER,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "lgas" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "state_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "wards" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "lga_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "community_units" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "ward_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "type" TEXT NOT NULL DEFAULT 'estate',
  "status" TEXT NOT NULL DEFAULT 'pending',
  "requested_by" INTEGER,
  "approved_by" INTEGER,
  "approved_at" TEXT,
  "rejection_reason" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "geographic_areas" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "parent_id" INTEGER,
  "type" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_jurisdictions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "state_id" INTEGER NOT NULL,
  "lga_id" INTEGER NOT NULL,
  "ward_id" INTEGER NOT NULL,
  "community_unit_id" INTEGER,
  "address" TEXT,
  "effective_from" TEXT NOT NULL,
  "effective_to" TEXT,
  "is_current" INTEGER NOT NULL DEFAULT 1,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "address_history" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "state_id" INTEGER NOT NULL,
  "lga_id" INTEGER NOT NULL,
  "ward_id" INTEGER NOT NULL,
  "community_unit_id" INTEGER,
  "address" TEXT,
  "effective_from" TEXT NOT NULL,
  "effective_to" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "relocation_requests" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "from_state_id" INTEGER,
  "from_lga_id" INTEGER,
  "from_ward_id" INTEGER,
  "to_state_id" INTEGER NOT NULL,
  "to_lga_id" INTEGER NOT NULL,
  "to_ward_id" INTEGER NOT NULL,
  "to_community_unit_id" INTEGER,
  "to_address" TEXT,
  "reason" TEXT,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "requested_at" TEXT NOT NULL,
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "review_note" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "communities" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "lga_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "code" TEXT NOT NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "jurisdiction_assignments" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "state_id" INTEGER NOT NULL,
  "lga_id" INTEGER NOT NULL,
  "community_id" INTEGER NOT NULL,
  "assigned_by" INTEGER,
  "assigned_at" TEXT NOT NULL,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_flag_petitions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "type" TEXT NOT NULL,
  "body" TEXT NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'pending',
  "reviewed_by" INTEGER,
  "reviewed_at" TEXT,
  "review_note" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "roles" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "key" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "description" TEXT NOT NULL DEFAULT '',
  "scope_level" TEXT NOT NULL DEFAULT 'system',
  "is_system" INTEGER NOT NULL DEFAULT 0,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "permissions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "key" TEXT NOT NULL,
  "name" TEXT NOT NULL,
  "description" TEXT NOT NULL DEFAULT '',
  "category" TEXT NOT NULL DEFAULT 'general',
  "scope_level" TEXT NOT NULL DEFAULT 'system',
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "role_permissions" (
  "role_id" INTEGER NOT NULL,
  "permission_id" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`)
);

CREATE TABLE IF NOT EXISTS "user_roles" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "role_id" INTEGER NOT NULL,
  "scope_type" TEXT NOT NULL DEFAULT 'system',
  "scope_id" INTEGER,
  "granted_by" INTEGER,
  "granted_at" TEXT NOT NULL,
  "expires_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "user_disputes" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "complainant_id" INTEGER NOT NULL,
  "respondent_id" INTEGER NOT NULL,
  "ward_id" INTEGER,
  "community_unit_id" INTEGER,
  "lga_id" INTEGER,
  "state_id" INTEGER,
  "title" TEXT NOT NULL DEFAULT '',
  "description" TEXT,
  "status" TEXT NOT NULL DEFAULT 'open',
  "priority" INTEGER NOT NULL DEFAULT 50,
  "resolution" TEXT,
  "resolved_by" INTEGER,
  "resolved_at" TEXT,
  "escalated_to" TEXT,
  "escalated_at" TEXT,
  "escalation_reason" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "dispute_escalations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "dispute_id" INTEGER NOT NULL,
  "from_level" TEXT NOT NULL,
  "to_level" TEXT NOT NULL,
  "reason" TEXT NOT NULL DEFAULT '',
  "escalated_by" INTEGER NOT NULL,
  "escalated_at" TEXT NOT NULL,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "sanctions" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "applied_by" INTEGER NOT NULL,
  "dispute_id" INTEGER,
  "type" TEXT NOT NULL,
  "reason" TEXT NOT NULL DEFAULT '',
  "scope_type" TEXT NOT NULL DEFAULT 'system',
  "scope_id" INTEGER,
  "expires_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "group_memberships" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "group_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "status" TEXT NOT NULL DEFAULT 'active',
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "subgroup_memberships" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "subgroup_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "status" TEXT NOT NULL DEFAULT 'active',
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "community_statuses" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "publisher_type" TEXT NOT NULL,
  "publisher_id" INTEGER NOT NULL,
  "title" TEXT NOT NULL,
  "body" TEXT,
  "media_id" INTEGER,
  "jurisdiction_level" TEXT NOT NULL,
  "jurisdiction_id" INTEGER NOT NULL,
  "expires_at" TEXT,
  "is_pinned" INTEGER NOT NULL DEFAULT 0,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_by" INTEGER NOT NULL,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "community_status_views" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "status_id" INTEGER NOT NULL,
  "viewer_id" INTEGER NOT NULL,
  "viewed_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "organizations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL,
  "slug" TEXT NOT NULL,
  "description" TEXT,
  "avatar_path" TEXT,
  "registration_no" TEXT,
  "verified" INTEGER NOT NULL DEFAULT 0,
  "verified_at" TEXT,
  "verified_by" INTEGER,
  "state_id" INTEGER,
  "lga_id" INTEGER,
  "ward_id" INTEGER,
  "website" TEXT,
  "contact_email" TEXT,
  "contact_phone" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "created_by" INTEGER,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "organization_members" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "organization_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "role" TEXT NOT NULL DEFAULT 'member',
  "joined_at" TEXT NOT NULL,
  "left_at" TEXT
);

CREATE TABLE IF NOT EXISTS "user_presence" (
  "user_id" INTEGER NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'offline',
  "last_seen_at" TEXT,
  "last_seen_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "is_typing_in" INTEGER,
  "typing_expires_at" TEXT,
  "is_recording_voice" INTEGER NOT NULL DEFAULT 0,
  "voice_recording_expires_at" TEXT,
  "updated_at" TEXT NOT NULL,
  PRIMARY KEY (`user_id`)
);

CREATE TABLE IF NOT EXISTS "user_privacy_settings" (
  "user_id" INTEGER NOT NULL,
  "last_seen_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "profile_photo_visibility" TEXT NOT NULL DEFAULT 'everyone',
  "status_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "about_visibility" TEXT NOT NULL DEFAULT 'contacts',
  "group_add_permission" TEXT NOT NULL DEFAULT 'contacts',
  "read_receipts_enabled" INTEGER NOT NULL DEFAULT 1,
  "status_read_receipts_enabled" INTEGER NOT NULL DEFAULT 1,
  "who_can_message_me" TEXT NOT NULL DEFAULT 'everyone',
  "updated_at" TEXT NOT NULL,
  PRIMARY KEY (`user_id`)
);

CREATE TABLE IF NOT EXISTS "blocked_users" (
  "blocker_id" INTEGER NOT NULL,
  "blocked_id" INTEGER NOT NULL,
  "reason" TEXT,
  "created_at" TEXT NOT NULL,
  PRIMARY KEY (`blocker_id`, `blocked_id`)
);

CREATE TABLE IF NOT EXISTS "calls" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "conversation_id" INTEGER,
  "caller_id" INTEGER NOT NULL,
  "callee_id" INTEGER,
  "type" TEXT NOT NULL DEFAULT 'voice',
  "status" TEXT NOT NULL DEFAULT 'initiated',
  "started_at" TEXT,
  "answered_at" TEXT,
  "ended_at" TEXT,
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "end_reason" TEXT,
  "webrtc_room_id" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "call_participants" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "call_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "joined_at" TEXT,
  "left_at" TEXT,
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "is_muted" INTEGER NOT NULL DEFAULT 0,
  "is_video_on" INTEGER NOT NULL DEFAULT 1,
  "device" TEXT
);

CREATE TABLE IF NOT EXISTS "message_reports" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "reporter_id" INTEGER NOT NULL,
  "message_id" INTEGER,
  "conversation_id" INTEGER,
  "media_id" INTEGER,
  "category_id" INTEGER NOT NULL,
  "note" TEXT,
  "evidence" TEXT,
  "priority" INTEGER NOT NULL DEFAULT 50,
  "status" TEXT NOT NULL DEFAULT 'open',
  "jurisdiction_level" TEXT,
  "jurisdiction_id" INTEGER,
  "assigned_to" INTEGER,
  "resolution" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "resolved_at" TEXT
);

CREATE TABLE IF NOT EXISTS "emergency_event_types" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "type_key" TEXT NOT NULL,
  "label" TEXT NOT NULL,
  "description" TEXT,
  "priority" INTEGER NOT NULL DEFAULT 50,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "sort_order" INTEGER NOT NULL DEFAULT 100,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_events" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "event_type_id" INTEGER,
  "event_type" TEXT NOT NULL,
  "title" TEXT NOT NULL,
  "description" TEXT,
  "status" TEXT NOT NULL DEFAULT 'active',
  "latitude" REAL,
  "longitude" REAL,
  "accuracy_meters" INTEGER,
  "address" TEXT,
  "approximate_location" TEXT,
  "ward_id" INTEGER,
  "lga_id" INTEGER,
  "state_id" INTEGER,
  "audio_stream_id" INTEGER,
  "voice_streaming" INTEGER NOT NULL DEFAULT 0,
  "voice_started_at" TEXT,
  "voice_stopped_at" TEXT,
  "details_added_at" TEXT,
  "details_source" TEXT,
  "escalation_level" INTEGER NOT NULL DEFAULT 0,
  "acknowledged_by" INTEGER,
  "acknowledged_at" TEXT,
  "acknowledge_method" TEXT,
  "resolved_at" TEXT,
  "cancelled_at" TEXT,
  "cancelled_by" INTEGER,
  "alert_mode" TEXT NOT NULL DEFAULT 'audio_text',
  "is_test" INTEGER NOT NULL DEFAULT 0,
  "test_label" TEXT,
  "recipients_audience" TEXT,
  "conversation_id" INTEGER,
  "outcome_note" TEXT,
  "follow_up_sent_at" TEXT,
  "reported_false_alarm_at" TEXT,
  "resolved_by" INTEGER,
  "expires_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_contacts" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "contact_user_id" INTEGER,
  "name" TEXT NOT NULL,
  "phone" TEXT,
  "email" TEXT,
  "category" TEXT NOT NULL DEFAULT 'family',
  "priority" INTEGER NOT NULL DEFAULT 100,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "notify_push" INTEGER NOT NULL DEFAULT 1,
  "notify_in_app" INTEGER NOT NULL DEFAULT 1,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_acknowledgements" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "ack_type" TEXT NOT NULL,
  "acknowledged_at" TEXT NOT NULL,
  "response_note" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_responders" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "volunteer_type" TEXT NOT NULL,
  "status" TEXT NOT NULL DEFAULT 'invited',
  "distance_meters" INTEGER,
  "direction" TEXT,
  "accepted_at" TEXT,
  "arrived_at" TEXT,
  "stood_down_at" TEXT,
  "eta_minutes" INTEGER,
  "shared_location" INTEGER NOT NULL DEFAULT 0,
  "cannot_help_note" TEXT,
  "notified_at" TEXT,
  "en_route_at" TEXT,
  "on_scene_at" TEXT,
  "latitude" REAL,
  "longitude" REAL,
  "accuracy_meters" INTEGER,
  "location_updated_at" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_location_history" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "latitude" REAL NOT NULL,
  "longitude" REAL NOT NULL,
  "accuracy_meters" INTEGER,
  "altitude" REAL,
  "speed_ms" REAL,
  "heading" REAL,
  "recorded_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_audio_streams" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "media_id" INTEGER,
  "sequence" INTEGER NOT NULL DEFAULT 0,
  "is_latest" INTEGER NOT NULL DEFAULT 1,
  "stream_url" TEXT,
  "mime_type" TEXT NOT NULL DEFAULT 'audio/webm',
  "duration_seconds" INTEGER NOT NULL DEFAULT 0,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "started_at" TEXT NOT NULL,
  "ended_at" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_evidence" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "user_id" INTEGER NOT NULL,
  "media_id" INTEGER,
  "type" TEXT NOT NULL,
  "caption" TEXT,
  "uploaded_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_escalations" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER NOT NULL,
  "escalation_level" INTEGER NOT NULL,
  "triggered_at" TEXT NOT NULL,
  "trigger_reason" TEXT,
  "actions_taken" TEXT,
  "notified_user_ids" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_volunteers" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "volunteer_type" TEXT NOT NULL,
  "certification" TEXT,
  "is_verified" INTEGER NOT NULL DEFAULT 0,
  "verified_by" INTEGER,
  "verified_at" TEXT,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "max_radius_km" INTEGER NOT NULL DEFAULT 5,
  "reputation_score" REAL NOT NULL DEFAULT 5.00,
  "total_responses" INTEGER NOT NULL DEFAULT 0,
  "successful_responses" INTEGER NOT NULL DEFAULT 0,
  "latitude" REAL,
  "longitude" REAL,
  "accuracy_meters" INTEGER,
  "service_area" TEXT,
  "is_on_duty" INTEGER NOT NULL DEFAULT 1,
  "handled_types" TEXT,
  "availability_updated_at" TEXT,
  "verified_note" TEXT,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL,
  "deleted_at" TEXT
);

CREATE TABLE IF NOT EXISTS "emergency_requests" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id" INTEGER NOT NULL,
  "category" TEXT NOT NULL DEFAULT 'other',
  "title" TEXT NOT NULL,
  "details" TEXT NOT NULL,
  "urgency" TEXT NOT NULL DEFAULT 'normal',
  "quantity_summary" TEXT,
  "latitude" REAL,
  "longitude" REAL,
  "address" TEXT,
  "contact_phone" TEXT,
  "needed_by" TEXT,
  "status" TEXT NOT NULL DEFAULT 'open',
  "event_id" INTEGER,
  "responded_by" INTEGER,
  "responded_at" TEXT,
  "response_note" TEXT,
  "notified_contacts" INTEGER NOT NULL DEFAULT 0,
  "visibility" TEXT NOT NULL DEFAULT 'private',
  "audience" TEXT NOT NULL DEFAULT 'contacts',
  "is_anonymous" INTEGER NOT NULL DEFAULT 0,
  "media_id" INTEGER,
  "is_approved" INTEGER NOT NULL DEFAULT 1,
  "fulfilled_at" TEXT,
  "thank_you" TEXT,
  "contributed_units" INTEGER NOT NULL DEFAULT 0,
  "created_at" TEXT NOT NULL,
  "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_request_items" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "request_id" INTEGER NOT NULL,
  "name" TEXT NOT NULL,
  "quantity" INTEGER NOT NULL DEFAULT 1,
  "unit" TEXT,
  "notes" TEXT,
  "created_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "emergency_deliveries" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "event_id" INTEGER,
  "request_id" INTEGER,
  "escalation_level" INTEGER NOT NULL DEFAULT 0,
  "layer" TEXT NOT NULL DEFAULT 'contacts',
  "channel" TEXT NOT NULL DEFAULT 'in_app',
  "recipient_user_id" INTEGER,
  "recipient_label" TEXT NOT NULL DEFAULT '',
  "recipient_phone" TEXT,
  "status" TEXT NOT NULL DEFAULT 'sent',
  "detail" TEXT,
  "payload" TEXT,
  "created_at" TEXT NOT NULL
);

-- ---------------------------------------------------------------------
-- The directory of the working numbers of the area: the ambulances, the
-- hospitals, the police divisions and the fire stations that answer.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_directory" (
  "id"                INTEGER PRIMARY KEY AUTOINCREMENT,
  "name"              TEXT NOT NULL,
  "kind"              TEXT NOT NULL DEFAULT 'ambulance',
  "phone"             TEXT NOT NULL,
  "whatsapp"          TEXT,
  "area"              TEXT,
  "ward_id"           INTEGER,
  "lga_id"            INTEGER,
  "state_id"          INTEGER,
  "address"           TEXT,
  "notes"             TEXT,
  "last_verified_at"  TEXT,
  "is_active"         INTEGER NOT NULL DEFAULT 1,
  "report_count"      INTEGER NOT NULL DEFAULT 0,
  "created_at"        TEXT NOT NULL,
  "updated_at"        TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_directory_area" ON "emergency_directory" ("area");
CREATE INDEX IF NOT EXISTS "ix_emergency_directory_kind" ON "emergency_directory" ("kind");
CREATE INDEX IF NOT EXISTS "ix_emergency_directory_active" ON "emergency_directory" ("is_active");

-- ---------------------------------------------------------------------
-- The reports that keep the directory honest.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_directory_reports" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "directory_id"  INTEGER NOT NULL,
  "user_id"       INTEGER,
  "reason"        TEXT NOT NULL DEFAULT '',
  "created_at"    TEXT NOT NULL,
  CONSTRAINT "fk_edr_directory" FOREIGN KEY ("directory_id") REFERENCES "emergency_directory" ("id") ON DELETE CASCADE,
  CONSTRAINT "fk_edr_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "ix_emergency_directory_reports_entry" ON "emergency_directory_reports" ("directory_id");

-- ---------------------------------------------------------------------
-- The brake an administrator can put on one member.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "emergency_restrictions" (
  "id"          INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"     INTEGER NOT NULL,
  "is_active"   INTEGER NOT NULL DEFAULT 1,
  "reason"      TEXT NOT NULL DEFAULT '',
  "created_by"  INTEGER,
  "created_at"  TEXT NOT NULL,
  "updated_at"  TEXT NOT NULL,
  CONSTRAINT "uq_emergency_restrictions_user" UNIQUE ("user_id"),
  CONSTRAINT "fk_emergency_restrictions_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- The browser push subscriptions.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS "push_subscriptions" (
  "id"            INTEGER PRIMARY KEY AUTOINCREMENT,
  "user_id"       INTEGER NOT NULL,
  "endpoint"      TEXT NOT NULL,
  "p256dh"        TEXT NOT NULL,
  "auth"          TEXT NOT NULL,
  "platform"      TEXT NOT NULL DEFAULT 'web',
  "user_agent"    TEXT,
  "is_active"     INTEGER NOT NULL DEFAULT 1,
  "failure_count" INTEGER NOT NULL DEFAULT 0,
  "last_seen_at"  TEXT,
  "created_at"    TEXT NOT NULL,
  "updated_at"    TEXT NOT NULL,
  CONSTRAINT "fk_ps_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS "uq_push_subscriptions_endpoint" ON "push_subscriptions" ("endpoint");
CREATE INDEX IF NOT EXISTS "ix_push_subscriptions_user" ON "push_subscriptions" ("user_id", "is_active");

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

CREATE UNIQUE INDEX IF NOT EXISTS "uq_schema_migrations_name" ON "schema_migrations" (`name`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_users_email" ON "users" (`email`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_users_phone" ON "users" (`phone`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_users_username" ON "users" (`username`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_users_referral_code" ON "users" (`referral_code`);
CREATE INDEX IF NOT EXISTS "ix_users_status" ON "users" (`status`);
CREATE INDEX IF NOT EXISTS "ix_users_referrer" ON "users" (`referrer_id`);
CREATE INDEX IF NOT EXISTS "ix_users_created" ON "users" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_profiles_display_name" ON "profiles" (`display_name`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_sessions_refresh" ON "sessions" (`refresh_token_hash`);
CREATE INDEX IF NOT EXISTS "ix_sessions_user" ON "sessions" (`user_id`, `revoked_at`);
CREATE INDEX IF NOT EXISTS "ix_sessions_expires" ON "sessions" (`expires_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_password_resets_token" ON "password_resets" (`token_hash`);
CREATE INDEX IF NOT EXISTS "ix_password_resets_user" ON "password_resets" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_password_resets_expires" ON "password_resets" (`expires_at`);
CREATE INDEX IF NOT EXISTS "ix_verification_lookup" ON "verification_codes" (`destination`, `purpose`, `expires_at`);
CREATE INDEX IF NOT EXISTS "ix_verification_user" ON "verification_codes" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_contacts_pair" ON "contacts" (`owner_id`, `contact_id`);
CREATE INDEX IF NOT EXISTS "ix_contacts_contact" ON "contacts" (`contact_id`);
CREATE INDEX IF NOT EXISTS "ix_user_blocks_blocked" ON "user_blocks" (`blocked_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_feature_flags_key" ON "feature_flags" (`flag_key`);
CREATE INDEX IF NOT EXISTS "ix_feature_flags_category" ON "feature_flags" (`category`);
CREATE INDEX IF NOT EXISTS "ix_feature_flag_users_user" ON "feature_flag_users" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_feature_flag_groups_group" ON "feature_flag_groups" (`group_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_feature_overrides" ON "user_feature_overrides" (`user_id`, `flag_id`);
CREATE INDEX IF NOT EXISTS "ix_user_feature_overrides_flag" ON "user_feature_overrides" (`flag_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_settings_key" ON "settings" (`setting_key`);
CREATE INDEX IF NOT EXISTS "ix_settings_category" ON "settings" (`category`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_setting_user_values" ON "setting_user_values" (`setting_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_setting_user_values_user" ON "setting_user_values" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_setting_group_values" ON "setting_group_values" (`setting_id`, `group_id`);
CREATE INDEX IF NOT EXISTS "ix_setting_group_values_group" ON "setting_group_values" (`group_id`);
CREATE INDEX IF NOT EXISTS "ix_settings_history_key" ON "settings_history" (`setting_key`, `id`);
CREATE INDEX IF NOT EXISTS "ix_conversations_activity" ON "conversations" (`last_activity_at`);
CREATE INDEX IF NOT EXISTS "ix_conversations_type" ON "conversations" (`type`);
CREATE INDEX IF NOT EXISTS "ix_conversations_owner" ON "conversations" (`owner_id`);
CREATE INDEX IF NOT EXISTS "ix_conversations_group" ON "conversations" (`group_id`);
CREATE INDEX IF NOT EXISTS "ix_conversations_created_by" ON "conversations" (`created_by`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_conversation_members" ON "conversation_members" (`conversation_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_conversation_members_user" ON "conversation_members" (`user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_conversation_members_conv" ON "conversation_members" (`conversation_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_messages_conversation" ON "messages" (`conversation_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_messages_sender" ON "messages" (`sender_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_messages_created" ON "messages" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_messages_origin" ON "messages" (`origin_id`);
CREATE INDEX IF NOT EXISTS "ix_messages_reply" ON "messages" (`reply_to_id`);
-- One key, one message: the index that makes the retry of an offline
-- send safe. MySQL and MariaDB treat every NULL as different from every
-- other NULL, so the rows of the browser client - which send no key -
-- never collide with each other.
CREATE UNIQUE INDEX IF NOT EXISTS "ux_messages_client_msg_id" ON "messages" (`sender_id`, `client_msg_id`);
CREATE INDEX IF NOT EXISTS "ft_messages_body" ON "messages" (`body`);
CREATE INDEX IF NOT EXISTS "ix_message_media_message" ON "message_media" (`message_id`);
CREATE INDEX IF NOT EXISTS "ix_message_media_media" ON "message_media" (`media_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_message_receipts" ON "message_receipts" (`message_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_message_receipts_user" ON "message_receipts" (`user_id`, `message_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_message_stars" ON "message_stars" (`message_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_message_stars_user" ON "message_stars" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_message_drafts" ON "message_drafts" (`user_id`, `conversation_id`);
CREATE INDEX IF NOT EXISTS "ix_scheduled_messages_due" ON "scheduled_messages" (`status`, `send_at`);
CREATE INDEX IF NOT EXISTS "ix_scheduled_messages_user" ON "scheduled_messages" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_media_owner" ON "media" (`owner_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_media_sha256" ON "media" (`sha256`);
CREATE INDEX IF NOT EXISTS "ix_media_origin" ON "media" (`origin_id`);
CREATE INDEX IF NOT EXISTS "ix_media_created" ON "media" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_groups_owner" ON "groups" (`owner_id`);
CREATE INDEX IF NOT EXISTS "ix_groups_premium" ON "groups" (`is_premium`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_group_members" ON "group_members" (`group_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_group_members_user" ON "group_members" (`user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_group_members_group" ON "group_members" (`group_id`, `status`, `role`);
CREATE INDEX IF NOT EXISTS "ix_subgroups_group" ON "subgroups" (`group_id`);
CREATE INDEX IF NOT EXISTS "ix_subgroups_parent" ON "subgroups" (`parent_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_subgroup_members" ON "subgroup_members" (`subgroup_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_subgroup_members_user" ON "subgroup_members" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_group_media_group" ON "group_media" (`group_id`);
CREATE INDEX IF NOT EXISTS "ix_group_media_media" ON "group_media" (`media_id`);
CREATE INDEX IF NOT EXISTS "ix_group_podcasts_group" ON "group_podcasts" (`group_id`, `published_at`);
CREATE INDEX IF NOT EXISTS "ix_group_announcements_group" ON "group_announcements" (`group_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_broadcasts_sender" ON "broadcasts" (`sender_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_broadcast_recipients" ON "broadcast_recipients" (`broadcast_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_broadcast_recipients_user" ON "broadcast_recipients" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_statuses_user" ON "statuses" (`user_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_statuses_expires" ON "statuses" (`expires_at`);
CREATE INDEX IF NOT EXISTS "ix_statuses_group" ON "statuses" (`story_group_id`, `sequence_number`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_views" ON "status_views" (`status_id`, `viewer_id`);
CREATE INDEX IF NOT EXISTS "ix_status_views_viewer" ON "status_views" (`viewer_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_mutes" ON "status_mutes" (`user_id`, `target_user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_media" ON "status_media" (`status_id`, `position`);
CREATE INDEX IF NOT EXISTS "ix_status_media_status" ON "status_media" (`status_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_reaction" ON "status_reactions" (`status_id`, `user_id`, `emoji`);
CREATE INDEX IF NOT EXISTS "ix_status_reactions_status" ON "status_reactions" (`status_id`);
CREATE INDEX IF NOT EXISTS "ix_status_reactions_user" ON "status_reactions" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_status_replies_status" ON "status_replies" (`status_id`);
CREATE INDEX IF NOT EXISTS "ix_status_replies_reply_to" ON "status_replies" (`reply_to_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_mention" ON "status_mentions" (`status_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_status_mentions_status" ON "status_mentions" (`status_id`);
CREATE INDEX IF NOT EXISTS "ix_status_mentions_user" ON "status_mentions" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_privacy_user" ON "status_privacy_settings" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_status_privacy_list" ON "status_privacy_lists" (`user_id`, `list_type`, `target_user_id`);
CREATE INDEX IF NOT EXISTS "ix_status_privacy_lists_user" ON "status_privacy_lists" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_status_privacy_lists_target" ON "status_privacy_lists" (`target_user_id`);
CREATE INDEX IF NOT EXISTS "ix_status_reports_status" ON "status_reports" (`status_id`);
CREATE INDEX IF NOT EXISTS "ix_status_reports_reporter" ON "status_reports" (`reporter_id`);
CREATE INDEX IF NOT EXISTS "ix_status_reports_status_col" ON "status_reports" (`status`);
CREATE INDEX IF NOT EXISTS "ix_posts_author" ON "posts" (`author_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_posts_created" ON "posts" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_posts_visibility" ON "posts" (`visibility`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_post_media_post" ON "post_media" (`post_id`);
CREATE INDEX IF NOT EXISTS "ix_post_media_media" ON "post_media" (`media_id`);
CREATE INDEX IF NOT EXISTS "ix_comments_post" ON "comments" (`post_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_comments_parent" ON "comments" (`parent_id`);
CREATE INDEX IF NOT EXISTS "ix_comments_author" ON "comments" (`author_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_reactions" ON "reactions" (`target_type`, `target_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_reactions_target" ON "reactions" (`target_type`, `target_id`);
CREATE INDEX IF NOT EXISTS "ix_reactions_user" ON "reactions" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_rooms_code" ON "rooms" (`room_code`);
CREATE INDEX IF NOT EXISTS "ix_rooms_status" ON "rooms" (`status`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_rooms_owner" ON "rooms" (`owner_id`);
CREATE INDEX IF NOT EXISTS "ix_rooms_participant" ON "rooms" (`participant_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_room_participants" ON "room_participants" (`room_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_room_participants_user" ON "room_participants" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_signals_room" ON "signals" (`room_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_signals_to_user" ON "signals" (`to_user_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_signals_expires" ON "signals" (`expires_at`);
CREATE INDEX IF NOT EXISTS "ix_call_logs_caller" ON "call_logs" (`caller_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_call_logs_callee" ON "call_logs" (`callee_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_call_logs_room" ON "call_logs" (`room_id`);
CREATE INDEX IF NOT EXISTS "ix_call_logs_created" ON "call_logs" (`created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_origin_records_hash" ON "origin_records" (`content_hash`);
CREATE INDEX IF NOT EXISTS "ix_origin_records_sender" ON "origin_records" (`first_sender_id`);
CREATE INDEX IF NOT EXISTS "ix_origin_records_created" ON "origin_records" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_content_fingerprints_origin" ON "content_fingerprints" (`origin_id`);
CREATE INDEX IF NOT EXISTS "ix_content_fingerprints_kind" ON "content_fingerprints" (`kind`, `fingerprint`);
CREATE INDEX IF NOT EXISTS "ix_origin_links_origin" ON "origin_links" (`origin_id`);
CREATE INDEX IF NOT EXISTS "ix_origin_links_message" ON "origin_links" (`message_id`);
CREATE INDEX IF NOT EXISTS "ix_origin_links_post" ON "origin_links" (`post_id`);
CREATE INDEX IF NOT EXISTS "ix_disputes_origin" ON "disputes" (`origin_id`);
CREATE INDEX IF NOT EXISTS "ix_disputes_claimant" ON "disputes" (`claimant_id`);
CREATE INDEX IF NOT EXISTS "ix_disputes_status" ON "disputes" (`status`, `created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_quote_links_message" ON "quote_links" (`message_id`);
CREATE INDEX IF NOT EXISTS "ix_quote_links_original" ON "quote_links" (`original_message_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_wallets_user" ON "wallets" (`user_id`, `currency`);
CREATE INDEX IF NOT EXISTS "ix_wallets_balance" ON "wallets" (`balance_units`);
CREATE INDEX IF NOT EXISTS "ix_ledger_txn" ON "ledger_entries" (`txn_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_user" ON "ledger_entries" (`user_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_reference" ON "ledger_entries" (`reference_type`, `reference_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_created" ON "ledger_entries" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_coin_packages_active" ON "coin_packages" (`is_active`, `sort_order`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_payments_provider_ref" ON "payments" (`provider`, `provider_reference`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_payments_idempotency" ON "payments" (`idempotency_key`);
CREATE INDEX IF NOT EXISTS "ix_payments_user" ON "payments" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_payments_status" ON "payments" (`status`);
CREATE INDEX IF NOT EXISTS "ix_payment_requests_user" ON "payment_requests" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_payment_requests_status" ON "payment_requests" (`status`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_txn" ON "ledger_commissions" (`txn_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_reference" ON "ledger_commissions" (`reference_type`, `reference_id`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_sale" ON "ledger_commissions" (`sale_type`);
CREATE INDEX IF NOT EXISTS "ix_ledger_commissions_created" ON "ledger_commissions" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_withdrawals_user" ON "withdrawals" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_withdrawals_status" ON "withdrawals" (`status`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_commission_rules_lookup" ON "commission_rules" (`sale_type`, `scope`, `is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_referrals_referee" ON "referrals" (`referee_id`);
CREATE INDEX IF NOT EXISTS "ix_referrals_referrer" ON "referrals" (`referrer_id`);
CREATE INDEX IF NOT EXISTS "ix_referral_earnings_referral" ON "referral_earnings" (`referral_id`);
CREATE INDEX IF NOT EXISTS "ix_trade_requests_sender" ON "trade_requests" (`sender_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_trade_requests_receiver" ON "trade_requests" (`receiver_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_trade_requests_status" ON "trade_requests" (`status`);
CREATE INDEX IF NOT EXISTS "ix_premium_items_creator" ON "premium_items" (`creator_id`);
CREATE INDEX IF NOT EXISTS "ix_premium_items_ref" ON "premium_items" (`item_type`, `ref_id`);
CREATE INDEX IF NOT EXISTS "ix_premium_items_bundle" ON "premium_items" (`bundle_key`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_unlocks_user_item" ON "unlocks" (`user_id`, `premium_item_id`);
CREATE INDEX IF NOT EXISTS "ix_unlocks_item" ON "unlocks" (`premium_item_id`);
CREATE INDEX IF NOT EXISTS "ix_premium_purchases_user" ON "premium_purchases" (`user_id`, `created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_subscription_plans_key" ON "subscription_plans" (`plan_key`);
CREATE INDEX IF NOT EXISTS "ix_user_subscriptions_user" ON "user_subscriptions" (`user_id`, `status`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_report_categories_key" ON "report_categories" (`cat_key`);
CREATE INDEX IF NOT EXISTS "ix_reports_queue" ON "reports" (`status`, `priority`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_reports_target" ON "reports" (`target_type`, `target_id`);
CREATE INDEX IF NOT EXISTS "ix_reports_reporter" ON "reports" (`reporter_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_reports_reported_user" ON "reports" (`reported_user_id`);
CREATE INDEX IF NOT EXISTS "ix_report_actions_report" ON "report_actions" (`report_id`);
CREATE INDEX IF NOT EXISTS "ix_report_actions_admin" ON "report_actions" (`admin_id`);
CREATE INDEX IF NOT EXISTS "ix_appeals_status" ON "appeals" (`status`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_appeals_user" ON "appeals" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_follows_pair" ON "follows" (`follower_id`, `followee_id`);
CREATE INDEX IF NOT EXISTS "ix_follows_followee" ON "follows" (`followee_id`);
CREATE INDEX IF NOT EXISTS "ix_follows_follower" ON "follows" (`follower_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_badges" ON "user_badges" (`user_id`, `badge_key`);
CREATE INDEX IF NOT EXISTS "ix_user_badges_user" ON "user_badges" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_user" ON "user_verifications" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_identity" ON "user_verifications" (`identity_fingerprint`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_phone" ON "user_verifications" (`phone_fingerprint`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_verifications_email" ON "user_verifications" (`email_fingerprint`);
CREATE INDEX IF NOT EXISTS "ix_user_verifications_status" ON "user_verifications" (`status`);
CREATE INDEX IF NOT EXISTS "ix_user_verifications_user" ON "user_verifications" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_user_verifications_provider" ON "user_verifications" (`provider`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_identity_registry_fingerprint" ON "identity_registry" (`identity_fingerprint`);
CREATE INDEX IF NOT EXISTS "ix_identity_registry_owner" ON "identity_registry" (`owning_user_id`);
CREATE INDEX IF NOT EXISTS "ix_identity_registry_verification" ON "identity_registry" (`verification_id`);
CREATE INDEX IF NOT EXISTS "ix_verification_audit_user" ON "verification_audit_logs" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_verification_audit_action" ON "verification_audit_logs" (`action`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_verification_audit_actor" ON "verification_audit_logs" (`actor_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_provider_configurations_key" ON "provider_configurations" (`provider_key`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_link_previews_hash" ON "link_previews" (`url_hash`);
CREATE INDEX IF NOT EXISTS "ix_link_previews_created" ON "link_previews" (`created_at`);
CREATE INDEX IF NOT EXISTS "ix_notifications_user" ON "notifications" (`user_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_notifications_unread" ON "notifications" (`user_id`, `read_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_device_tokens_token" ON "device_tokens" (`token`);
CREATE INDEX IF NOT EXISTS "ix_device_tokens_user" ON "device_tokens" (`user_id`, `is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_encryption_keys_device" ON "encryption_keys" (`user_id`, `device_id`);
CREATE INDEX IF NOT EXISTS "ix_encryption_keys_user" ON "encryption_keys" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_device_keys_device" ON "device_keys" (`user_id`, `device_id`);
CREATE INDEX IF NOT EXISTS "ix_device_keys_user" ON "device_keys" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_encrypted_key_backups_user" ON "encrypted_key_backups" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_page_versions" ON "page_versions" (`page_key`, `version`);
CREATE INDEX IF NOT EXISTS "ix_page_versions_page" ON "page_versions" (`page_key`, `id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_page_acceptances" ON "page_acceptances" (`user_id`, `page_key`, `version`);
CREATE INDEX IF NOT EXISTS "ix_page_acceptances_user" ON "page_acceptances" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_help_articles_slug" ON "help_articles" (`slug`);
CREATE INDEX IF NOT EXISTS "ix_help_articles_category" ON "help_articles" (`category`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_languages_code" ON "languages" (`code`);
CREATE INDEX IF NOT EXISTS "ix_announcements_active" ON "announcements" (`is_active`, `starts_at`);
CREATE INDEX IF NOT EXISTS "ix_audit_actor" ON "audit_log" (`actor_id`, `id`);
CREATE INDEX IF NOT EXISTS "ix_audit_action" ON "audit_log" (`action`, `id`);
CREATE INDEX IF NOT EXISTS "ix_audit_target" ON "audit_log" (`target_type`, `target_id`);
CREATE INDEX IF NOT EXISTS "ix_job_queue_due" ON "job_queue" (`status`, `run_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_analytics_daily" ON "analytics_daily" (`metric_date`, `metric_key`, `dimension`, `dimension_value`);
CREATE INDEX IF NOT EXISTS "ix_analytics_daily_key" ON "analytics_daily" (`metric_key`, `metric_date`);
CREATE INDEX IF NOT EXISTS "ix_host_metrics" ON "host_metrics" (`metric`, `recorded_at`);
CREATE INDEX IF NOT EXISTS "ix_slow_queries_time" ON "slow_queries" (`captured_at`);
CREATE INDEX IF NOT EXISTS "ix_data_requests_user" ON "data_requests" (`user_id`, `request_type`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_countries_code" ON "countries" (`code`);
CREATE INDEX IF NOT EXISTS "ix_countries_active" ON "countries" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_states_code" ON "states" (`code`);
CREATE INDEX IF NOT EXISTS "ix_states_country" ON "states" (`country_id`);
CREATE INDEX IF NOT EXISTS "ix_states_active" ON "states" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_lgas_code" ON "lgas" (`code`);
CREATE INDEX IF NOT EXISTS "ix_lgas_state" ON "lgas" (`state_id`);
CREATE INDEX IF NOT EXISTS "ix_lgas_active" ON "lgas" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_wards_code" ON "wards" (`code`);
CREATE INDEX IF NOT EXISTS "ix_wards_lga" ON "wards" (`lga_id`);
CREATE INDEX IF NOT EXISTS "ix_wards_active" ON "wards" (`is_active`);
CREATE INDEX IF NOT EXISTS "ix_community_units_ward" ON "community_units" (`ward_id`);
CREATE INDEX IF NOT EXISTS "ix_community_units_status" ON "community_units" (`status`);
CREATE INDEX IF NOT EXISTS "ix_community_units_requested_by" ON "community_units" (`requested_by`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_geographic_areas_code" ON "geographic_areas" (`code`);
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_parent" ON "geographic_areas" (`parent_id`);
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_type" ON "geographic_areas" (`type`);
CREATE INDEX IF NOT EXISTS "ix_geographic_areas_active" ON "geographic_areas" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_jurisdictions_current" ON "user_jurisdictions" (`user_id`, `is_current`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_user" ON "user_jurisdictions" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_state" ON "user_jurisdictions" (`state_id`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_lga" ON "user_jurisdictions" (`lga_id`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_ward" ON "user_jurisdictions" (`ward_id`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_community_unit" ON "user_jurisdictions" (`community_unit_id`);
CREATE INDEX IF NOT EXISTS "ix_user_jurisdictions_current_period" ON "user_jurisdictions" (`is_current`, `effective_from`, `effective_to`);
CREATE INDEX IF NOT EXISTS "ix_address_history_user" ON "address_history" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_address_history_period" ON "address_history" (`effective_from`, `effective_to`);
CREATE INDEX IF NOT EXISTS "ix_relocation_requests_user" ON "relocation_requests" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_relocation_requests_status" ON "relocation_requests" (`status`);
CREATE INDEX IF NOT EXISTS "ix_relocation_requests_to_ward" ON "relocation_requests" (`to_ward_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_communities_code" ON "communities" (`code`);
CREATE INDEX IF NOT EXISTS "ix_communities_lga" ON "communities" (`lga_id`);
CREATE INDEX IF NOT EXISTS "ix_communities_active" ON "communities" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_jurisdiction_user" ON "jurisdiction_assignments" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_state" ON "jurisdiction_assignments" (`state_id`);
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_lga" ON "jurisdiction_assignments" (`lga_id`);
CREATE INDEX IF NOT EXISTS "ix_jurisdiction_community" ON "jurisdiction_assignments" (`community_id`);
CREATE INDEX IF NOT EXISTS "ix_ufp_user" ON "user_flag_petitions" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_ufp_status" ON "user_flag_petitions" (`status`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_roles_key" ON "roles" (`key`);
CREATE INDEX IF NOT EXISTS "ix_roles_scope" ON "roles" (`scope_level`);
CREATE INDEX IF NOT EXISTS "ix_roles_active" ON "roles" (`is_active`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_permissions_key" ON "permissions" (`key`);
CREATE INDEX IF NOT EXISTS "ix_permissions_category" ON "permissions" (`category`);
CREATE INDEX IF NOT EXISTS "ix_permissions_scope" ON "permissions" (`scope_level`);
CREATE INDEX IF NOT EXISTS "ix_permissions_active" ON "permissions" (`is_active`);
CREATE INDEX IF NOT EXISTS "ix_role_permissions_permission" ON "role_permissions" (`permission_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_user_roles" ON "user_roles" (`user_id`, `role_id`, `scope_type`, `scope_id`);
CREATE INDEX IF NOT EXISTS "ix_user_roles_user" ON "user_roles" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_user_roles_role" ON "user_roles" (`role_id`);
CREATE INDEX IF NOT EXISTS "ix_user_roles_scope" ON "user_roles" (`scope_type`, `scope_id`);
CREATE INDEX IF NOT EXISTS "ix_user_disputes_status" ON "user_disputes" (`status`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_user_disputes_complainant" ON "user_disputes" (`complainant_id`);
CREATE INDEX IF NOT EXISTS "ix_user_disputes_respondent" ON "user_disputes" (`respondent_id`);
CREATE INDEX IF NOT EXISTS "ix_user_disputes_ward" ON "user_disputes" (`ward_id`);
CREATE INDEX IF NOT EXISTS "ix_user_disputes_state" ON "user_disputes" (`state_id`);
CREATE INDEX IF NOT EXISTS "ix_de_dispute" ON "dispute_escalations" (`dispute_id`);
CREATE INDEX IF NOT EXISTS "ix_de_escalated_by" ON "dispute_escalations" (`escalated_by`);
CREATE INDEX IF NOT EXISTS "ix_sanctions_user" ON "sanctions" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_sanctions_type" ON "sanctions" (`type`);
CREATE INDEX IF NOT EXISTS "ix_sanctions_expires" ON "sanctions" (`expires_at`);
CREATE INDEX IF NOT EXISTS "ix_sanctions_scope" ON "sanctions" (`scope_type`, `scope_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_group_memberships" ON "group_memberships" (`group_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_group_memberships_user" ON "group_memberships" (`user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_group_memberships_group" ON "group_memberships" (`group_id`, `status`, `role`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_subgroup_memberships" ON "subgroup_memberships" (`subgroup_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_subgroup_memberships_user" ON "subgroup_memberships" (`user_id`, `status`);
CREATE INDEX IF NOT EXISTS "ix_subgroup_memberships_subgroup" ON "subgroup_memberships" (`subgroup_id`, `status`, `role`);
CREATE INDEX IF NOT EXISTS "ix_community_statuses_publisher" ON "community_statuses" (`publisher_type`, `publisher_id`);
CREATE INDEX IF NOT EXISTS "ix_community_statuses_jurisdiction" ON "community_statuses" (`jurisdiction_level`, `jurisdiction_id`);
CREATE INDEX IF NOT EXISTS "ix_community_statuses_active" ON "community_statuses" (`is_active`, `expires_at`);
CREATE INDEX IF NOT EXISTS "ix_community_statuses_created" ON "community_statuses" (`created_at`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_community_status_views" ON "community_status_views" (`status_id`, `viewer_id`);
CREATE INDEX IF NOT EXISTS "ix_community_status_views_status" ON "community_status_views" (`status_id`);
CREATE INDEX IF NOT EXISTS "ix_community_status_views_viewer" ON "community_status_views" (`viewer_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_organizations_slug" ON "organizations" (`slug`);
CREATE INDEX IF NOT EXISTS "ix_organizations_verified" ON "organizations" (`verified`);
CREATE INDEX IF NOT EXISTS "ix_organizations_state" ON "organizations" (`state_id`);
CREATE INDEX IF NOT EXISTS "ix_organizations_lga" ON "organizations" (`lga_id`);
CREATE INDEX IF NOT EXISTS "ix_organizations_ward" ON "organizations" (`ward_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_organization_members" ON "organization_members" (`organization_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_organization_members_user" ON "organization_members" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_organization_members_org" ON "organization_members" (`organization_id`);
CREATE INDEX IF NOT EXISTS "ix_user_presence_status" ON "user_presence" (`status`);
CREATE INDEX IF NOT EXISTS "ix_user_presence_updated" ON "user_presence" (`updated_at`);
CREATE INDEX IF NOT EXISTS "ix_blocked_users_blocked" ON "blocked_users" (`blocked_id`);
CREATE INDEX IF NOT EXISTS "ix_calls_caller" ON "calls" (`caller_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_calls_callee" ON "calls" (`callee_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_calls_conversation" ON "calls" (`conversation_id`);
CREATE INDEX IF NOT EXISTS "ix_calls_status" ON "calls" (`status`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_call_participants" ON "call_participants" (`call_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_call_participants_call" ON "call_participants" (`call_id`);
CREATE INDEX IF NOT EXISTS "ix_call_participants_user" ON "call_participants" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_message_reports_status" ON "message_reports" (`status`, `priority`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_message_reports_message" ON "message_reports" (`message_id`);
CREATE INDEX IF NOT EXISTS "ix_message_reports_conversation" ON "message_reports" (`conversation_id`);
CREATE INDEX IF NOT EXISTS "ix_message_reports_reporter" ON "message_reports" (`reporter_id`);
CREATE INDEX IF NOT EXISTS "ix_message_reports_jurisdiction" ON "message_reports" (`jurisdiction_level`, `jurisdiction_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_event_types_key" ON "emergency_event_types" (`type_key`);
CREATE INDEX IF NOT EXISTS "ix_emergency_event_types_active" ON "emergency_event_types" (`is_active`);
CREATE INDEX IF NOT EXISTS "ix_emergency_events_user" ON "emergency_events" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_emergency_events_status" ON "emergency_events" (`status`);
CREATE INDEX IF NOT EXISTS "ix_emergency_events_type" ON "emergency_events" (`event_type`);
CREATE INDEX IF NOT EXISTS "ix_emergency_events_location" ON "emergency_events" (`ward_id`, `lga_id`, `state_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_events_escalation" ON "emergency_events" (`escalation_level`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_user" ON "emergency_contacts" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_category" ON "emergency_contacts" (`category`);
CREATE INDEX IF NOT EXISTS "ix_emergency_contacts_priority" ON "emergency_contacts" (`priority`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_acknowledgements" ON "emergency_acknowledgements" (`event_id`, `user_id`, `ack_type`);
CREATE INDEX IF NOT EXISTS "ix_emergency_acknowledgements_event" ON "emergency_acknowledgements" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_acknowledgements_user" ON "emergency_acknowledgements" (`user_id`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_responders" ON "emergency_responders" (`event_id`, `user_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_event" ON "emergency_responders" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_user" ON "emergency_responders" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_responders_status" ON "emergency_responders" (`status`);
CREATE INDEX IF NOT EXISTS "ix_emergency_location_history_event" ON "emergency_location_history" (`event_id`, `recorded_at`);
CREATE INDEX IF NOT EXISTS "ix_emergency_audio_streams_event" ON "emergency_audio_streams" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_audio_streams_active" ON "emergency_audio_streams" (`is_active`);
CREATE INDEX IF NOT EXISTS "ix_emergency_evidence_event" ON "emergency_evidence" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_evidence_user" ON "emergency_evidence" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_escalations_event" ON "emergency_escalations" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_escalations_level" ON "emergency_escalations" (`escalation_level`);
CREATE UNIQUE INDEX IF NOT EXISTS "uq_emergency_volunteers_user" ON "emergency_volunteers" (`user_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_type" ON "emergency_volunteers" (`volunteer_type`);
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_active" ON "emergency_volunteers" (`is_active`, `is_verified`);
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_reputation" ON "emergency_volunteers" (`reputation_score`);
CREATE INDEX IF NOT EXISTS "ix_emergency_requests_user" ON "emergency_requests" (`user_id`, `created_at`);
CREATE INDEX IF NOT EXISTS "ix_emergency_requests_status" ON "emergency_requests" (`status`);
CREATE INDEX IF NOT EXISTS "ix_emergency_requests_category" ON "emergency_requests" (`category`);
CREATE INDEX IF NOT EXISTS "ix_emergency_request_items_request" ON "emergency_request_items" (`request_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_event" ON "emergency_deliveries" (`event_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_request" ON "emergency_deliveries" (`request_id`);
CREATE INDEX IF NOT EXISTS "ix_emergency_volunteers_geo" ON "emergency_volunteers" (`latitude`, `longitude`);
CREATE INDEX IF NOT EXISTS "ix_emergency_deliveries_level" ON "emergency_deliveries" (`escalation_level`);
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
