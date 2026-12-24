-- ---------------------------------------------------------------------
-- Rollback for db/migrations/0006_rebuild_phase1_tables.sql.
--
-- Removes ONLY the tables and the one trigger function that 0006 added.
-- Every table from 0001-0005 (estates, users, leads, submissions, ...)
-- is left untouched. Any rows in the new tables are deleted with them,
-- so run this only before the later phases have stored real data.
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0006_rebuild_phase1_tables_rollback.sql
--
-- No CASCADE: if something outside this migration has started to depend
-- on one of these tables, the rollback stops with an error instead of
-- silently dropping that too.
--
-- Kept outside db/migrations/ on purpose, so tooling (and the test
-- suite) that applies "every file in db/migrations" never runs it.
-- ---------------------------------------------------------------------

BEGIN;

DROP TABLE media;
DROP TABLE price_history;
DROP TABLE payments;
DROP TABLE candidates;
DROP TABLE auction_lots;
DROP TABLE auction_events;
DROP TABLE listings;
DROP TABLE properties;
DROP TABLE agent_runs;
DROP TABLE source_documents;
DROP TABLE sources;
DROP FUNCTION housedata_touch_updated_at();

COMMIT;
