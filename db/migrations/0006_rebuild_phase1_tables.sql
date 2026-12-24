-- ---------------------------------------------------------------------
-- Rebuild Phase 1 (24 Dec 2026): tables for property listings, auctions,
-- sourcing agents, payments and price history.
--
-- Source: "Housedata.ng rebuild brief" (24 Dec 2026), "Data and
-- connections" section. Phase 1 only CREATES these tables — no code reads
-- or writes them yet. Later phases (auctions, paid listings, agents)
-- start using them.
--
-- Run once, manually, at deploy (Richard approves first):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/migrations/0006_rebuild_phase1_tables.sql
--
-- Undo (removes only what this file adds; no existing table is touched):
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/rollback/0006_rebuild_phase1_tables_rollback.sql
--
-- Rules carried over from the brief:
--   * Money is stored as integers in kobo (bigint), never as text, and
--     every amount has a currency column beside it (default 'NGN').
--   * Nothing here reuses the estates table for listings; a property
--     may LINK to an estate through properties.estate_id.
--   * Any field the source does not give stays NULL ("Not stated" on
--     the site). No column has a made-up default for a price, contact,
--     title status or photo.
--   * Listing and auction-lot status values are exactly the brief's
--     lists (written in snake_case).
-- ---------------------------------------------------------------------

BEGIN;

-- Shared trigger function: stamps updated_at on every UPDATE.
CREATE FUNCTION housedata_touch_updated_at() RETURNS trigger AS $$
BEGIN
  NEW.updated_at := now();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- ---------------------------------------------------------------------
-- sources: approved places the agents may check.
-- ---------------------------------------------------------------------
CREATE TABLE sources (
  id                serial PRIMARY KEY,
  name              text NOT NULL,
  address           text NOT NULL UNIQUE,
  kind              text NOT NULL CHECK (kind IN ('ndic', 'amcon', 'bank', 'court', 'auctioneer', 'notice_site', 'developer', 'estate_agent', 'partner_feed', 'other')),
  method            text NOT NULL CHECK (method IN ('web_page', 'pdf', 'feed', 'email', 'web_form', 'partner_file', 'manual')),
  terms_checked_on  date,
  robots_checked_on date,
  last_run_at       timestamptz,
  -- New sources start switched off; a person turns each one on after
  -- checking its terms and robots.txt.
  is_active         boolean NOT NULL DEFAULT false,
  notes             text,
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now(),
  CHECK (NOT is_active OR terms_checked_on IS NOT NULL)
);
CREATE TRIGGER sources_touch_updated_at BEFORE UPDATE ON sources
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- source_documents: saved copies of notices (page or PDF), with the
-- address and the time fetched.
-- ---------------------------------------------------------------------
CREATE TABLE source_documents (
  id            serial PRIMARY KEY,
  source_id     integer REFERENCES sources(id) ON DELETE RESTRICT,
  address       text NOT NULL,
  file_path     text,
  content_type  text,
  content_hash  text NOT NULL,
  byte_size     bigint CHECK (byte_size IS NULL OR byte_size >= 0),
  fetched_at    timestamptz NOT NULL,
  created_at    timestamptz NOT NULL DEFAULT now(),
  UNIQUE (address, content_hash)
);
CREATE INDEX source_documents_source_id_idx ON source_documents (source_id);

-- ---------------------------------------------------------------------
-- agent_runs: one row per agent per run (the daily run log).
-- ---------------------------------------------------------------------
CREATE TABLE agent_runs (
  id             serial PRIMARY KEY,
  agent          text NOT NULL CHECK (agent IN ('scout', 'extractor', 'checker', 'outreach', 'refresher', 'reporter')),
  started_at     timestamptz NOT NULL DEFAULT now(),
  ended_at       timestamptz,
  status         text NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'succeeded', 'partly_failed', 'failed')),
  counts         jsonb NOT NULL DEFAULT '{}'::jsonb,
  errors         jsonb NOT NULL DEFAULT '[]'::jsonb,
  -- Running cost in the smallest unit of cost_currency (kobo for NGN,
  -- cents for USD). Integer, never text.
  cost_minor     bigint CHECK (cost_minor IS NULL OR cost_minor >= 0),
  cost_currency  char(3) CHECK (cost_currency IS NULL OR cost_currency ~ '^[A-Z]{3}$'),
  CHECK (ended_at IS NULL OR ended_at >= started_at),
  CHECK ((cost_minor IS NULL) = (cost_currency IS NULL))
);
CREATE INDEX agent_runs_agent_started_at_idx ON agent_runs (agent, started_at);

