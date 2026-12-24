-- ---------------------------------------------------------------------
-- Rebuild Phase 2 (24 Dec 2026): auctions entered by hand.
--
-- Adds the few admin-only fields an auction event needs that 0006 does
-- not have. Every column is new and nullable or has a harmless default,
-- so existing rows (there are none yet) and Phase 1 code are unaffected.
--
-- Run once, manually, at deploy, AFTER 0006 (Richard approves first):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/migrations/0007_auction_admin_fields.sql
--
-- Undo (drops only these columns; the schema returns to Phase 1):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0007_auction_admin_fields_rollback.sql
--
-- auction_events.contacts       Contacts exactly as the notice gives them,
--                               one entry per section. ADMIN ONLY: public
--                               pages never show these (brief rule 2: a
--                               contact is not published as settled).
-- auction_events.review_flags   Problems a person must look at, e.g.
--                               {"code": "contact_conflict", "detail": "..."}.
--                               ADMIN ONLY.
-- auction_events.private_terms  Borrowers' or occupants' names that appear
--                               in the notice. Public pages replace each
--                               one with "[name removed]". ADMIN ONLY.
-- auction_events.original_status
--                               Whether the seller body's own copy of the
--                               notice was found ("Original not found" in
--                               the brief when only a notice site has it).
-- auction_events.admin_notes    Free text for admins. ADMIN ONLY.
-- auction_events.created_by     The admin who entered the event.
-- ---------------------------------------------------------------------

BEGIN;

ALTER TABLE auction_events
  ADD COLUMN contacts        jsonb NOT NULL DEFAULT '[]'::jsonb,
  ADD COLUMN review_flags    jsonb NOT NULL DEFAULT '[]'::jsonb,
  ADD COLUMN private_terms   jsonb NOT NULL DEFAULT '[]'::jsonb,
  ADD COLUMN original_status text NOT NULL DEFAULT 'not_checked',
  ADD COLUMN admin_notes     text,
  ADD COLUMN created_by      integer REFERENCES users(id) ON DELETE SET NULL,
  ADD CONSTRAINT auction_events_contacts_is_array CHECK (jsonb_typeof(contacts) = 'array'),
  ADD CONSTRAINT auction_events_review_flags_is_array CHECK (jsonb_typeof(review_flags) = 'array'),
  ADD CONSTRAINT auction_events_private_terms_is_array CHECK (jsonb_typeof(private_terms) = 'array'),
  ADD CONSTRAINT auction_events_original_status_check CHECK (original_status IN ('original_found', 'original_not_found', 'not_checked'));

COMMIT;
