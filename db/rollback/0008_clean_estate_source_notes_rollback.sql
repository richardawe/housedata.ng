-- ---------------------------------------------------------------------
-- Rollback for db/migrations/0008_clean_estate_source_notes.sql.
--
-- Puts each seed estate's original note back from source_note_internal,
-- then drops that column. Only rows that 0008 filled (source = 'seed' and
-- source_note_internal set) are restored; nothing else is touched.
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0008_clean_estate_source_notes_rollback.sql
--
-- Kept outside db/migrations/ on purpose, so tooling (and the test
-- suite) that applies "every file in db/migrations" never runs it.
-- ---------------------------------------------------------------------

BEGIN;

UPDATE estates
   SET source_note = source_note_internal
 WHERE source = 'seed'
   AND source_note_internal IS NOT NULL;

ALTER TABLE estates DROP COLUMN source_note_internal;

COMMIT;
