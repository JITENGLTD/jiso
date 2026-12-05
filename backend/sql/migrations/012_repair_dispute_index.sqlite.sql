-- =====================================================================
--  Migration 012 (SQLite) - repair the index of the disputes
--  Migration 004 created the table of the disputes with a column
--  "community_id" and an index on it. The geographic hierarchy replaced
--  that column with "community_unit_id", and the base schema creates the
--  table with the new name, so the index was left pointing at a column
--  that does not exist.
--
--  SQLite keeps such an index without complaining, but every later
--  change of a table of the installation trips over it. The index is
--  dropped here. MySQL never had it: the index was part of the table
--  definition there, so it was never created on an installed server.
-- =====================================================================

DROP INDEX IF EXISTS "ix_user_disputes_community";
