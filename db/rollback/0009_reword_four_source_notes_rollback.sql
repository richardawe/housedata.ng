-- ---------------------------------------------------------------------
-- Rollback for db/migrations/0009_reword_four_source_notes.sql.
--
-- Puts back the 0008 cleaned text for the same four seed estates
-- (source = 'seed' only). source_note_internal and every other row and
-- column are untouched.
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0009_reword_four_source_notes_rollback.sql
--
-- Kept outside db/migrations/ on purpose, so tooling (and the test
-- suite) that applies "every file in db/migrations" never runs it.
-- ---------------------------------------------------------------------

BEGIN;

UPDATE estates AS e
   SET source_note = v.note
  FROM (VALUES
  ('kebbi-fha-pilot-500', 'Governor pledged compensation to landowners for this FHA pilot; land allocation still in progress as of sourcing. Source: state government reporting.'),
  ('ebonyi-centenary-city', 'Ground-breaking slated for early 2026 per state officials — not yet under construction as of sourcing. Source: public property listings.'),
  ('ed-nhp-egba-junction', 'Commissioned Apr 21, 2022; no confirmed proper estate name in sourcing. Source: FMINO.'),
  ('pv-palmgrove-bayelsa', 'Listing describes it as a "government-approved" layout; this likely means gazetted, not state-run. Source: public property listings.')
  ) AS v(id, note)
 WHERE e.id = v.id
   AND e.source = 'seed';

COMMIT;
