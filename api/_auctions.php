<?php
/**
 * Auctions (rebuild Phase 2): shared rules, queries and server-rendered
 * pages for /auctions and /auction/{slug}, plus the input checks used by
 * the admin page (api/admin/auctions.php).
 *
 * Brief rules applied here:
 *   - Every event has a source link (also enforced by the database).
 *   - No price, contact, title status, photo or result is invented. An
 *     empty field shows "Not stated"; a closed lot with no published
 *     result shows "Result not published", never an estimate.
 *   - Lots close on their own once the event's bid deadline has passed in
 *     Africa/Lagos time. This is COMPUTED ON READ (auction_lot_effective_status);
 *     no script or cron edits the rows. Past lots stay online for good.
 *   - Contacts in a notice are admin-only. Public pages never show phone
 *     numbers; when the notice's numbers disagree they say so.
 *   - Borrowers' and occupants' names listed in auction_events.private_terms
 *     are replaced with "[name removed]" in everything a public page shows.
 */
require_once __DIR__ . '/_pages.php';

const LAGOS_TZ = 'Africa/Lagos';
const RESULT_NOT_PUBLISHED = 'Result not published';
const NAME_REMOVED = '[name removed]';

const AUCTION_LOT_STATUSES = ['upcoming', 'closed', 'sold', 'unsold', 'withdrawn', 'result_not_published'];
/** Statuses an admin sets by hand once a result is known; these win over the deadline. */
const AUCTION_LOT_FINAL_STATUSES = ['sold', 'unsold', 'withdrawn', 'result_not_published'];

const AUCTION_SELLER_KIND_LABEL = [
    'amcon' => 'AMCON', 'ndic' => 'NDIC', 'bank' => 'Bank', 'court' => 'Court',
    'auctioneer' => 'Auctioneer', 'other' => 'Other',
];
const AUCTION_BID_METHOD_LABEL = [
    'sealed_paper' => 'Sealed paper bids',
    'in_person' => 'In person, at the auction',
    'online_by_auctioneer' => 'Online, through the auctioneer',
    'other' => 'Other (see how to bid)',
];
const AUCTION_ORIGINAL_STATUS_LABEL = [
    'original_found' => 'Original notice found',
    'original_not_found' => 'Original not found',
    'not_checked' => 'Not checked',
];
const PROPERTY_TYPE_LABEL = [
    'land' => 'Land', 'detached_house' => 'Detached house', 'semi_detached_house' => 'Semi-detached house',
    'terraced_house' => 'Terraced house', 'duplex' => 'Duplex', 'bungalow' => 'Bungalow', 'flat' => 'Flat',
    'commercial' => 'Commercial property', 'mixed_use' => 'Mixed-use property', 'other' => 'Other property',
];
const NIGERIAN_STATES = [
    'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno', 'Cross River', 'Delta',
    'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT', 'Gombe', 'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi',
    'Kogi', 'Kwara', 'Lagos', 'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers',
    'Sokoto', 'Taraba', 'Yobe', 'Zamfara',
];

// ---------------------------------------------------------------------
// Status, time and money
// ---------------------------------------------------------------------

function lagos_tz(): DateTimeZone {
    static $tz = null;
    return $tz ?? ($tz = new DateTimeZone(LAGOS_TZ));
}

function parse_timestamp(?string $ts): ?DateTimeImmutable {
    if ($ts === null || trim($ts) === '') return null;
    try { return new DateTimeImmutable($ts); } catch (Exception $e) { return null; }
}

/**
 * What a lot's status is right now. A stored final status (sold, unsold,
 * withdrawn, result_not_published) is kept. Otherwise a lot is 'closed'
 * from the moment its event's bid deadline passes (the deadline is an
 * absolute instant, entered in Lagos time), and 'upcoming' before that or
 * when no deadline is stated.
 */
function auction_lot_effective_status(string $stored, ?string $deadline, DateTimeInterface $now): string {
    if (in_array($stored, AUCTION_LOT_FINAL_STATUSES, true)) return $stored;
    if ($stored === 'closed') return 'closed';
    $d = parse_timestamp($deadline);
    if ($d !== null && $now >= $d) return 'closed';
    return 'upcoming';
}

function auction_status_is_past(string $effective): bool {
    return $effective !== 'upcoming';
}

const AUCTION_STATUS_LABEL = [
    'upcoming' => 'Open for bids', 'closed' => 'Closed', 'sold' => 'Sold', 'unsold' => 'Unsold',
    'withdrawn' => 'Withdrawn', 'result_not_published' => 'Closed',
];

/** The "Result" line. Only a recorded result is ever shown; nothing is estimated. */
function auction_lot_result_text(string $effective, $soldPriceKobo, string $currency = 'NGN'): string {
    switch ($effective) {
        case 'upcoming': return 'Not yet: bids are still open';
        case 'sold':
            return ($soldPriceKobo !== null && $soldPriceKobo !== '')
                ? 'Sold for ' . format_kobo((int) $soldPriceKobo, $currency)
                : 'Sold (price not published)';
        case 'unsold': return 'Not sold';
        case 'withdrawn': return 'Withdrawn from the sale';
        default: return RESULT_NOT_PUBLISHED; // closed, result_not_published
    }
}

/** "4:00 pm, Wednesday 11 March 2026 (Lagos time)", or null. */
function format_deadline_lagos(?string $ts): ?string {
    $d = parse_timestamp($ts);
    return $d ? $d->setTimezone(lagos_tz())->format('g:i a, l j F Y') . ' (Lagos time)' : null;
}

function format_date_lagos_short(?string $ts): ?string {
    $d = parse_timestamp($ts);
    return $d ? $d->setTimezone(lagos_tz())->format('j M Y') : null;
}

/**
 * A datetime-local value ("2026-03-11T16:00") read as Lagos time, returned
 * as an ISO 8601 instant with offset ("2026-03-11T16:00:00+01:00"). Null for
 * empty input; throws InvalidArgumentException for anything malformed.
 */
function lagos_local_to_instant(?string $local): ?string {
    $local = trim((string) $local);
    if ($local === '') return null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $local)) {
        throw new InvalidArgumentException('bid deadline must look like 2026-03-11T16:00 (Lagos time)');
    }
    $fmt = strlen($local) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
    $d = DateTimeImmutable::createFromFormat('!' . $fmt, str_replace(' ', 'T', $local), lagos_tz());
    $errors = DateTimeImmutable::getLastErrors();
    if (!$d || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
        throw new InvalidArgumentException('bid deadline is not a real date and time');
    }
    return $d->format('c');
}

/** Stored instant → the datetime-local value for the admin form, in Lagos time. */
function instant_to_lagos_local(?string $ts): string {
    $d = parse_timestamp($ts);
    return $d ? $d->setTimezone(lagos_tz())->format('Y-m-d\TH:i') : '';
}

/**
 * "25,000,000" or "25000000.50" naira → integer kobo, using string maths
 * (no floats). Null for empty input; throws for anything else.
 */
function naira_to_kobo($value): ?int {
    if ($value === null) return null;
    $s = str_replace([',', ' ', '₦'], '', trim((string) $value));
    if ($s === '') return null;
    if (!preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $s, $m)) {
        throw new InvalidArgumentException('amount must be a number of naira, e.g. 25000000');
    }
    $kobo = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    if ($kobo <= 0) throw new InvalidArgumentException('amount must be more than zero');
    return $kobo;
}

