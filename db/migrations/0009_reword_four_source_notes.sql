-- ---------------------------------------------------------------------
-- 0009: reword four seed estate source notes that still sounded internal
-- after 0008 ("as of sourcing", "in sourcing", "this likely means ...").
--
-- Updates estates.source_note for these four ids only, and only where
-- source = 'seed'. The facts are kept and nothing is added.
-- source_note_internal (the original research notes kept by 0008) is not
-- changed, and no other column is touched (the existing estates trigger
-- still stamps updated_at, as on any update).
--
-- Apply after 0008. Before-and-after list: db/source_notes_followup_0009.md
--
-- Run once, manually, at deploy (Richard approves first):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/migrations/0009_reword_four_source_notes.sql
--
-- Undo (puts back the 0008 cleaned text for these four):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0009_reword_four_source_notes_rollback.sql
-- ---------------------------------------------------------------------

BEGIN;

UPDATE estates AS e
   SET source_note = v.note
  FROM (VALUES
  ('kebbi-fha-pilot-500', 'Governor pledged compensation to landowners for this FHA pilot; land allocation still in progress. Source: state government reporting.'),
  ('ebonyi-centenary-city', 'Ground-breaking slated for early 2026 per state officials; not yet under construction. Source: public property listings.'),
  ('ed-nhp-egba-junction', 'Commissioned Apr 21, 2022; estate name not confirmed. Source: FMINO.'),
  ('pv-palmgrove-bayelsa', 'Listing describes it as a "government-approved" layout. Source: public property listings.')
  ) AS v(id, note)
 WHERE e.id = v.id
   AND e.source = 'seed';

COMMIT;
