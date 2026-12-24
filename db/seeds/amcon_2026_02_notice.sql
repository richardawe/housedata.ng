-- ---------------------------------------------------------------------
-- SEED, not a migration. Enters the AMCON notice "Auction Sales of
-- Properties" (February 2026, bids closed 4:00 p.m. Wednesday 11 March
-- 2026) as one auction event with 11 lots.
--
-- Needs migrations 0006 and 0007. Repeatable: running it again changes
-- nothing (it stops if the event is already there). Run it on a LOCAL
-- database to preview; on the live database only when Richard approves:
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -v ON_ERROR_STOP=1 -f db/seeds/amcon_2026_02_notice.sql
--
-- Every value comes from the notice text saved beside this file
-- (db/seeds/amcon-2026-02-notice.txt), which is also recorded as a
-- source_documents row with its SHA-256 hash.
--
-- Source used: the copy published by Naija Business on 25 Feb 2026. The
-- original AMCON copy was NOT found on amcon.com.ng on 24 Dec 2026 (its
-- Asset Sales and Assets for Sale pages do not list these lots, and its
-- bids page returned 404), so the event is marked original_not_found.
--
-- What is deliberately left empty, because the notice does not give it:
--   * guide / reserve prices (the notice gives none) -> "Not stated"
--   * title documents (the notice gives none)        -> "Not stated"
--   * auctioneer (the notice names coordinating agents, not an auctioneer)
--   * LGA, except lot 1 where the notice names Obafemi Owode
-- No borrower or occupant is named in the notice, so private_terms is
-- empty. Lot 2's tenant is mentioned but not named.
--
-- Contacts: kept admin-only in auction_events.contacts, exactly as each
-- section of the notice gives them. Osy Kamalu & Associates' first number
-- is 0704 590 2963 in the lot table but 0704 224 2223 in the "Bidding
-- process" and "Property inspection" sections, so the event carries a
-- contact_conflict review flag and public pages show no phone number.
--
-- Land sizes stay in the descriptions (the notice says "approximately",
-- and lot 10's 2,055.931 sqm does not fit properties.land_size_value).
-- Lot statuses are stored as 'upcoming'; the site shows them as closed
-- because the deadline has passed (computed on read, Lagos time).
-- ---------------------------------------------------------------------

BEGIN;

DO $seed$
DECLARE
  v_source_id   integer;
  v_doc_id      integer;
  v_event_id    integer;
  v_property_id integer;
  v_lot         jsonb;
  v_url         constant text := 'https://www.naijabusiness.com.ng/2026/02/asset-management-corporation-of-nigeria-amcon-auction-sales-of-properties-11-lots/';
  v_event_slug  constant text := 'amcon-auction-2026-03-11';
BEGIN
  IF EXISTS (SELECT 1 FROM auction_events WHERE slug = v_event_slug) THEN
    RAISE NOTICE 'AMCON February 2026 notice is already loaded; nothing changed.';
    RETURN;
  END IF;

  INSERT INTO sources (name, address, kind, method, is_active, notes)
  VALUES ('Naija Business (tenders and notices)', 'https://www.naijabusiness.com.ng/', 'notice_site', 'manual', false,
          'Used to discover notices; look for the original. Entered by hand in Phase 2. Terms and robots.txt not yet checked, so not active for agents.')
  ON CONFLICT (address) DO NOTHING;
  SELECT id INTO v_source_id FROM sources WHERE address = 'https://www.naijabusiness.com.ng/';

  INSERT INTO source_documents (source_id, address, file_path, content_type, content_hash, byte_size, fetched_at)
  VALUES (v_source_id, v_url, 'db/seeds/amcon-2026-02-notice.txt', 'text/plain; charset=utf-8',
          'sha256:6684f96dc8cc838eb1436e4e3d5acaf544c474eb27c0dd8af319c42957246d65', 11377, '2026-12-24 17:31:49+00')
  ON CONFLICT (address, content_hash) DO NOTHING;
  SELECT id INTO v_doc_id FROM source_documents
   WHERE address = v_url AND content_hash = 'sha256:6684f96dc8cc838eb1436e4e3d5acaf544c474eb27c0dd8af319c42957246d65';

  INSERT INTO auction_events (
    slug, title, seller_body, seller_body_kind, auctioneer, bid_deadline, deposit_percent, deposit_amount_kobo, currency,
    bid_method, how_to_bid, source_id, source_document_id, source_url, original_status, contacts, review_flags, private_terms, admin_notes
  ) VALUES (
    v_event_slug,
    'AMCON auction sales of properties (11 lots)',
    'Asset Management Corporation of Nigeria (AMCON)',
    'amcon',
    NULL,
    '2026-03-11 16:00:00 Africa/Lagos',
    10, NULL, 'NGN',
    'sealed_paper',
    $t$Sealed paper bids. Get a bid form from the coordinating agent named in the notice (Tope Ojo & Tunde Olonisakin for the Lagos, Ogun, Kaduna and Kogi lots; Osy Kamalu & Associates for the Enugu lots), or download it from www.amcon.com.ng under Asset Disposal.
Submit the bid form with 10% of the bid amount in certified bank drafts payable to the Asset Management Corporation of Nigeria (several drafts if the deposit is over N10 million), with AMCON's KYC requirements. Use a sealed envelope with the property description on the top left corner and no bid amount on the envelope or cover letter. Bids must be delivered in person, and the person delivering must sign the register.
Lagos and Ogun lots: bid box at the Reception Office, AMCON, 67 Marina Street, Lagos Island, Lagos.
Kaduna, Kogi and Enugu lots: bid box at the Reception Office, AMCON, Plot 417 Tigris Crescent, Off Aguiyi Ironsi Road, Maitama, Abuja.
Bidders and their directors must not be indebted to AMCON; AMCON employees, their parents, spouses or children, and AMCON board members may not bid. AMCON will tell bidders the bid-opening date, and bidders must attend. The successful bidder pays the 90% balance within 15 calendar days of the offer letter. Properties are sold "as is", and every sale is subject to AMCON's final approval.$t$,
    v_source_id, v_doc_id, v_url,
    'original_not_found',
    $j$[
      {"section": "Lot table (lots 1-5)", "name": "Tope Ojo & Tunde Olonisakin", "phones": ["08033271497", "08091546795", "08023138640"], "emails": ["topeandtunde@yahoo.com", "info@topeandtunde.com.ng"]},
      {"section": "Lot table (lots 6-11)", "name": "Osy Kamalu & Associates", "phones": ["0704 590 2963", "0803 627 4306"], "emails": ["osykamaluassociates@gmail.com"]},
      {"section": "Bidding process (bid forms)", "name": "Osy Kamalu & Associates", "phones": ["0704 224 2223", "0803 627 4306"], "emails": ["osykamaluassociates@gmail.com"]},
      {"section": "Bidding process (bid forms)", "name": "Tope Ojo & Tunde Olonisakin", "phones": ["0803 327 1497", "0809 154 6795", "0802 313 8640"], "emails": ["topeandtunde@yahoo.com", "info@topeandtunde.com.ng"]},
      {"section": "Property inspection", "name": "Osy Kamalu & Associates", "phones": ["0704 224 2223", "0803 627 4306"], "emails": []},
      {"section": "Property inspection", "name": "Tope Ojo & Tunde Olonisakin", "phones": ["08033271497", "08091546795", "08023138640"], "emails": []}
    ]$j$::jsonb,
    $j$[
      {"code": "contact_conflict", "detail": "Osy Kamalu & Associates: phone numbers differ between sections of the notice. Lot table (lots 6-11): 0704 590 2963, 0803 627 4306; Bidding process (bid forms): 0704 224 2223, 0803 627 4306; Property inspection: 0704 224 2223, 0803 627 4306."}
    ]$j$::jsonb,
    '[]'::jsonb,
    'Entered by hand from the Naija Business copy (Phase 2 seed). Original AMCON copy not found on amcon.com.ng on 24 Dec 2026. No reserve or guide prices and no title details in the notice.'
  ) RETURNING id INTO v_event_id;

  FOR v_lot IN SELECT value FROM jsonb_array_elements($lots$[
    {"n": "1", "type": "detached_house", "state": "Ogun", "lga": "Obafemi Owode", "area": "Oluwo Village, Ilara Abeokuta",
     "address": "Plot 5 & 7 Titus Akinbola Erinle Layout, Oluwo Village, Ilara Abeokuta, Ogun State (4 Omolaja Sadiku Street, Oluwo Area, Obafemi Owode Abeokuta, Ogun State)",
     "description": "The development on site is a detached house on 2 floors comprising 7 ensuite rooms, 1 family lounge, 1 waiting room, a court yard, 1 dining room and 1 kitchen."},
    {"n": "2", "type": "detached_house", "state": "Lagos", "lga": null, "area": "Lekki Phase 1",
     "address": "Plot 35, Block 5 (now Block 93), Akwuzu Street, Lekki Phase 1",
     "description": "Development on site comprises of 5-Bedroom detached house, 2 Rooms ensuite boys quarters, A staff canteen and 1 Nos Room security house.\nNote from the notice: this lot is subject to the tenant's right of first refusal. The highest valid bid and its 10% bid deposit stay valid and binding, and are refundable only if the tenant matches the winning bid within the period AMCON sets."},
    {"n": "3", "type": "detached_house", "state": "Lagos", "lga": null, "area": "Okota",
     "address": "No. 24, Alhaji Rhyomi Street, Off Ago Palace Way, Okota, Lagos.",
     "description": "Development on the subject site consist of a six (6) bedroom detached house with pent house and a security/generator house. All on a land area of approximately 657sqm."},
    {"n": "4", "type": "commercial", "state": "Kaduna", "lga": null, "area": "Romi New Extension",
     "address": "No. 1 Livinus Avenue, Romi New Extension, Kaduna",
     "description": "The site contains seven structures namely; an administrative block, a workshop building, a security house, a tank stand, an uncompleted building, a pump house, and three single rooms. All in a visibly poor and dilapidated condition."},
    {"n": "5", "type": "commercial", "state": "Kogi", "lga": null, "area": "Ganaja Junction, Lokoja",
     "address": "Filling Station Located at Ganaja Junction, Murtala Muhammed Way, beside Ostrich Bakery by the Flyover, Lokoja, Kogi State.",
     "description": "The subject assets is a petrol filling station items with the following; 10 nos. double nozzle dispensing pump with different brand and capacity, 7 nos. underground tanks with different capacity, Canopy, 33 KVA Generating set and 100 KVA Transformer."},
    {"n": "6", "type": "semi_detached_house", "state": "Enugu", "lga": null, "area": "Independence Layout",
     "address": "No. 5 Ugwueme Crescent, Independence Layout, Enugu, Enugu State",
     "description": "The properties comprises of 2 units of 4 bedroom semi-detached duplex with 2 units of 3 rooms Boys Quarters. The property sits on approximately 1,000 sqm."},
    {"n": "7", "type": "detached_house", "state": "Enugu", "lga": null, "area": "GRA",
     "address": "Plot No. 3A Mount Street on Park Avenue, GRA, Enugu, Enugu State",
     "description": "The property consist of a 7-bedroom detached house on 2 floors, a 2room boys quarters and a security gate house. The plot size is approximately 921.5sqm. The property is fenced round with sandcrete block-walls to a height of about 2.5meters and can be accessed via a double-lead metallic gate with pedestrian access."},
    {"n": "8", "type": "detached_house", "state": "Enugu", "lga": null, "area": "GRA",
     "address": "Plot No. 3B Mount Street on Park Avenue, GRA, Enugu, Enugu State",
     "description": "The property consist of a 7-bedroom detached house on 2 floors and a security gate house. The plot size is approximately 562.2sqm. The property is fenced round with sandcrete block-walls to a height of about 2.5meters and can be accessed via a double-lead metallic gate with pedestrian access."},
    {"n": "9", "type": "detached_house", "state": "Enugu", "lga": null, "area": "GRA",
     "address": "Plot No. 3C Mount Street on Park Avenue, GRA, Enugu, Enugu State",
     "description": "The property consist of a 7-bedroom detached house on 2 floors, a 2room boys quarters and a security gate house. The plot size is approximately 863.25sqm. The property is fenced round with sandcrete block-walls to a height of about 2.5meters and can be accessed via a double-lead metallic gate with pedestrian access."},
    {"n": "10", "type": "semi_detached_house", "state": "Enugu", "lga": null, "area": "GRA",
     "address": "Plot No. 35B Abakaliki Road, GRA, Enugu, Enugu State",
     "description": "The property consist of 2 (no) 6-bedroom semi-detached house on 2 floors, 2(no) generator house and a security gate house all fenced round with sand crate block walls to a height of about 3.00 meters. The property is a purpose-built house developed on a plot size approximately 2,055.931sqm"},
    {"n": "11", "type": "other", "state": "Enugu", "lga": null, "area": "Ebeano Estate, Independence Layout",
     "address": "Plot 4, Ebeano Estate, Independence Layout, Enugu, Enugu State",
     "description": "The property consists of a three (3) number detached duplexes, 2 number bungalow, Generator house and gate house. The property sits on a plot size of approximately 2,285.78sqm"}
  ]$lots$::jsonb)
  LOOP
    INSERT INTO properties (property_type, state, lga, area, address_text)
    VALUES (v_lot->>'type', v_lot->>'state', v_lot->>'lga', v_lot->>'area', v_lot->>'address')
    RETURNING id INTO v_property_id;

    -- Same slug rule as api/admin/auctions.php: <event>-lot-<n>-<area>-<state>.
    INSERT INTO auction_lots (slug, event_id, property_id, lot_number, description, guide_price_kobo, currency, status)
    VALUES (
      trim(both '-' from regexp_replace(lower(v_event_slug || '-lot-' || (v_lot->>'n') || '-' || (v_lot->>'area') || '-' || (v_lot->>'state')), '[^a-z0-9]+', '-', 'g')),
      v_event_id, v_property_id, v_lot->>'n', v_lot->>'description', NULL, 'NGN', 'upcoming'
    );
  END LOOP;

  RAISE NOTICE 'Loaded AMCON February 2026 notice: event %, 11 lots.', v_event_id;
END
$seed$;

COMMIT;