function format_kobo(int $kobo, string $currency = 'NGN'): string {
    $symbol = $currency === 'NGN' ? '₦' : $currency . ' ';
    $naira = intdiv($kobo, 100);
    $rest = $kobo % 100;
    return $symbol . number_format($naira) . ($rest ? '.' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
}

// ---------------------------------------------------------------------
// Text helpers
// ---------------------------------------------------------------------

/** Lower-case a-z0-9 words joined by hyphens, at most $max characters, cut at a hyphen. */
function auction_slugify(string $text, int $max = 120): string {
    $s = strtolower(trim($text));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    if (strlen($s) > $max) {
        $s = substr($s, 0, $max);
        $cut = strrpos($s, '-');
        if ($cut !== false && $cut > $max / 2) $s = substr($s, 0, $cut);
        $s = trim($s, '-');
    }
    return $s;
}

function auction_slug_is_valid($slug): bool {
    return is_string($slug) && preg_match('/^[a-z0-9-]{1,120}$/', $slug) === 1;
}

function auction_lot_path(string $slug): string {
    return '/auction/' . rawurlencode($slug);
}

function auction_lot_url(string $slug): string {
    return SITE_ORIGIN . auction_lot_path($slug);
}

/** Replaces each private term (case-insensitive, whole text match anywhere) with "[name removed]". */
function auction_redact(?string $text, array $terms): ?string {
    if ($text === null) return null;
    foreach ($terms as $term) {
        $term = trim((string) $term);
        if (mb_strlen($term) < 2) continue;
        $text = preg_replace('/' . preg_quote($term, '/') . '/iu', NAME_REMOVED, $text);
    }
    return $text;
}

/** Digits only, with +234 / 234 turned into the local 0 prefix, so "0803 327 1497" equals "08033271497". */
function normalise_phone(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($d, '234') && strlen($d) === 13) $d = '0' . substr($d, 3);
    return $d;
}

/**
 * Admin contacts text → list of {section, name, phones[], emails[]}. One
 * line per contact as the notice gives it:
 *     Section | Name | phone, phone | email, email
 */
function parse_contacts_text(?string $text): array {
    $out = [];
    foreach (preg_split('/\R/', (string) $text) as $line) {
        if (trim($line) === '') continue;
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 3 || $parts[1] === '') {
            throw new InvalidArgumentException('each contact line needs: Section | Name | phones | emails');
        }
        $split = fn ($s) => array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string) $s)), fn ($v) => $v !== ''));
        $out[] = [
            'section' => mb_substr($parts[0], 0, 120),
            'name' => mb_substr($parts[1], 0, 200),
            'phones' => array_slice($split($parts[2]), 0, 10),
            'emails' => array_slice($split($parts[3] ?? ''), 0, 10),
        ];
    }
    return $out;
}

function contacts_to_text(array $contacts): string {
    return implode("\n", array_map(fn ($c) => ($c['section'] ?? '') . ' | ' . ($c['name'] ?? '') . ' | '
        . implode(', ', $c['phones'] ?? []) . ' | ' . implode(', ', $c['emails'] ?? []), $contacts));
}

/**
 * The checker step from the brief, for hand-entered notices: a contact
 * whose phone numbers differ between sections of the same notice gets a
 * contact_conflict flag for a person to look at. Formatting differences
 * (spaces, +234) are not a conflict.
 */
function auction_contact_conflicts(array $contacts): array {
    $groups = [];
    foreach ($contacts as $c) {
        $key = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) ($c['name'] ?? ''))));
        if ($key === '') continue;
        $groups[$key][] = $c;
    }
    $flags = [];
    foreach ($groups as $entries) {
        $sets = [];
        foreach ($entries as $c) {
            $nums = array_unique(array_map('normalise_phone', $c['phones'] ?? []));
            sort($nums);
            $sets[implode(',', $nums)] = true;
        }
        if (count($sets) < 2) continue;
        $name = $entries[0]['name'];
        $parts = array_map(fn ($c) => $c['section'] . ': ' . (implode(', ', $c['phones'] ?? []) ?: 'no phone'), $entries);
        $flags[] = [
            'code' => 'contact_conflict',
            'detail' => $name . ': phone numbers differ between sections of the notice. ' . implode('; ', $parts) . '.',
        ];
    }
    return $flags;
}

function auction_has_flag(array $flags, string $code): bool {
    foreach ($flags as $f) if (($f['code'] ?? null) === $code) return true;
    return false;
}

function json_array($value): array {
    if (is_array($value)) return $value;
    $d = is_string($value) ? json_decode($value, true) : null;
    return is_array($d) ? $d : [];
}

// ---------------------------------------------------------------------
// Admin input checks (api/admin/auctions.php)
// ---------------------------------------------------------------------

function input_text(array $in, string $key, int $max): ?string {
    $v = $in[$key] ?? null;
    if ($v === null) return null;
    if (!is_string($v) && !is_numeric($v)) throw new InvalidArgumentException("$key must be text");
    $v = trim((string) $v);
    if ($v === '') return null;
    if (mb_strlen($v) > $max) throw new InvalidArgumentException("$key is longer than $max characters");
    return $v;
}

function input_choice(array $in, string $key, array $allowed): ?string {
    $v = input_text($in, $key, 40);
    if ($v !== null && !in_array($v, $allowed, true)) throw new InvalidArgumentException("$key is not one of: " . implode(', ', $allowed));
    return $v;
}

function input_url(array $in, string $key): ?string {
    $v = input_text($in, $key, 2000);
    if ($v === null) return null;
    if (!preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $v) || filter_var($v, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException("$key must be a full http(s) link");
    }
    return $v;
}

/** Event form → column values. Throws InvalidArgumentException with a plain message. */
function auction_validate_event(array $in): array {
    $e = [
        'title' => input_text($in, 'title', 300),
        'seller_body' => input_text($in, 'sellerBody', 300),
        'seller_body_kind' => input_choice($in, 'sellerBodyKind', array_keys(AUCTION_SELLER_KIND_LABEL)),
        'auctioneer' => input_text($in, 'auctioneer', 300),
        'bid_deadline' => lagos_local_to_instant(input_text($in, 'bidDeadline', 30)),
        'deposit_percent' => null,
        'deposit_amount_kobo' => naira_to_kobo(input_text($in, 'depositAmountNaira', 30)),
        'bid_method' => input_choice($in, 'bidMethod', array_keys(AUCTION_BID_METHOD_LABEL)),
        'how_to_bid' => input_text($in, 'howToBid', 5000),
        'source_url' => input_url($in, 'sourceUrl'),
        'original_status' => input_choice($in, 'originalStatus', array_keys(AUCTION_ORIGINAL_STATUS_LABEL)) ?? 'not_checked',
        'admin_notes' => input_text($in, 'adminNotes', 5000),
    ];
    if ($e['source_url'] === null) throw new InvalidArgumentException('a source link is required: nothing is published without its source notice');
    if ($e['title'] === null) throw new InvalidArgumentException('title is required');
    if ($e['seller_body'] === null) throw new InvalidArgumentException('seller body is required');
    if ($e['seller_body_kind'] === null) throw new InvalidArgumentException('seller body kind is required');

    $pct = input_text($in, 'depositPercent', 10);
    if ($pct !== null) {
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $pct) || (float) $pct <= 0 || (float) $pct > 100) {
            throw new InvalidArgumentException('deposit percent must be a number above 0 and at most 100');
        }
        $e['deposit_percent'] = $pct;
    }

    $contacts = parse_contacts_text(input_text($in, 'contactsText', 10000));
    $e['contacts'] = $contacts;
    $e['review_flags'] = auction_contact_conflicts($contacts);

    $terms = [];
    foreach (preg_split('/\R/', (string) input_text($in, 'privateTerms', 5000)) as $t) {
        $t = trim($t);
        if ($t !== '') $terms[] = mb_substr($t, 0, 200);
    }
    $e['private_terms'] = array_values(array_unique($terms));
    return $e;
}

