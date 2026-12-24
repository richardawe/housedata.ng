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
const AUCTION_STATUS_CLASS = [
    'upcoming' => 'progress', 'closed' => 'completed', 'sold' => 'completed', 'unsold' => 'completed',
    'withdrawn' => 'announced', 'result_not_published' => 'completed',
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
           sd.address AS source_document_address
    FROM auction_lots l
    JOIN auction_events e ON e.id = l.event_id
    LEFT JOIN properties p ON p.id = l.property_id
    LEFT JOIN source_documents sd ON sd.id = e.source_document_id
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
        . ($eff === 'upcoming' ? '' : 'Result: ' . auction_lot_result_text($eff, $lot['sold_price_kobo'] ?? null, $lot['currency'] ?? 'NGN') . '.');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 297)) . '…' : $text;
}

function page_row(string $label, string $valueHtml): string {
    return '<div class="popup-row estate-page-row"><span class="k">' . h($label) . '</span><span>' . $valueHtml . '</span></div>';
}

function multiline_or_not_stated($value): string {
    $v = stated($value);
    return $v === null ? value_or_not_stated(null) : nl2br(h($v), false);
}

/** Shared <head> for the auction pages: same fonts, icons and stylesheet as the estate page. */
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
' . site_chrome_head_html() . '<style>
  /* Auction pages only: the estate page card, plus tabs and a lot list. */
  .estate-page-card { background: var(--surface); border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 10px; padding: 20px; }
  .estate-page-card .popup-name { font-size: 22px; }
  .estate-page-row { font-size: 14px; }
  .estate-page-row .k { width: 120px; flex-shrink: 0; }
  .record-label { display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--green-deep); background: var(--green-tint); border-radius: 999px; padding: 3px 10px; margin-right: 6px; }
  .auction-tabs { display: flex; gap: 8px; margin: 0 0 18px; }
  .auction-tab { font-weight: 600; font-size: 14px; padding: 7px 16px; border-radius: 999px; border: 1px solid var(--line-strong); color: var(--green-deep); text-decoration: none; background: var(--surface); }
  .auction-tab[aria-current="page"] { background: var(--green-deep); border-color: var(--green-deep); color: #fff; }
  .auction-list { list-style: none; margin: 0; padding: 0; }
  .auction-item { margin-bottom: 14px; }
  .auction-item .popup-name a { color: inherit; }
  .auction-note { font-size: 12.5px; color: var(--ink-soft); }
  .auction-flag { font-size: 13px; background: #fbf3e2; border: 1px solid #ecd9ad; border-radius: 8px; padding: 8px 10px; margin: 8px 0; }
</style>
' . ($ldJson !== '' ? '<script type="application/ld+json">' . $ldJson . '</script>' . "\n" : '') . '</head>
<body class="ab-body">
';
}

function auction_site_note(): string {
    return '<p class="auction-note">Housedata.ng lists public auction notices so buyers can find them in one place. '
        . 'We do not take bids, deposits or payments for auction lots: follow the instructions in the source notice.</p>';
}

/** /auctions — $tab is 'upcoming' or 'past'. */
function auctions_list_html(array $lots, string $tab, DateTimeInterface $now): string {
    $tab = $tab === 'past' ? 'past' : 'upcoming';
    $tabs = auction_tabs($lots, $now);
    $shown = $tabs[$tab];
    $canonical = SITE_ORIGIN . '/auctions' . ($tab === 'past' ? '?tab=past' : '');
    $title = $tab === 'past'
        ? 'Past property auctions in Nigeria — results — Housedata.ng'
        : 'Property auctions in Nigeria — upcoming lots — Housedata.ng';
    $description = $tab === 'past'
        ? 'Past auction lots from public notices by AMCON, NDIC, banks, courts and auctioneers in Nigeria, kept online with their results where published.'
        : 'Upcoming property auction lots in Nigeria from public notices by AMCON, NDIC, banks, courts and auctioneers, closing date first.';

    $items = '';
    foreach ($shown as $lot) {
        $eff = $lot['effective_status'];
        $deadline = format_deadline_lagos($lot['bid_deadline'] ?? null);
        $guide = ($lot['guide_price_kobo'] ?? null) !== null
            ? h(format_kobo((int) $lot['guide_price_kobo'], $lot['currency'] ?? 'NGN')) : value_or_not_stated(null);
        $items .= '<li class="auction-item"><article class="estate-page-card">'
            . '<span class="record-label">Auction lot</span>'
            . '<span class="popup-status status-' . h(AUCTION_STATUS_CLASS[$eff]) . '">' . h(AUCTION_STATUS_LABEL[$eff]) . '</span>'
            . '<p class="popup-name"><a href="' . h(auction_lot_path($lot['slug'])) . '">' . h(auction_lot_heading($lot)) . '</a></p>'
            . '<p class="popup-area">' . h($lot['seller_body']) . '</p>'
            . page_row($eff === 'upcoming' ? 'Bids close' : 'Bids closed', value_or_not_stated($deadline))
            . page_row('Guide price', $guide)
            . ($eff === 'upcoming' ? '' : page_row('Result', h(auction_lot_result_text($eff, $lot['sold_price_kobo'] ?? null, $lot['currency'] ?? 'NGN'))))
            . '</article></li>';
    }
    if ($items === '') {
        $items = '<li class="auction-item"><p class="auction-note">'
            . ($tab === 'past' ? 'No past auction lots yet.' : 'No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.')
            . '</p></li>';
    }

    $tabLink = fn (string $t, string $label, int $n) => '<a class="auction-tab" href="' . ($t === 'past' ? '/auctions?tab=past' : '/auctions') . '"'
        . ($t === $tab ? ' aria-current="page"' : '') . '>' . h($label) . ' (' . $n . ')</a>';

    return public_page_head($title, $description, $canonical) . '
' . site_header_html('auctions', $tab === 'upcoming') . '
<header class="site-header">
  <div class="header-inner">
    <div class="header-text">
      <p class="eyebrow">Housedata.ng &middot; Auctions</p>
      <h1>' . ($tab === 'past' ? 'Past auctions' : 'Upcoming auctions') . '</h1>
      <p class="strap">Auction lots from public notices, closing date first. Past lots stay online.</p>
    </div>
  </div>
</header>

<main class="ab-main">
  <nav class="auction-tabs" aria-label="Auction lists">' . $tabLink('upcoming', 'Upcoming', count($tabs['upcoming'])) . $tabLink('past', 'Past', count($tabs['past'])) . '</nav>
  <ul class="auction-list">' . $items . '</ul>
  ' . auction_site_note() . '
  <p class="ab-back"><a href="/estates">&larr; Housedata.ng map</a></p>
</main>

' . site_footer_html() . '
</body>
</html>
';
}

/** /auction/{slug} — one lot, with the other lots in the same sale. */
function auction_lot_html(array $lot, array $siblings, DateTimeInterface $now): string {
    $eff = auction_lot_effective_status($lot['status'], $lot['bid_deadline'] ?? null, $now);
    $currency = $lot['currency'] ?? 'NGN';
    $title = auction_lot_title($lot);
    $description = auction_lot_meta_description($lot, $now);
    $canonical = auction_lot_url($lot['slug']);
    $heading = auction_lot_heading($lot);
    $place = implode(' &middot; ', array_map('h', place_parts($lot, ['area', 'lga', 'state'])));

    $deadline = format_deadline_lagos($lot['bid_deadline'] ?? null);
    $deadlineHtml = $deadline === null ? value_or_not_stated(null)
        : h($deadline) . ($eff === 'upcoming' ? '' : ' &mdash; closed');

    $source = auction_source_link($lot);
    $sourceHtml = $source === null ? value_or_not_stated(null)
        : '<a href="' . h($source) . '" target="_blank" rel="noopener">' . h(preg_replace('#^https?://(www\.)?#i', '', strlen($source) > 70 ? substr($source, 0, 67) . '…' : $source)) . '</a>';
    if (($lot['original_status'] ?? '') === 'original_not_found') {
        $sourceHtml .= '<br><span class="auction-note">Original not found: this is a copy of the notice published by a notice site. We could not find '
            . h(auction_seller_short($lot)) . '&rsquo;s own copy.</span>';
    }

    $contactHtml = $lot['has_contact_conflict']
        ? '<div class="auction-flag">Not shown. The phone numbers in this notice differ between its sections, so we do not publish any of them as correct. Check the source notice and confirm with the seller before you rely on a number.</div>'
        : 'See the source notice.';

    $resultHtml = h(auction_lot_result_text($eff, $lot['sold_price_kobo'] ?? null, $currency));
    if (in_array($eff, ['sold', 'unsold'], true) && ($u = stated($lot['result_source_url'] ?? null)) && preg_match('#^https?://#i', $u)) {
        $resultHtml .= ' (<a href="' . h($u) . '" target="_blank" rel="noopener">where it was published</a>)';
    }

    $rows = page_row('Record', 'Auction lot from a public notice')
        . page_row('Seller', value_or_not_stated($lot['seller_body']))
        . page_row('Auctioneer', value_or_not_stated($lot['auctioneer'] ?? null))
        . page_row('Sale', value_or_not_stated($lot['event_title'] ?? null))
        . page_row('Lot number', h($lot['lot_number']))
        . page_row('Property type', value_or_not_stated(PROPERTY_TYPE_LABEL[$lot['property_type'] ?? ''] ?? null))
        . page_row('Address', value_or_not_stated($lot['address_text'] ?? null))
        . page_row('Area', value_or_not_stated($lot['area'] ?? null))
        . page_row('LGA', value_or_not_stated($lot['lga'] ?? null))
        . page_row('State', value_or_not_stated($lot['state'] ?? null))
        . page_row('Description', multiline_or_not_stated($lot['description'] ?? null))
        . page_row('Title documents', value_or_not_stated(null))
        . page_row('Guide price', ($lot['guide_price_kobo'] ?? null) !== null ? h(format_kobo((int) $lot['guide_price_kobo'], $currency)) : value_or_not_stated(null));

    $bidRows = page_row('Bid deadline', $deadlineHtml)
        . page_row('Deposit', value_or_not_stated(auction_deposit_text($lot)))
        . page_row('Bid method', value_or_not_stated(AUCTION_BID_METHOD_LABEL[$lot['bid_method'] ?? ''] ?? null))
        . page_row('How to bid', multiline_or_not_stated($lot['how_to_bid'] ?? null))
        . page_row('Contacts', $contactHtml)
        . page_row('Source notice', $sourceHtml);

    $others = '';
    foreach ($siblings as $s) {
        if ($s['slug'] === $lot['slug']) continue;
        $others .= '<li><a href="' . h(auction_lot_path($s['slug'])) . '">' . h(auction_lot_heading($s)) . '</a></li>';
    }
    $othersHtml = $others === '' ? '' : '<section class="ab-section estate-page-card"><div class="popup-enquire-label">Other lots in this sale</div><ul>' . $others . '</ul></section>';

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

    return public_page_head($title, $description, $canonical, $ld) . '
' . site_header_html('auctions') . '
<header class="site-header">
  <div class="header-inner">
    <div class="header-text">
      <p class="eyebrow">Housedata.ng &middot; Auction lot</p>
      <h1>' . h($heading) . '</h1>
      <p class="strap">' . $place . '</p>
    </div>
  </div>
</header>

<main class="ab-main">
  <section class="ab-section estate-page-card">
    <span class="record-label">Auction lot</span>
    <span class="popup-status status-' . h(AUCTION_STATUS_CLASS[$eff]) . '">' . h(AUCTION_STATUS_LABEL[$eff]) . '</span>
    <p class="popup-name">' . h($heading) . '</p>
    <p class="popup-area">' . $place . '</p>
    ' . page_row('Result', $resultHtml) . '
    ' . $rows . '
    <div class="popup-enquire">
      <div class="popup-enquire-label">Bidding</div>
      ' . $bidRows . '
    </div>
  </section>
  ' . $othersHtml . '
  ' . auction_site_note() . '
  <p class="ab-back"><a href="/auctions' . ($eff === 'upcoming' ? '' : '?tab=past') . '">&larr; All ' . ($eff === 'upcoming' ? 'upcoming' : 'past') . ' auctions</a></p>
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