-- ---------------------------------------------------------------------
-- properties: the physical property. Shared by seller listings and
-- auction lots; may link to an existing estate.
-- ---------------------------------------------------------------------
CREATE TABLE properties (
  id                serial PRIMARY KEY,
  property_type     text CHECK (property_type IN ('land', 'detached_house', 'semi_detached_house', 'terraced_house', 'duplex', 'bungalow', 'flat', 'commercial', 'mixed_use', 'other')),
  state             text NOT NULL,
  lga               text,
  area              text,
  address_text      text,
  lat               double precision CHECK (lat IS NULL OR lat BETWEEN -90 AND 90),
  lng               double precision CHECK (lng IS NULL OR lng BETWEEN -180 AND 180),
  coord_precision   text CHECK (coord_precision IN ('exact', 'street', 'neighbourhood', 'area', 'lga', 'state')),
  bedrooms          smallint CHECK (bedrooms IS NULL OR bedrooms >= 0),
  bathrooms         smallint CHECK (bathrooms IS NULL OR bathrooms >= 0),
  land_size_value   numeric(12, 2) CHECK (land_size_value IS NULL OR land_size_value > 0),
  land_size_unit    text CHECK (land_size_unit IN ('sqm', 'plot', 'acre', 'hectare')),
  description       text,
  estate_id         text REFERENCES estates(id) ON DELETE SET NULL,
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now(),
  CHECK ((lat IS NULL) = (lng IS NULL)),
  CHECK (lat IS NULL OR coord_precision IS NOT NULL),
  CHECK ((land_size_value IS NULL) = (land_size_unit IS NULL))
);
CREATE INDEX properties_state_idx ON properties (state);
CREATE INDEX properties_estate_id_idx ON properties (estate_id);
CREATE TRIGGER properties_touch_updated_at BEFORE UPDATE ON properties
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- listings: one seller's advert for a property.
-- ---------------------------------------------------------------------
CREATE TABLE listings (
  id                     serial PRIMARY KEY,
  slug                   text UNIQUE,
  property_id            integer NOT NULL REFERENCES properties(id) ON DELETE RESTRICT,
  seller_user_id         integer REFERENCES users(id) ON DELETE SET NULL,
  seller_name            text NOT NULL,
  seller_phone           text,
  seller_email           text NOT NULL,
  seller_role            text NOT NULL CHECK (seller_role IN ('owner', 'estate_agent', 'developer')),
  authority_type         text CHECK (authority_type IN ('owner_declaration', 'agent_instruction')),
  -- What the seller SAYS they hold; shown as "Seller states" until checked.
  title_document_stated  text,
  lasrera_permit_number  text,
  asking_price_kobo      bigint CHECK (asking_price_kobo IS NULL OR asking_price_kobo > 0),
  currency               char(3) NOT NULL DEFAULT 'NGN' CHECK (currency ~ '^[A-Z]{3}$'),
  status                 text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'in_review', 'changes_requested', 'awaiting_payment', 'live', 'expired', 'sold', 'withdrawn', 'rejected')),
  review_notes           text,
  reviewed_by            integer REFERENCES users(id) ON DELETE SET NULL,
  reviewed_at            timestamptz,
  published_at           timestamptz,
  expires_at             timestamptz,
  created_at             timestamptz NOT NULL DEFAULT now(),
  updated_at             timestamptz NOT NULL DEFAULT now(),
  CHECK (status <> 'live' OR (published_at IS NOT NULL AND expires_at IS NOT NULL AND slug IS NOT NULL)),
  CHECK (expires_at IS NULL OR published_at IS NULL OR expires_at > published_at)
);
CREATE INDEX listings_property_id_idx ON listings (property_id);
CREATE INDEX listings_seller_user_id_idx ON listings (seller_user_id);
CREATE INDEX listings_status_expires_at_idx ON listings (status, expires_at);
CREATE TRIGGER listings_touch_updated_at BEFORE UPDATE ON listings
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- auction_events: one public notice or sale (AMCON, NDIC, a bank, a
-- court or an auctioneer). Must point at its source.
-- ---------------------------------------------------------------------
CREATE TABLE auction_events (
  id                    serial PRIMARY KEY,
  slug                  text UNIQUE,
  title                 text NOT NULL,
  seller_body           text NOT NULL,
  seller_body_kind      text NOT NULL CHECK (seller_body_kind IN ('amcon', 'ndic', 'bank', 'court', 'auctioneer', 'other')),
  auctioneer            text,
  bid_deadline          timestamptz,
  deposit_percent       numeric(5, 2) CHECK (deposit_percent IS NULL OR (deposit_percent > 0 AND deposit_percent <= 100)),
  deposit_amount_kobo   bigint CHECK (deposit_amount_kobo IS NULL OR deposit_amount_kobo > 0),
  currency              char(3) NOT NULL DEFAULT 'NGN' CHECK (currency ~ '^[A-Z]{3}$'),
  bid_method            text CHECK (bid_method IN ('sealed_paper', 'in_person', 'online_by_auctioneer', 'other')),
  how_to_bid            text,
  source_id             integer REFERENCES sources(id) ON DELETE RESTRICT,
  source_document_id    integer REFERENCES source_documents(id) ON DELETE RESTRICT,
  source_url            text,
  created_at            timestamptz NOT NULL DEFAULT now(),
  updated_at            timestamptz NOT NULL DEFAULT now(),
  -- Brief rule 1: nothing without a source.
  CHECK (source_url IS NOT NULL OR source_document_id IS NOT NULL)
);
CREATE INDEX auction_events_bid_deadline_idx ON auction_events (bid_deadline);
CREATE TRIGGER auction_events_touch_updated_at BEFORE UPDATE ON auction_events
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- auction_lots: one property in a sale. Kept permanently.
-- ---------------------------------------------------------------------
CREATE TABLE auction_lots (
  id                 serial PRIMARY KEY,
  slug               text UNIQUE,
  event_id           integer NOT NULL REFERENCES auction_events(id) ON DELETE RESTRICT,
  property_id        integer REFERENCES properties(id) ON DELETE RESTRICT,
  lot_number         text NOT NULL,
  description        text,
  guide_price_kobo   bigint CHECK (guide_price_kobo IS NULL OR guide_price_kobo > 0),
  sold_price_kobo    bigint CHECK (sold_price_kobo IS NULL OR sold_price_kobo > 0),
  currency           char(3) NOT NULL DEFAULT 'NGN' CHECK (currency ~ '^[A-Z]{3}$'),
  status             text NOT NULL DEFAULT 'upcoming' CHECK (status IN ('upcoming', 'closed', 'sold', 'unsold', 'withdrawn', 'result_not_published')),
  result_source_url  text,
  result_recorded_at timestamptz,
  created_at         timestamptz NOT NULL DEFAULT now(),
  updated_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (event_id, lot_number),
  -- A sold price is only ever a published result, never an estimate.
  CHECK (sold_price_kobo IS NULL OR status = 'sold')
);
CREATE INDEX auction_lots_property_id_idx ON auction_lots (property_id);
CREATE INDEX auction_lots_status_idx ON auction_lots (status);
CREATE TRIGGER auction_lots_touch_updated_at BEFORE UPDATE ON auction_lots
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- candidates: the agent queue. Agents add rows here; they never publish.
-- dedupe_key makes "the same item sent twice" a no-op
-- (INSERT ... ON CONFLICT (dedupe_key) DO NOTHING).
-- ---------------------------------------------------------------------
CREATE TABLE candidates (
  id                   serial PRIMARY KEY,
  kind                 text NOT NULL CHECK (kind IN ('auction_lot', 'seller_lead', 'draft_listing')),
  dedupe_key           text NOT NULL UNIQUE,
  source_id            integer REFERENCES sources(id) ON DELETE RESTRICT,
  source_document_id   integer REFERENCES source_documents(id) ON DELETE RESTRICT,
  agent_run_id         integer REFERENCES agent_runs(id) ON DELETE SET NULL,
  extracted_data       jsonb NOT NULL,
  confidence           numeric(4, 3) CHECK (confidence IS NULL OR (confidence >= 0 AND confidence <= 1)),
  flags                jsonb NOT NULL DEFAULT '[]'::jsonb,
  review_decision      text NOT NULL DEFAULT 'pending' CHECK (review_decision IN ('pending', 'approved', 'rejected', 'duplicate')),
  review_notes         text,
  reviewed_by          integer REFERENCES users(id) ON DELETE SET NULL,
  reviewed_at          timestamptz,
  created_listing_id   integer REFERENCES listings(id) ON DELETE SET NULL,
  created_lot_id       integer REFERENCES auction_lots(id) ON DELETE SET NULL,
  created_at           timestamptz NOT NULL DEFAULT now(),
  CHECK (jsonb_typeof(flags) = 'array'),
  CHECK (review_decision = 'pending' OR reviewed_at IS NOT NULL)
);
CREATE INDEX candidates_review_decision_idx ON candidates (review_decision);
CREATE INDEX candidates_source_id_idx ON candidates (source_id);