/** Lot form → [property columns, lot columns]. */
function auction_validate_lot(array $in): array {
    $state = input_text($in, 'state', 40);
    if ($state === null) throw new InvalidArgumentException('state is required for every lot');
    if (!in_array($state, NIGERIAN_STATES, true)) throw new InvalidArgumentException('state must be a Nigerian state (or FCT)');
    $lotNumber = input_text($in, 'lotNumber', 20);
    if ($lotNumber === null) throw new InvalidArgumentException('lot number is required');

    $property = [
        'property_type' => input_choice($in, 'propertyType', array_keys(PROPERTY_TYPE_LABEL)),
        'state' => $state,
        'lga' => input_text($in, 'lga', 120),
        'area' => input_text($in, 'area', 200),
        'address_text' => input_text($in, 'address', 1000),
    ];
    $lot = [
        'lot_number' => $lotNumber,
        'description' => input_text($in, 'description', 5000),
        'guide_price_kobo' => naira_to_kobo(input_text($in, 'guidePriceNaira', 30)),
        'status' => input_choice($in, 'status', AUCTION_LOT_STATUSES) ?? 'upcoming',
        'sold_price_kobo' => naira_to_kobo(input_text($in, 'soldPriceNaira', 30)),
        'result_source_url' => input_url($in, 'resultSourceUrl'),
    ];
    if ($lot['sold_price_kobo'] !== null && $lot['status'] !== 'sold') {
        throw new InvalidArgumentException('a sold price can only be entered when the status is sold');
    }
    if (in_array($lot['status'], ['sold', 'unsold'], true) && $lot['result_source_url'] === null) {
        throw new InvalidArgumentException('a result needs the link where it was published');
    }
    return [$property, $lot];
}

// ---------------------------------------------------------------------
// Queries
// ---------------------------------------------------------------------

const AUCTION_PUBLIC_SELECT = "
    SELECT l.id, l.slug, l.lot_number, l.description, l.guide_price_kobo, l.sold_price_kobo, l.currency,
           l.status, l.result_source_url, l.result_recorded_at, l.updated_at,
           p.property_type, p.state, p.lga, p.area, p.address_text,
           e.id AS event_id, e.slug AS event_slug, e.title AS event_title, e.seller_body, e.seller_body_kind,
           e.auctioneer, e.bid_deadline, e.deposit_percent, e.deposit_amount_kobo, e.currency AS event_currency,
           e.bid_method, e.how_to_bid, e.source_url, e.original_status, e.private_terms,
           (e.review_flags @> '[{\"code\": \"contact_conflict\"}]'::jsonb) AS has_contact_conflict,
           sd.address AS source_document_address,
           src.name AS source_name,
           (SELECT m.path FROM media m
             WHERE m.auction_lot_id = l.id AND m.kind = 'photo' AND m.visibility = 'public'
             ORDER BY m.sort_order, m.id LIMIT 1) AS photo_path
    FROM auction_lots l
    JOIN auction_events e ON e.id = l.event_id
    LEFT JOIN properties p ON p.id = l.property_id
    LEFT JOIN source_documents sd ON sd.id = e.source_document_id
    LEFT JOIN sources src ON src.id = e.source_id
    WHERE l.slug IS NOT NULL";

/** Every public lot (past lots included, permanently), private names removed. */
function auction_lots_fetch_all(PDO $pdo): array {
    $rows = $pdo->query(AUCTION_PUBLIC_SELECT . ' ORDER BY e.bid_deadline, e.id, l.id')->fetchAll(PDO::FETCH_ASSOC);
    return array_map('auction_public_row', $rows);
}

