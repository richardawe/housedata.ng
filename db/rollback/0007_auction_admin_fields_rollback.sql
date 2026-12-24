-- ---------------------------------------------------------------------
-- Rollback for db/migrations/0007_auction_admin_fields.sql.
--
-- Drops only the columns 0007 added to auction_events (their CHECK
-- constraints and the created_by foreign key go with them). The schema
-- returns exactly to the Phase 1 (0006) schema. Auction events and lots
-- already entered are kept; only the admin-only contacts, review flags,
-- private terms, original status, notes and created_by values are lost.
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0007_auction_admin_fields_rollback.sql
-- ---------------------------------------------------------------------

BEGIN;

ALTER TABLE auction_events
  DROP COLUMN IF EXISTS contacts,
  DROP COLUMN IF EXISTS review_flags,
  DROP COLUMN IF EXISTS private_terms,
  DROP COLUMN IF EXISTS original_status,
  DROP COLUMN IF EXISTS admin_notes,
  DROP COLUMN IF EXISTS created_by;

COMMIT;