-- ---------------------------------------------------------------------
-- payments: listing fees only (the site never holds purchase money,
-- deposits or bids).
-- ---------------------------------------------------------------------
CREATE TABLE payments (
  id                  serial PRIMARY KEY,
  listing_id          integer NOT NULL REFERENCES listings(id) ON DELETE RESTRICT,
  amount_kobo         bigint NOT NULL CHECK (amount_kobo > 0),
  currency            char(3) NOT NULL DEFAULT 'NGN' CHECK (currency ~ '^[A-Z]{3}$'),
  paystack_reference  text NOT NULL UNIQUE,
  status              text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'success', 'failed', 'abandoned', 'reversed')),
  paid_at             timestamptz,
  verified_at         timestamptz,
  created_at          timestamptz NOT NULL DEFAULT now(),
  updated_at          timestamptz NOT NULL DEFAULT now(),
  CHECK (status <> 'success' OR (paid_at IS NOT NULL AND verified_at IS NOT NULL))
);
CREATE INDEX payments_listing_id_idx ON payments (listing_id);
CREATE TRIGGER payments_touch_updated_at BEFORE UPDATE ON payments
  FOR EACH ROW EXECUTE FUNCTION housedata_touch_updated_at();

-- ---------------------------------------------------------------------
-- price_history: every price seen, from a listing or an auction notice.
-- ---------------------------------------------------------------------
CREATE TABLE price_history (
  id                  serial PRIMARY KEY,
  property_id         integer NOT NULL REFERENCES properties(id) ON DELETE RESTRICT,
  amount_kobo         bigint NOT NULL CHECK (amount_kobo > 0),
  currency            char(3) NOT NULL DEFAULT 'NGN' CHECK (currency ~ '^[A-Z]{3}$'),
  kind                text NOT NULL CHECK (kind IN ('asking', 'guide', 'reserve', 'sold')),
  observed_on         date NOT NULL,
  listing_id          integer REFERENCES listings(id) ON DELETE SET NULL,
  auction_lot_id      integer REFERENCES auction_lots(id) ON DELETE SET NULL,
  source_id           integer REFERENCES sources(id) ON DELETE SET NULL,
  source_document_id  integer REFERENCES source_documents(id) ON DELETE SET NULL,
  source_url          text,
  created_at          timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX price_history_property_id_observed_on_idx ON price_history (property_id, observed_on);

-- ---------------------------------------------------------------------
-- media: photos and private files. Exactly one owner record per row.
-- ID, title documents and authority letters are always private.
-- path is relative to the storage root; private files must live outside
-- the public web folder (enforced by the code that writes them, Phase 3).
-- ---------------------------------------------------------------------
CREATE TABLE media (
  id                serial PRIMARY KEY,
  property_id       integer REFERENCES properties(id) ON DELETE CASCADE,
  listing_id        integer REFERENCES listings(id) ON DELETE CASCADE,
  auction_event_id  integer REFERENCES auction_events(id) ON DELETE CASCADE,
  auction_lot_id    integer REFERENCES auction_lots(id) ON DELETE CASCADE,
  estate_id         text REFERENCES estates(id) ON DELETE CASCADE,
  kind              text NOT NULL CHECK (kind IN ('photo', 'id_document', 'title_document', 'authority_letter', 'notice', 'other')),
  path              text NOT NULL,
  visibility        text NOT NULL DEFAULT 'private' CHECK (visibility IN ('public', 'private')),
  mime_type         text,
  byte_size         bigint CHECK (byte_size IS NULL OR byte_size >= 0),
  content_hash      text,
  uploaded_by       integer REFERENCES users(id) ON DELETE SET NULL,
  sort_order        smallint NOT NULL DEFAULT 0,
  created_at        timestamptz NOT NULL DEFAULT now(),
  CHECK (num_nonnulls(property_id, listing_id, auction_event_id, auction_lot_id, estate_id) = 1),
  CHECK (kind NOT IN ('id_document', 'title_document', 'authority_letter') OR visibility = 'private')
);
CREATE INDEX media_property_id_idx ON media (property_id);
CREATE INDEX media_listing_id_idx ON media (listing_id);
CREATE INDEX media_auction_event_id_idx ON media (auction_event_id);
CREATE INDEX media_auction_lot_id_idx ON media (auction_lot_id);
CREATE INDEX media_estate_id_idx ON media (estate_id);

COMMIT;