function auction_lot_fetch(PDO $pdo, string $slug): ?array {
    $stmt = $pdo->prepare(AUCTION_PUBLIC_SELECT . ' AND l.slug = :slug');
    $stmt->execute([':slug' => $slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? auction_public_row($row) : null;
}

function auction_event_lots_fetch(PDO $pdo, int $eventId): array {
    $stmt = $pdo->prepare(AUCTION_PUBLIC_SELECT . ' AND l.event_id = :id ORDER BY l.id');
    $stmt->execute([':id' => $eventId]);
    $rows = array_map('auction_public_row', $stmt->fetchAll(PDO::FETCH_ASSOC));
    usort($rows, fn ($a, $b) => strnatcmp($a['lot_number'], $b['lot_number']));
    return $rows;
}

/** Applies private_terms to every free-text field a public page can show. */
function auction_public_row(array $row): array {
    $terms = json_array($row['private_terms'] ?? []);
    foreach (['description', 'lga', 'area', 'address_text', 'event_title', 'seller_body', 'auctioneer', 'how_to_bid', 'lot_number'] as $k) {
        if (isset($row[$k])) $row[$k] = auction_redact((string) $row[$k], $terms);
    }
    unset($row['private_terms']);
    $c = $row['has_contact_conflict'] ?? false;
    $row['has_contact_conflict'] = $c === true || $c === 't' || $c === 1 || $c === '1';
    return $row;
}

/** Splits lots into the two tabs: upcoming soonest-closing first; past most-recent first. */
function auction_tabs(array $lots, DateTimeInterface $now): array {
    $upcoming = $past = [];
    foreach ($lots as $lot) {
        $lot['effective_status'] = auction_lot_effective_status($lot['status'], $lot['bid_deadline'] ?? null, $now);
        if (auction_status_is_past($lot['effective_status'])) $past[] = $lot; else $upcoming[] = $lot;
    }
    $ts = fn ($l) => ($d = parse_timestamp($l['bid_deadline'] ?? null)) ? $d->getTimestamp() : null;
    $cmpLot = fn ($a, $b) => ((int) $a['event_id'] <=> (int) $b['event_id']) ?: strnatcmp($a['lot_number'], $b['lot_number']);
    usort($upcoming, function ($a, $b) use ($ts, $cmpLot) {
        $x = $ts($a); $y = $ts($b);
        if ($x !== $y) return $x === null ? 1 : ($y === null ? -1 : $x <=> $y); // no deadline goes last
        return $cmpLot($a, $b);
    });
    usort($past, function ($a, $b) use ($ts, $cmpLot) {
        $x = $ts($a); $y = $ts($b);
        if ($x !== $y) return $x === null ? 1 : ($y === null ? -1 : $y <=> $x);
        return $cmpLot($a, $b);
    });
    return ['upcoming' => $upcoming, 'past' => $past];
}

// ---------------------------------------------------------------------
// Rendering
// ---------------------------------------------------------------------

function auction_lot_place(array $lot): string {
    return implode(', ', place_parts($lot, ['area', 'state']));
}

function auction_lot_heading(array $lot): string {
    $type = PROPERTY_TYPE_LABEL[$lot['property_type'] ?? ''] ?? null;
    $place = auction_lot_place($lot);
    return 'Lot ' . $lot['lot_number'] . ': ' . ($type !== null ? $type : 'Property') . ($place !== '' ? ' in ' . $place : '');
}

function auction_seller_short(array $lot): string {
    $kind = $lot['seller_body_kind'] ?? 'other';
    return in_array($kind, ['amcon', 'ndic'], true) ? AUCTION_SELLER_KIND_LABEL[$kind] : (string) $lot['seller_body'];
}

function auction_deposit_text(array $lot): ?string {
    $parts = [];
    if (stated($lot['deposit_percent'] ?? null) !== null) {
        $parts[] = rtrim(rtrim((string) $lot['deposit_percent'], '0'), '.') . '% of the bid amount';
    }
    if (stated($lot['deposit_amount_kobo'] ?? null) !== null) {
        $parts[] = format_kobo((int) $lot['deposit_amount_kobo'], $lot['event_currency'] ?? 'NGN');
    }
    return $parts ? implode(', or ', $parts) : null;
}

function auction_source_link(array $lot): ?string {
    $u = stated($lot['source_url'] ?? null) ?? stated($lot['source_document_address'] ?? null);
    return ($u !== null && preg_match('#^https?://#i', $u)) ? $u : null;
}

function auction_lot_title(array $lot): string {
    return auction_lot_heading($lot) . ' — ' . auction_seller_short($lot) . ' auction — Housedata.ng';
}

function auction_lot_meta_description(array $lot, DateTimeInterface $now): string {
    $eff = auction_lot_effective_status($lot['status'], $lot['bid_deadline'] ?? null, $now);
    $date = format_date_lagos_short($lot['bid_deadline'] ?? null);
    $guide = ($lot['guide_price_kobo'] ?? null) !== null ? format_kobo((int) $lot['guide_price_kobo'], $lot['currency'] ?? 'NGN') : NOT_STATED;
    $text = 'Auction lot ' . $lot['lot_number'] . ' offered by ' . $lot['seller_body'] . ': '
        . (PROPERTY_TYPE_LABEL[$lot['property_type'] ?? ''] ?? 'property') . ' in ' . implode(', ', place_parts($lot, ['area', 'lga', 'state'])) . ', Nigeria. '
        . ($eff === 'upcoming' ? 'Bids close ' : 'Bids closed ') . ($date ?? NOT_STATED) . '. '
        . 'Guide price: ' . $guide . '. '
        . ($eff === 'upcoming' ? '' : 'Result: ' . auction_lot_result_text($eff, auction_public_sold_price($lot, $eff), $lot['currency'] ?? 'NGN') . '.');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 297)) . '…' : $text;
}

function multiline_or_not_stated($value): string {
    $v = stated($value);
    return $v === null ? value_or_not_stated(null) : nl2br(h($v), false);
}

/** "4:00 pm, Wednesday 11 March 2026, Lagos time" (the R3 lot page and list wording), or null. */
function format_deadline_lagos_long(?string $ts): ?string {
    $d = parse_timestamp($ts);
    return $d ? $d->setTimezone(lagos_tz())->format('g:i a, l j F Y') . ', Lagos time' : null;
}

/** Whole days until the deadline, rounded up (1 = within a day), or null with no deadline. */
function auction_days_left(?string $deadline, DateTimeInterface $now): ?int {
    $d = parse_timestamp($deadline);
    if ($d === null) return null;
    return max(1, (int) ceil(($d->getTimestamp() - $now->getTimestamp()) / 86400));
}

/** "10% deposit", "₦5,000,000 deposit" or "deposit not stated". */
function auction_deposit_short(array $lot): string {
    if (stated($lot['deposit_percent'] ?? null) !== null) {
        return rtrim(rtrim((string) $lot['deposit_percent'], '0'), '.') . '% deposit';
    }
    if (stated($lot['deposit_amount_kobo'] ?? null) !== null) {
        return format_kobo((int) $lot['deposit_amount_kobo'], $lot['event_currency'] ?? 'NGN') . ' deposit';
    }
    return 'deposit not stated';
}

/** "Sealed paper bids · 10% deposit", from the stored fields only. */
function auction_how_line(array $lot): string {
    return (AUCTION_BID_METHOD_LABEL[$lot['bid_method'] ?? ''] ?? NOT_STATED) . ' · ' . auction_deposit_short($lot);
}

/** Who published the source notice: sources.name, or else the source link's host. */
function auction_publisher(array $lot): ?string {
    $name = stated($lot['source_name'] ?? null);
    if ($name !== null) return $name;
    $u = auction_source_link($lot);
    $host = $u !== null ? parse_url($u, PHP_URL_HOST) : null;
    return is_string($host) && $host !== '' ? preg_replace('/^www\./i', '', strtolower($host)) : null;
}

/** The source link with its publisher, for list rows. Every lot keeps this. */
function auction_source_line(array $lot): string {
    $u = auction_source_link($lot);
    if ($u === null) return '<p class="hd-auc-src">Source notice: ' . value_or_not_stated(null) . '</p>';
    $pub = auction_publisher($lot);
    return '<p class="hd-auc-src"><a href="' . h($u) . '" target="_blank" rel="noopener">Source notice</a>'
        . ($pub !== null ? ' <span class="hd-auc-pub">published by ' . h($pub) . '</span>' : '') . '</p>';
}

/** The link where a lot's result was published, or null. */
function auction_result_source(array $lot): ?string {
    $u = stated($lot['result_source_url'] ?? null);
    return ($u !== null && preg_match('#^https?://#i', $u)) ? $u : null;
}

/** The sold price a public page may show: only when the result is recorded with where it was published. */
function auction_public_sold_price(array $lot, string $eff) {
    return ($eff === 'sold' && auction_result_source($lot) !== null) ? ($lot['sold_price_kobo'] ?? null) : null;
}

/** The result line, with "where it was published" when recorded. */
function auction_result_html(array $lot, string $eff): string {
    $u = auction_result_source($lot);
    $html = h(auction_lot_result_text($eff, auction_public_sold_price($lot, $eff), $lot['currency'] ?? 'NGN'));
    if (in_array($eff, ['sold', 'unsold'], true) && $u !== null) {
        $html .= ' (<a href="' . h($u) . '" target="_blank" rel="noopener">where it was published</a>)';
    }
    return $html;
}

// ---------------------------------------------------------------------
// House drawings (from the House mockup), shown when a lot has no photo
// ---------------------------------------------------------------------

const AUCTION_DRAWING_FOR_TYPE = [
    'land' => 'land', 'terraced_house' => 'terrace', 'bungalow' => 'bungalow', 'flat' => 'block',
    'duplex' => 'duplex', 'detached_house' => 'villa', 'semi_detached_house' => 'villa',
];
const AUCTION_DRAWING_TONES = [
    'day' => ['sky' => '#cfe6ec', 'sun' => '#fff3c4', 'far' => '#a9cbb4', 'wall' => '#fbf6ea', 'shade' => '#e6dbc4'],
    'dusk' => ['sky' => '#ffd9a8', 'sun' => '#ff9b54', 'far' => '#d9a77c', 'wall' => '#fff4e2', 'shade' => '#ecc9a0'],
    'clear' => ['sky' => '#a9d3e6', 'sun' => '#ffe08a', 'far' => '#7fb39a', 'wall' => '#ffffff', 'shade' => '#dbe4e4'],
];

/** Drawing kind from the stored property type; anything else (commercial, mixed use, other, not stated) gets the duplex. */
function auction_drawing_kind(array $lot): string {
    return AUCTION_DRAWING_FOR_TYPE[$lot['property_type'] ?? ''] ?? 'duplex';
}

/** Tone (day, dusk, clear) from the lot number, for variety only. */
function auction_drawing_tone(array $lot): string {
    $n = (string) ($lot['lot_number'] ?? '');
    $i = ctype_digit($n) ? (int) $n : crc32($n);
    return array_keys(AUCTION_DRAWING_TONES)[abs($i) % 3];
}

/** The inline SVG drawing. Decorative: hidden from screen readers, so nobody takes it for a photo. */
function auction_house_svg(string $kind, string $tone): string {
    $shapes = [
        'duplex' => '<circle cx="330" cy="58" r="24" fill="{sun}"/><path d="M0 176c50-30 96-22 140-8s90-26 150-14 80 6 110 0v106H0z" fill="{far}"/><rect y="212" width="400" height="48" fill="#c98a5e"/><path d="M0 232h400v28H0z" fill="#b4734a"/><path d="M66 214c-2-40 0-74 6-104l6 1c-4 32-5 66-3 103z" fill="#7a5a3c"/><path d="M74 110c-22-14-40-8-50 10 18-8 34-8 50-6-14 6-24 18-24 34 8-16 16-24 27-30 4 14 14 24 30 28-8-12-14-20-22-32 14-2 26 4 36 16-4-22-22-34-44-24 4-10 12-16 24-18-14-6-26 2-27 22z" fill="#1f6b45"/><rect x="118" y="92" width="196" height="122" fill="{wall}"/><path d="M250 92h64v122h-64z" fill="{shade}"/><path d="M104 82h224v13H104z" fill="#26332d"/><path d="M118 95h196v7H118z" fill="#00000022"/><rect x="132" y="108" width="62" height="38" fill="#26414a"/><path d="M132 108h62l-40 38h-22z" fill="#47707c"/><rect x="264" y="110" width="34" height="34" fill="#26414a"/><path d="M264 110h34l-24 34h-10z" fill="#3d626d"/><path d="M112 150h144v9H112z" fill="#26332d"/><path d="M124 136h78v14h-78z" fill="#ffffff66"/><path d="M124 135h78v2h-78z" fill="#26332d"/><rect x="132" y="168" width="44" height="46" fill="#26414a"/><path d="M132 168h44l-30 46h-14z" fill="#47707c"/><rect x="196" y="166" width="30" height="48" fill="#8a4b26"/><circle cx="220" cy="191" r="2" fill="#ffc83d"/><rect x="258" y="170" width="50" height="44" fill="#26332d"/><path d="M258 178h50M258 187h50M258 196h50M258 205h50" stroke="#46564e" stroke-width="1.5"/><path d="M318 214c-4-16 6-28 18-26 6-12 26-10 28 4 14 0 18 14 12 22z" fill="#1f6b45"/><path d="M340 214c0-10 8-18 18-16 12-2 20 8 18 16z" fill="#175438"/><path d="M0 214h400v4H0z" fill="#00000018"/>',
        'terrace' => '<circle cx="62" cy="60" r="22" fill="{sun}"/><path d="M0 170c70-24 130-10 200-14s140-16 200 0v104H0z" fill="{far}"/><rect y="212" width="400" height="48" fill="#a9b0a9"/><path d="M0 232h400v28H0z" fill="#8f9891"/><path d="M20 246h50M110 246h50M200 246h50M290 246h50" stroke="#ffffff" stroke-width="3"/><rect x="34" y="96" width="110" height="118" fill="{wall}"/><rect x="144" y="84" width="110" height="130" fill="{shade}"/><rect x="254" y="96" width="112" height="118" fill="{wall}"/><path d="M28 86h118v12H28zM140 74h118v12H140zM252 86h120v12H252z" fill="#6e2a16"/><path d="M50 112h34v32H50zM98 112h30v32H98zM160 102h34v36h-34zM208 102h30v36h-30zM270 112h34v32h-34zM318 112h32v32h-32z" fill="#26414a"/><path d="M50 112h34l-22 32H50zM160 102h34l-24 36h-10zM270 112h34l-22 32h-12z" fill="#47707c"/><path d="M34 154h110v6H34zM144 148h110v6H144zM254 154h112v6H254z" fill="#00000026"/><path d="M54 168h26v46H54zM164 164h26v50h-26zM274 168h26v46h-26z" fill="#8a4b26"/><path d="M94 172h40v42H94zM204 168h40v46h-40zM314 172h40v42h-40z" fill="#26332d"/><path d="M0 214c6-20 28-20 32 0zM368 214c4-18 28-18 32 0z" fill="#1f6b45"/>',
        'bungalow' => '<circle cx="318" cy="66" r="26" fill="{sun}"/><path d="M0 168c60-34 110-24 170-10s150-34 230-6v108H0z" fill="{far}"/><rect y="210" width="400" height="50" fill="#8fae6a"/><path d="M0 232h400v28H0z" fill="#779a55"/><path d="M176 212h44l34 48h-106z" fill="#e0c49c"/><rect x="74" y="142" width="250" height="70" fill="{wall}"/><path d="M230 142h94v70h-94z" fill="{shade}"/><path d="M56 146 112 90h176l56 56z" fill="#a33d1c"/><path d="M230 90h58l56 56H230z" fill="#842f14"/><path d="M74 146h250v7H74z" fill="#00000022"/><rect x="96" y="164" width="48" height="30" fill="#26414a"/><path d="M96 164h48l-28 30H96z" fill="#47707c"/><rect x="184" y="160" width="28" height="52" fill="#6b3a1e"/><rect x="250" y="164" width="50" height="30" fill="#26414a"/><path d="M275 164v30M120 164v30" stroke="#ffffff" stroke-width="2"/><path d="M340 212c-8-34 8-62 24-62s30 28 20 62z" fill="#1f6b45"/><path d="M364 150c16 0 30 28 20 62h-18z" fill="#175438"/><path d="M20 212c-4-18 8-30 20-26 12-4 24 10 18 26z" fill="#1f6b45"/>',
        'block' => '<circle cx="70" cy="70" r="24" fill="{sun}"/><path d="M20 120h50v100H20zM340 96h44v124h-44zM300 134h30v86h-30z" fill="{far}"/><rect y="214" width="400" height="46" fill="#a9b0a9"/><path d="M0 234h400v26H0z" fill="#8f9891"/><rect x="112" y="40" width="130" height="176" fill="{wall}"/><rect x="242" y="40" width="52" height="176" fill="{shade}"/><path d="M104 32h198v11H104z" fill="#26332d"/><path d="M126 58h40v22h-40zM184 58h40v22h-40zM126 98h40v22h-40zM184 98h40v22h-40zM126 138h40v22h-40zM184 138h40v22h-40zM256 58h24v22h-24zM256 98h24v22h-24zM256 138h24v22h-24z" fill="#26414a"/><path d="M126 58h40l-24 22h-16zM184 98h40l-24 22h-16zM126 138h40l-24 22h-16z" fill="#47707c"/><path d="M120 82h110v7H120zM120 122h110v7H120zM120 162h110v7H120z" fill="#0b5d3b"/><rect x="158" y="180" width="38" height="36" fill="#26414a"/><path d="M150 174h54v7h-54z" fill="#26332d"/><path d="M58 216c-6-26 6-44 20-44s28 18 20 44zM308 216c-4-20 6-32 18-32s22 12 18 32z" fill="#1f6b45"/>',
        'land' => '<circle cx="300" cy="62" r="26" fill="{sun}"/><path d="M0 150c60-30 120-26 190-10s140-24 210-4v124H0z" fill="{far}"/><path d="M0 158c100-12 260-10 400 0v102H0z" fill="#8fae6a"/><path d="M0 214c120-14 280-10 400 4v42H0z" fill="#779a55"/><path d="M112 168h176l60 68H52z" fill="#c98a5e"/><path d="M112 168h176l60 68H52z" fill="none" stroke="#ffffff" stroke-width="3" stroke-dasharray="9 7"/><path d="M108 146h8v26h-8zM284 146h8v26h-8zM46 208h10v32H46zM344 208h10v32h-10z" fill="#ffffff"/><path d="M108 146h8v8h-8zM284 146h8v8h-8zM46 208h10v9H46zM344 208h10v9h-10z" fill="#b93a16"/><path d="M12 168c-4-30 8-50 20-50s28 20 20 50zM352 160c-4-26 8-44 20-44s26 18 20 44z" fill="#1f6b45"/>',
        'villa' => '<circle cx="336" cy="58" r="22" fill="{sun}"/><path d="M0 160c70-40 130-26 190-12s140-30 210-4v116H0z" fill="{far}"/><rect x="88" y="98" width="224" height="114" fill="{wall}"/><path d="M236 98h76v114h-76z" fill="{shade}"/><path d="M72 102 122 54h156l50 48z" fill="#7b3420"/><path d="M236 54h42l50 48h-92z" fill="#622614"/><path d="M158 102l42-32 42 32z" fill="#f6efe2"/><path d="M164 102h10v90h-10zM226 102h10v90h-10z" fill="#ffffff"/><path d="M104 116h40v28h-40zM184 116h32v28h-32zM256 116h38v28h-38z" fill="#26414a"/><path d="M104 116h40l-24 28h-16zM184 116h32l-20 28h-12z" fill="#47707c"/><path d="M0 184h150v32H0zM252 184h148v32H252z" fill="#e6dcc8"/><path d="M0 180h150v6H0zM252 180h148v6H252z" fill="#bfae8f"/><path d="M150 176h8v40h-8zM244 176h8v40h-8z" fill="#8d7c5f"/><path d="M160 184v32M170 184v32M180 184v32M190 184v32M201 184v32M212 184v32M222 184v32M233 184v32M158 190h86" stroke="#26332d" stroke-width="3"/><rect y="214" width="400" height="46" fill="#c98a5e"/><path d="M0 234h400v26H0z" fill="#b4734a"/><path d="M22 182c-6-28 6-46 20-46s28 18 20 46zM350 182c-6-28 4-42 18-42s26 14 20 42z" fill="#1f6b45"/>',
    ];
    $kind = isset($shapes[$kind]) ? $kind : 'duplex';
    $t = AUCTION_DRAWING_TONES[$tone] ?? AUCTION_DRAWING_TONES['day'];
    $body = strtr($shapes[$kind], ['{sun}' => $t['sun'], '{far}' => $t['far'], '{wall}' => $t['wall'], '{shade}' => $t['shade']]);
    return '<svg class="hd-house hd-house-' . $kind . '" viewBox="0 0 400 260" preserveAspectRatio="xMidYMax slice" aria-hidden="true" focusable="false" style="background:' . $t['sky'] . '">' . $body . '</svg>';
}

/** The lot's public photo if one exists (it wins), otherwise its house drawing. */
function auction_lot_picture(array $lot): string {
    $p = stated($lot['photo_path'] ?? null);
    if ($p !== null && str_starts_with($p, '/uploads/')) {
        return '<img class="hd-house" src="' . h($p) . '" alt="Photo of auction lot ' . h($lot['lot_number']) . '" loading="lazy">';
    }
    return auction_house_svg(auction_drawing_kind($lot), auction_drawing_tone($lot));
}

/** Shared <head> for the auction pages (fonts, icons, styles.css then redesign.css). */
function public_page_head(string $title, string $description, string $canonical, string $ldJson = ''): string {
    return '<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . h($title) . '</title>
<meta name="description" content="' . h($description) . '">
<meta name="robots" content="index, follow">
<meta name="theme-color" content="#073d27">
<link rel="canonical" href="' . h($canonical) . '">

<meta property="og:type" content="website">
<meta property="og:site_name" content="Housedata.ng">
<meta property="og:title" content="' . h($title) . '">
<meta property="og:description" content="' . h($description) . '">
<meta property="og:url" content="' . h($canonical) . '">
<meta property="og:image" content="https://housedata.ng/assets/og-image.png">
<meta property="og:locale" content="en_NG">

<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,500;8..60,600;8..60,700&family=Inter:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">

<link rel="stylesheet" href="/styles.css?v=20260716">
' . site_chrome_head_html() . ($ldJson !== '' ? '<script type="application/ld+json">' . $ldJson . '</script>' . "\n" : '') . '</head>
<body class="ab-body hd-auc">
';
}

function auction_site_note(): string {
    return '<p class="auction-note">Housedata.ng lists public auction notices so buyers can find them in one place. '
        . 'We do not take bids, deposits or payments for auction lots: follow the instructions in the source notice.</p>';
}

/** One upcoming lot, in the Auctions mockup's row layout. */
function auction_upcoming_row_html(array $lot, DateTimeInterface $now): string {
    $d = parse_timestamp($lot['bid_deadline'] ?? null);
    $date = $d === null
        ? '<div class="hd-auc-date hd-auc-nodate">Date not stated</div>'
        : '<div class="hd-auc-date"><b>' . h($d->setTimezone(lagos_tz())->format('j')) . '</b><span>' . h($d->setTimezone(lagos_tz())->format('F Y')) . '</span></div>';
    $guide = ($lot['guide_price_kobo'] ?? null) !== null
        ? h(format_kobo((int) $lot['guide_price_kobo'], $lot['currency'] ?? 'NGN')) : value_or_not_stated(null);
    $days = auction_days_left($lot['bid_deadline'] ?? null, $now);
    $left = $days === null ? '' : '<span class="hd-auc-left">' . ($days > 1 ? 'Closes in ' . $days . ' days' : 'Closes within a day') . '</span>';
    $where = implode(' · ', array_filter([trim(auction_seller_short($lot)), stated($lot['state'] ?? null)], fn ($v) => $v !== null && $v !== ''));
    return '<article class="hd-auc-row">' . $date
        . '<div class="hd-auc-thumb">' . auction_lot_picture($lot) . '</div>'
        . '<div class="hd-auc-text"><span class="record-label">Auction lot</span><span class="hd-auc-status">' . h(AUCTION_STATUS_LABEL[$lot['effective_status'] ?? 'upcoming']) . '</span>'
        . '<h2><a href="' . h(auction_lot_path($lot['slug'])) . '">' . h(auction_lot_heading($lot)) . '</a></h2>'
        . '<p class="hd-auc-meta">' . h($where) . '</p>'
        . '<p class="hd-auc-how">' . h(auction_how_line($lot)) . '</p>'
        . auction_source_line($lot) . '</div>'
        . '<div class="hd-auc-guide"><span class="hd-auc-guide-k">Guide price</span><b>' . $guide . '</b>' . $left . '</div>'
        . '</article>';
}

/** Past lots grouped by sale, in the Auctions mockup's past layout. $allPast is every past lot (for the per-sale summary). */
function auction_past_sales_html(array $shown, array $allPast): string {
    $sales = [];
    foreach ($shown as $lot) $sales[(int) $lot['event_id']][] = $lot;
    $html = '';
    foreach ($sales as $eventId => $lots) {
        $first = $lots[0];
        $inSale = array_values(array_filter($allPast, fn ($l) => (int) $l['event_id'] === $eventId));
        $n = count($inSale);
        $date = format_date_lagos_long($first['bid_deadline'] ?? null);
        $title = (stated($first['event_title'] ?? null) ?? auction_seller_short($first) . ' sale')
            . ', ' . ($date !== null ? 'bids closed ' . $date : 'closing date not stated');
        $method = AUCTION_BID_METHOD_LABEL[$first['bid_method'] ?? ''] ?? null;
        $parts = [$n . ($n === 1 ? ' lot' : ' lots') . (count($lots) < $n ? ' (' . count($lots) . ' shown for this state)' : ''),
                  $method !== null ? lcfirst($method) : 'bid method not stated'];
        $parts[] = auction_deposit_short($first);
        $anyGuide = false;
        foreach ($inSale as $l) if (($l['guide_price_kobo'] ?? null) !== null) $anyGuide = true;
        if (!$anyGuide) $parts[] = 'no guide prices stated';
        $src = auction_source_link($first);
        $pub = auction_publisher($first);
        $notice = $src === null ? ' Source notice: ' . value_or_not_stated(null) . '.'
            : ' <a href="' . h($src) . '" target="_blank" rel="noopener">Read the published notice</a>' . ($pub !== null ? ' <span class="hd-auc-pub">(published by ' . h($pub) . ')</span>' : '');
        $html .= '<section class="hd-auc-sale"><div class="hd-auc-sale-box"><h2>' . h($title) . '</h2>'
            . '<p>' . h(ucfirst(implode(', ', $parts))) . '.' . $notice . '</p></div>';
        foreach ($lots as $lot) {
            $html .= '<div class="hd-auc-past-row"><span class="hd-auc-lotno">Lot ' . h($lot['lot_number']) . '</span>'
                . '<div class="hd-auc-past-text"><span class="record-label">Auction lot</span>'
                . '<a class="hd-auc-past-title" href="' . h(auction_lot_path($lot['slug'])) . '">' . h(auction_lot_heading($lot)) . '</a>'
                . '<span class="hd-auc-past-place">' . h(auction_lot_place($lot)) . '</span>'
                . auction_source_line($lot) . '</div>'
                . '<span class="hd-auc-result">' . auction_result_html($lot, $lot['effective_status']) . '</span></div>';
        }
        $html .= '</section>';
    }
    return $html;
}

function format_date_lagos_long(?string $ts): ?string {
    $d = parse_timestamp($ts);
    return $d ? $d->setTimezone(lagos_tz())->format('j F Y') : null;
}

/** /auctions — $tab is 'upcoming' or 'past'; $state filters to one state (unknown or empty = all). */
function auctions_list_html(array $lots, string $tab, DateTimeInterface $now, string $state = ''): string {
    $tab = $tab === 'past' ? 'past' : 'upcoming';
    $tabs = auction_tabs($lots, $now);
    $inTab = $tabs[$tab];
    $states = array_values(array_unique(array_filter(array_map(fn ($l) => stated($l['state'] ?? null), $inTab))));
    sort($states, SORT_STRING);
    if (!in_array($state, $states, true)) $state = '';
    $shown = $state === '' ? $inTab : array_values(array_filter($inTab, fn ($l) => ($l['state'] ?? null) === $state));

    $canonical = SITE_ORIGIN . '/auctions' . ($tab === 'past' ? '?tab=past' : '');
    $title = $tab === 'past'
        ? 'Past property auctions in Nigeria — results — Housedata.ng'
        : 'Property auctions in Nigeria — upcoming lots — Housedata.ng';
    $description = $tab === 'past'
        ? 'Past auction lots from public notices by AMCON, NDIC, banks, courts and auctioneers in Nigeria, kept online with their results where published.'
        : 'Upcoming property auction lots in Nigeria from public notices by AMCON, NDIC, banks, courts and auctioneers, closing date first.';

    if ($tab === 'upcoming') {
        $items = '';
        foreach ($shown as $lot) $items .= auction_upcoming_row_html($lot, $now);
        if ($items === '') {
            $items = '<p class="hd-auc-empty">No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.</p>';
        }
    } else {
        $items = auction_past_sales_html($shown, $inTab);
        if ($items === '') $items = '<p class="hd-auc-empty">No past auction lots yet.</p>';
    }

    $tabLink = fn (string $t, string $label, int $n) => '<a href="' . ($t === 'past' ? '/auctions?tab=past' : '/auctions') . '"'
        . ($t === $tab ? ' aria-current="page"' : '') . '>' . h($label) . ' (' . $n . ')</a>';
    $options = '<option value="">All states</option>';
    foreach ($states as $s) $options .= '<option value="' . h($s) . '"' . ($s === $state ? ' selected' : '') . '>' . h($s) . '</option>';

    return public_page_head($title, $description, $canonical) . '
' . site_header_html('auctions', $tab === 'upcoming') . '
<section class="hd-auc-band">
  <div class="hd-auc-band-inner">
    <h1>Property auctions, by closing date</h1>
    <p>Public notices split into single properties, each linked to its source. Free to read.</p>
  </div>
</section>

<main class="hd-auc-main">
  <div class="hd-auc-bar">
    <nav class="hd-auc-tabs" aria-label="Auction lists">' . $tabLink('upcoming', 'Upcoming', count($tabs['upcoming'])) . $tabLink('past', 'Past sales', count($tabs['past'])) . '</nav>
    <form class="hd-auc-filter" action="/auctions" method="get">' . ($tab === 'past' ? '<input type="hidden" name="tab" value="past">' : '') . '<label for="auc-state">State</label><select id="auc-state" name="state">' . $options . '</select><button type="submit">Show</button></form>
  </div>
  <div class="hd-auc-list hd-auc-list-' . $tab . '">' . $items . '</div>
  ' . auction_site_note() . '
</main>

' . site_footer_html() . '
</body>
</html>
';
}

/** One label-and-value row of "What the notice says". $valueHtml is already escaped. */
function auction_fact(string $label, string $valueHtml, bool $long = false): string {
    return '<div class="hd-lot-fact"><dt>' . h($label) . '</dt><dd' . ($long ? ' class="hd-lot-long"' : '') . '>' . $valueHtml . '</dd></div>';
}

/** /auction/{slug} — one lot, with the other lots in the same sale. */
function auction_lot_html(array $lot, array $siblings, DateTimeInterface $now): string {
    $eff = auction_lot_effective_status($lot['status'], $lot['bid_deadline'] ?? null, $now);
    $currency = $lot['currency'] ?? 'NGN';
    $title = auction_lot_title($lot);
    $description = auction_lot_meta_description($lot, $now);
    $canonical = auction_lot_url($lot['slug']);
    $heading = auction_lot_heading($lot);
    $open = $eff === 'upcoming';

    $deadline = format_deadline_lagos_long($lot['bid_deadline'] ?? null);
    $days = auction_days_left($lot['bid_deadline'] ?? null, $now);
    $whenLabel = !$open ? 'Bids closed' : ($days === null ? 'Bids close' : ($days > 1 ? 'Bids close in ' . $days . ' days' : 'Bids close within a day'));
    $deadlineHtml = $deadline === null ? value_or_not_stated(null) : h($deadline) . ($open ? '' : ' (closed)');

    // "Lagos. Lot 2 of 11, AMCON."
    $inSale = false;
    foreach ($siblings as $s) if ($s['slug'] === $lot['slug']) $inSale = true;
    $lotOf = 'Lot ' . $lot['lot_number'] . ($inSale ? ' of ' . count($siblings) : '');
    $line = implode('. ', array_filter([stated($lot['state'] ?? null), $lotOf . ', ' . auction_seller_short($lot)])) . '.';

    $source = auction_source_link($lot);
    $publisher = auction_publisher($lot);
    $sourceHtml = $source === null ? value_or_not_stated(null)
        : '<a class="hd-lot-src" href="' . h($source) . '" target="_blank" rel="noopener">' . h(preg_replace('#^https?://(www\.)?#i', '', strlen($source) > 70 ? substr($source, 0, 67) . '…' : $source)) . '</a>'
          . ($publisher !== null ? '<br><span class="hd-auc-pub">Published by ' . h($publisher) . '</span>' : '');
    if (($lot['original_status'] ?? '') === 'original_not_found') {
        $sourceHtml .= '<br><span class="auction-note">Original not found: this is a copy of the notice published by a notice site. We could not find '
            . h(auction_seller_short($lot)) . '&rsquo;s own copy.</span>';
    }

    $contactHtml = $lot['has_contact_conflict']
        ? '<div class="auction-flag">Not shown. The phone numbers in this notice differ between its sections, so we do not publish any of them as correct. Check the source notice and confirm with the seller before you rely on a number.</div>'
        : 'See the source notice.';

    $facts = auction_fact('Result', auction_result_html($lot, $eff))
        . auction_fact('Record', 'Auction lot from a public notice')
        . auction_fact('Seller', value_or_not_stated($lot['seller_body']))
        . auction_fact('Auctioneer', value_or_not_stated($lot['auctioneer'] ?? null))
        . auction_fact('Sale', value_or_not_stated($lot['event_title'] ?? null))
        . auction_fact('Lot number', h($lot['lot_number']))
        . auction_fact('Property type', value_or_not_stated(PROPERTY_TYPE_LABEL[$lot['property_type'] ?? ''] ?? null))
        . auction_fact('Address', value_or_not_stated($lot['address_text'] ?? null))
        . auction_fact('Area', value_or_not_stated($lot['area'] ?? null))
        . auction_fact('LGA', value_or_not_stated($lot['lga'] ?? null))
        . auction_fact('State', value_or_not_stated($lot['state'] ?? null))
        . auction_fact('Description', multiline_or_not_stated($lot['description'] ?? null), true)
        . auction_fact('Title documents', value_or_not_stated(null))
        . auction_fact('Guide price', ($lot['guide_price_kobo'] ?? null) !== null ? h(format_kobo((int) $lot['guide_price_kobo'], $currency)) : value_or_not_stated(null))
        . auction_fact('Bid deadline', $deadlineHtml)
        . auction_fact('Deposit', value_or_not_stated(auction_deposit_text($lot)))
        . auction_fact('Bid method', value_or_not_stated(AUCTION_BID_METHOD_LABEL[$lot['bid_method'] ?? ''] ?? null))
        . auction_fact('How to bid', multiline_or_not_stated($lot['how_to_bid'] ?? null), true)
        . auction_fact('Contacts', $contactHtml, true)
        . auction_fact('Source notice', $sourceHtml, true);

    $others = '';
    foreach ($siblings as $s) {
        if ($s['slug'] === $lot['slug']) continue;
        $others .= '<li><span class="hd-auc-lotno">Lot ' . h($s['lot_number']) . '</span><a href="' . h(auction_lot_path($s['slug'])) . '">' . h(auction_lot_heading($s)) . '</a></li>';
    }
    $othersHtml = $others === '' ? '' : '<section class="hd-lot-others"><h2>Other lots in this sale</h2><ul>' . $others . '</ul></section>';

    $ld = json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'Place',
        'name' => $heading,
        'url' => $canonical,
        'address' => array_filter([
            '@type' => 'PostalAddress',
            'addressLocality' => stated($lot['area'] ?? null),
            'addressRegion' => stated($lot['state'] ?? null),
            'addressCountry' => 'NG',
        ]),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

    $button = $source === null ? ''
        : '<div class="hd-lot-btns"><a class="hd-lot-btn-outline" href="' . h($source) . '" target="_blank" rel="noopener">See source notice</a></div>';

    return public_page_head($title, $description, $canonical, $ld) . '
' . site_header_html('auctions') . '
<div class="hd-lot-top">
  <div class="hd-lot-art">' . auction_lot_picture($lot) . '</div>
  <div class="hd-lot-panel">
    <a class="hd-lot-back" href="/auctions' . ($open ? '' : '?tab=past') . '">All auctions</a>
    <p class="hd-lot-labels"><span class="record-label">Auction lot</span><span class="hd-lot-status">' . h(AUCTION_STATUS_LABEL[$eff]) . '</span></p>
    <h1>' . h($heading) . '</h1>
    <p class="hd-lot-line">' . h($line) . '</p>
    <p class="hd-lot-when-k">' . h($whenLabel) . '</p>
    <p class="hd-lot-when">' . ($deadline === null ? NOT_STATED : h($deadline)) . '</p>
    ' . $button . '
  </div>
</div>

<main class="hd-auc-main hd-lot-main">
  <h2>What the notice says</h2>
  <dl class="hd-lot-facts">' . $facts . '</dl>
  ' . $othersHtml . '
  ' . auction_site_note() . '
</main>

' . site_footer_html() . '
</body>
</html>
';
}

/** Shared by auctions.php and auction.php. */
function send_page_unavailable(): void {
    http_response_code(503);
    header('Retry-After: 300');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo "Housedata.ng is temporarily unavailable. Please try again in a few minutes.\n";
    exit;
}

function send_page_not_found(string $root): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    readfile($root . '/404.html');
    exit;
}
