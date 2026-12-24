<?php
/**
 * Rebuild Phase 2 tests: auctions entered by hand.
 *
 * Part 1 calls api/_auctions.php directly (no database): closing in Lagos
 * time, "Result not published", money, contact conflicts, name removal,
 * page rendering and the sitemap.
 *
 * Part 2 spins up a throwaway local Postgres cluster and PHP's built-in
 * web server (scripts/dev-router.php standing in for .htaccess) in a temp
 * folder: migration 0007 and its rollback, the AMCON seed, the admin page
 * and API (admin allowed; signed-out, non-admin, no CSRF and no source
 * refused), /auctions tabs, /auction/{slug} and its 404, and the sitemap.
 * No live database or setting is touched. Skips itself if no local
 * Postgres binaries are found.
 *
 *   php tests/auctions_test.php
 */
require __DIR__ . '/_harness.php';
require __DIR__ . '/../api/_auctions.php';

$repo = realpath(__DIR__ . '/..');

function assert_contains(string $needle, string $haystack, string $message = ''): void {
    if (strpos($haystack, $needle) === false) {
        throw new Exception(($message ? "$message: " : '') . 'expected to find ' . var_export($needle, true));
    }
}

function assert_not_contains(string $needle, string $haystack, string $message = ''): void {
    if (strpos($haystack, $needle) !== false) {
        throw new Exception(($message ? "$message: " : '') . 'did not expect ' . var_export($needle, true));
    }
}

function assert_throws(callable $fn, string $contains = ''): void {
    try { $fn(); } catch (InvalidArgumentException $e) {
        if ($contains !== '') assert_contains($contains, $e->getMessage());
        return;
    }
    throw new Exception('expected an InvalidArgumentException');
}

function page_meta(string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($doc);
    $canon = $xp->query("//link[@rel='canonical']/@href")->item(0);
    $desc = $xp->query("//meta[@name='description']/@content")->item(0);
    return [
        'title' => $doc->getElementsByTagName('title')->item(0)->textContent ?? null,
        'description' => $desc ? $desc->nodeValue : null,
        'canonical' => $canon ? $canon->nodeValue : null,
        'text' => $doc->textContent,
    ];
}

function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }

$baseLot = [
    'id' => 1, 'slug' => 'amcon-auction-2026-03-11-lot-3-okota-lagos', 'lot_number' => '3',
    'description' => 'Six bedroom detached house. Occupied by Chief Example Borrower.',
    'guide_price_kobo' => null, 'sold_price_kobo' => null, 'currency' => 'NGN', 'status' => 'upcoming',
    'result_source_url' => null, 'result_recorded_at' => null, 'updated_at' => '2026-12-24 10:00:00+00',
    'property_type' => 'detached_house', 'state' => 'Lagos', 'lga' => null, 'area' => 'Okota',
    'address_text' => 'No. 24, Example Street, Okota, Lagos.',
    'event_id' => 1, 'event_slug' => 'amcon-auction-2026-03-11', 'event_title' => 'AMCON auction sales of properties (11 lots)',
    'seller_body' => 'Asset Management Corporation of Nigeria (AMCON)', 'seller_body_kind' => 'amcon', 'auctioneer' => null,
    'bid_deadline' => '2026-03-11 15:00:00+00', 'deposit_percent' => '10.00', 'deposit_amount_kobo' => null, 'event_currency' => 'NGN',
    'bid_method' => 'sealed_paper', 'how_to_bid' => "Sealed bids.\nBid box at 67 Marina.", 'source_url' => 'https://notices.example/amcon-11-lots/',
    'original_status' => 'original_not_found', 'private_terms' => '["Chief Example Borrower"]', 'has_contact_conflict' => 't',
    'source_document_address' => null,
];

// ---------------------------------------------------------------------
// Part 1: rules and rendering (no database)
// ---------------------------------------------------------------------

test('closing: a lot is upcoming before the deadline and closed from the deadline on', function () {
    $deadline = lagos_local_to_instant('2026-03-11T16:00'); // 4:00 pm Lagos = 15:00 UTC
    assert_same('2026-03-11T16:00:00+01:00', $deadline);
    assert_same('upcoming', auction_lot_effective_status('upcoming', $deadline, utc('2026-03-11 14:59:59')));
    assert_same('closed', auction_lot_effective_status('upcoming', $deadline, utc('2026-03-11 15:00:00')));
    assert_same('closed', auction_lot_effective_status('upcoming', $deadline, utc('2026-12-24 12:00:00')));
    assert_same('upcoming', auction_lot_effective_status('upcoming', null, utc('2030-01-01')), 'no deadline stated');
});

test('closing: a Lagos deadline that falls on a different date in UTC', function () {
    // 00:30 on 1 June in Lagos is 23:30 on 31 May in UTC.
    $deadline = lagos_local_to_instant('2026-06-01T00:30');
    assert_same('2026-05-31T23:30:00+00:00', (new DateTimeImmutable($deadline))->setTimezone(new DateTimeZone('UTC'))->format('c'));
    // 23:15 UTC on 31 May: still before the deadline.
    assert_same('upcoming', auction_lot_effective_status('upcoming', $deadline, utc('2026-05-31 23:15')));
    // 23:45 UTC on 31 May: the UTC date is still 31 May, but it is 00:45 on 1 June in Lagos: closed.
    assert_same('closed', auction_lot_effective_status('upcoming', $deadline, utc('2026-05-31 23:45')));
    assert_same('12:30 am, Monday 1 June 2026 (Lagos time)', format_deadline_lagos('2026-05-31 23:30:00+00'));
    // And a stored value in another offset means the same instant.
    assert_same('closed', auction_lot_effective_status('upcoming', '2026-06-01 00:30:00+01', utc('2026-05-31 23:30')));
});

test('closing: a recorded result is kept whatever the deadline', function () {
    foreach (['sold', 'unsold', 'withdrawn', 'result_not_published'] as $s) {
        assert_same($s, auction_lot_effective_status($s, '2099-01-01 00:00:00+00', utc('2026-01-01')));
    }
    assert_same('closed', auction_lot_effective_status('closed', '2099-01-01 00:00:00+00', utc('2026-01-01')));
});

test('result: a closed lot with no published result says "Result not published", never an estimate', function () {
    assert_same('Result not published', auction_lot_result_text('closed', null));
    assert_same('Result not published', auction_lot_result_text('result_not_published', null));
    assert_same('Sold for ₦45,000,000', auction_lot_result_text('sold', 4500000000));
    assert_same('Sold (price not published)', auction_lot_result_text('sold', null));
    assert_same('Not sold', auction_lot_result_text('unsold', null));
});

test('deadline entry: bad or impossible dates are refused', function () {
    assert_same(null, lagos_local_to_instant(''));
    assert_throws(fn () => lagos_local_to_instant('11/03/2026 4pm'));
    assert_throws(fn () => lagos_local_to_instant('2026-02-30T10:00'), 'not a real date');
    assert_same('2026-03-11T16:00', instant_to_lagos_local('2026-03-11 15:00:00+00'));
});

test('money: naira entered, integer kobo stored, no floats', function () {
    assert_same(2500000000, naira_to_kobo('25,000,000'));
    assert_same(150, naira_to_kobo('1.5'));
    assert_same(1999, naira_to_kobo('₦19.99'));
    assert_same(null, naira_to_kobo('  '));
    assert_throws(fn () => naira_to_kobo('25 million'));
    assert_throws(fn () => naira_to_kobo('0'));
    assert_same('₦25,000,000', format_kobo(2500000000));
});

test('contacts: differing phone numbers between sections are flagged; spacing alone is not', function () {
    $contacts = parse_contacts_text("Lot table | Osy Kamalu & Associates | 0704 590 2963, 0803 627 4306 | a@example.com\n"
        . "Bidding process | Osy Kamalu & Associates | 0704 224 2223, 0803 627 4306\n"
        . "Lot table | Tope Ojo & Tunde Olonisakin | 08033271497\n"
        . "Inspection | Tope Ojo & Tunde Olonisakin | 0803 327 1497\n"
        . "Inspection | Other Agent | +234 803 000 0000\n"
        . "Lot table | Other Agent | 0803 000 0000\n");
    $flags = auction_contact_conflicts($contacts);
    assert_same(1, count($flags));
    assert_same('contact_conflict', $flags[0]['code']);
    assert_contains('Osy Kamalu & Associates', $flags[0]['detail']);
    assert_contains('0704 590 2963', $flags[0]['detail']);
    assert_contains('0704 224 2223', $flags[0]['detail']);
    assert_throws(fn () => parse_contacts_text('just a name'));
});

test('admin input: an event with no source link is refused', function () {
    $ok = ['title' => 'T', 'sellerBody' => 'AMCON', 'sellerBodyKind' => 'amcon', 'sourceUrl' => 'https://example.com/notice'];
    assert_same('https://example.com/notice', auction_validate_event($ok)['source_url']);
    assert_throws(fn () => auction_validate_event(array_merge($ok, ['sourceUrl' => ''])), 'source link is required');
    assert_throws(fn () => auction_validate_event(array_merge($ok, ['sourceUrl' => 'javascript:alert(1)'])), 'http(s)');
    assert_throws(fn () => auction_validate_event(array_merge($ok, ['sellerBodyKind' => 'pawnshop'])));
    assert_throws(fn () => auction_validate_lot(['lotNumber' => '1', 'state' => 'Atlantis']), 'Nigerian state');
    assert_throws(fn () => auction_validate_lot(['lotNumber' => '1', 'state' => 'Lagos', 'soldPriceNaira' => '100']), 'only');
    [$p, $l] = auction_validate_lot(['lotNumber' => '1', 'state' => 'Lagos']);
    assert_same(null, $l['guide_price_kobo'], 'no guide price unless entered');
});

test('lot page: own title, description, canonical, "Auction lot" label', function () use ($baseLot) {
    $lot = auction_public_row($baseLot);
    $html = auction_lot_html($lot, [$lot], utc('2026-12-24 12:00'));
    $m = page_meta($html);
    assert_same('Lot 3: Detached house in Okota, Lagos — AMCON auction — Housedata.ng', $m['title']);
    assert_same('https://housedata.ng/auction/amcon-auction-2026-03-11-lot-3-okota-lagos', $m['canonical']);
    assert_contains('Auction lot 3 offered by Asset Management Corporation of Nigeria (AMCON)', $m['description']);
    assert_contains('Bids closed 11 Mar 2026. Guide price: Not stated. Result: Result not published.', $m['description']);
    assert_contains('<h1>Lot 3: Detached house in Okota, Lagos</h1>', $html);
    assert_not_contains('<header class="site-header">', $html, 'no old green title banner');
    assert_contains('<span class="record-label">Auction lot</span>', $html);
});

test('lot page: seller, deadline, deposit, how to bid, source link, result', function () use ($baseLot) {
    $html = auction_lot_html(auction_public_row($baseLot), [], utc('2026-12-24 12:00'));
    $text = page_meta($html)['text'];
    assert_contains('Asset Management Corporation of Nigeria (AMCON)', $text);
    assert_contains('4:00 pm, Wednesday 11 March 2026, Lagos time (closed)', $text);
    assert_contains('10% of the bid amount', $text);
    assert_contains('Sealed paper bids', $text);
    assert_contains('Bid box at 67 Marina.', $text);
    assert_contains('href="https://notices.example/amcon-11-lots/"', $html);
    assert_contains('Original not found', $text);
    assert_contains('Result not published', $text);
    assert_contains('Guide priceNot stated', $text);
    assert_contains('Title documentsNot stated', $text);
    assert_contains('AuctioneerNot stated', $text);
    assert_contains('phone numbers in this notice differ', $text);
    assert_not_contains('tel:', $html);
    assert_not_contains('₦', $html, 'no price invented');
});

test('lot page: borrowers\' and occupants\' names are removed', function () use ($baseLot) {
    $html = auction_lot_html(auction_public_row($baseLot), [], utc('2026-12-24 12:00'));
    assert_not_contains('Chief Example Borrower', $html);
    assert_contains('Occupied by [name removed].', $html);
});

test('lot page: an open lot says when bids close; text is escaped', function () use ($baseLot) {
    $lot = auction_public_row(array_merge($baseLot, ['bid_deadline' => '2027-01-15 15:00:00+00', 'address_text' => '<script>x</script>']));
    $html = auction_lot_html($lot, [], utc('2026-12-24 12:00'));
    assert_contains('Open for bids', $html);
    assert_contains('Bids close 15 Jan 2027', page_meta($html)['description']);
    assert_not_contains('Result not published', $html);
    assert_not_contains('<script>x', $html);
});

test('/auctions render: upcoming soonest first, past most recent first, counts on tabs', function () use ($baseLot) {
    $lots = [];
    foreach ([['a', '2027-02-01 10:00:00+00'], ['b', '2027-01-01 10:00:00+00'], ['c', null], ['d', '2026-03-11 15:00:00+00'], ['e', '2026-06-01 10:00:00+00']] as $i => [$s, $d]) {
        $lots[] = auction_public_row(array_merge($baseLot, ['id' => $i, 'slug' => "lot-$s", 'lot_number' => (string) ($i + 1), 'bid_deadline' => $d]));
    }
    $now = utc('2026-12-24 12:00');
    $up = auctions_list_html($lots, 'upcoming', $now);
    preg_match_all('#href="/auction/(lot-[a-z])"#', $up, $m);
    assert_same(['lot-b', 'lot-a', 'lot-c'], $m[1]);
    assert_contains('Upcoming (3)', $up);
    assert_contains('Past sales (2)', $up);
    assert_same('https://housedata.ng/auctions', page_meta($up)['canonical']);
    $past = auctions_list_html($lots, 'past', $now);
    preg_match_all('#href="/auction/(lot-[a-z])"#', $past, $m);
    assert_same(['lot-e', 'lot-d'], $m[1]);
    assert_same(2, substr_count($past, 'Result not published'));
    assert_same('https://housedata.ng/auctions?tab=past', page_meta($past)['canonical']);
    assert_true(page_meta($past)['title'] !== page_meta($up)['title'], 'each tab has its own title');
});

// --- R3: Auctions, Lot and PhoneLot mockups --------------------------

/** Lots for the R3 list tests: two past (Lagos, Enugu) and two upcoming (Lagos, Kaduna). */
function r3_lots(array $base): array {
    $mk = fn (int $id, string $slug, string $n, ?string $d, array $x = []) => auction_public_row(array_merge($base,
        ['id' => $id, 'slug' => $slug, 'lot_number' => $n, 'bid_deadline' => $d, 'source_name' => 'Naija Business (tenders and notices)'], $x));
    return [
        $mk(1, 'past-lagos', '1', '2026-03-11 15:00:00+00'),
        $mk(2, 'past-enugu', '2', '2026-03-11 15:00:00+00', ['state' => 'Enugu', 'area' => 'GRA', 'property_type' => 'semi_detached_house']),
        $mk(3, 'up-lagos', '1', '2027-01-14 15:00:00+00', ['event_id' => 2, 'property_type' => 'land', 'guide_price_kobo' => 18000000000]),
        $mk(4, 'up-kaduna', '2', '2027-01-21 15:00:00+00', ['event_id' => 2, 'state' => 'Kaduna', 'area' => 'Kaduna South', 'property_type' => 'flat', 'deposit_percent' => null, 'bid_method' => null]),
    ];
}

test('R3 /auctions: rust band, no green banner, joined tabs with counts and aria-current', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    foreach (['upcoming', 'past'] as $tab) {
        $html = auctions_list_html(r3_lots($baseLot), $tab, $now);
        assert_contains('<section class="hd-auc-band">', $html, $tab);
        assert_contains('<h1>Property auctions, by closing date</h1>', $html, $tab);
        assert_contains('<p>Public notices split into single properties, each linked to its source. Free to read.</p>', $html, $tab);
        assert_not_contains('<header class="site-header">', $html, "$tab: no old green title banner");
        assert_contains('<body class="ab-body hd-auc">', $html, $tab);
        assert_true(strpos($html, '<header class="hd-header">') < strpos($html, 'hd-auc-band'), "$tab: band under the shared header");
        $cur = $tab === 'past' ? '<a href="/auctions">Upcoming (2)</a><a href="/auctions?tab=past" aria-current="page">Past sales (2)</a>'
                               : '<a href="/auctions" aria-current="page">Upcoming (2)</a><a href="/auctions?tab=past">Past sales (2)</a>';
        assert_contains('<nav class="hd-auc-tabs" aria-label="Auction lists">' . $cur . '</nav>', $html, $tab);
        assert_contains(auction_site_note(), $html, $tab);
    }
});

test('R3 /auctions: state filter is a plain GET form listing only the states in the tab; unknown state shows all', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    $up = auctions_list_html(r3_lots($baseLot), 'upcoming', $now);
    assert_contains('<form class="hd-auc-filter" action="/auctions" method="get"><label for="auc-state">State</label><select id="auc-state" name="state"><option value="">All states</option><option value="Kaduna">Kaduna</option><option value="Lagos">Lagos</option></select><button type="submit">Show</button></form>', $up);
    $past = auctions_list_html(r3_lots($baseLot), 'past', $now, 'Enugu');
    assert_contains('<input type="hidden" name="tab" value="past">', $past, 'keeps tab=past');
    assert_contains('<option value="Enugu" selected>Enugu</option><option value="Lagos">Lagos</option>', $past);
    assert_not_contains('Kaduna', $past, 'only states with lots in this tab');
    assert_contains('href="/auction/past-enugu"', $past);
    assert_not_contains('href="/auction/past-lagos"', $past);
    assert_contains('2 lots (1 shown for this state)', $past);
    assert_contains('Past sales (2)', $past, 'tab counts are not filtered');
    foreach (['Atlantis', '<script>', 'kaduna'] as $bad) {
        $all = auctions_list_html(r3_lots($baseLot), 'past', $now, $bad);
        assert_contains('href="/auction/past-lagos"', $all, $bad);
        assert_contains('href="/auction/past-enugu"', $all, $bad);
        assert_contains('<option value="">All states</option><option value="Enugu">', $all, $bad);
        assert_not_contains(' selected', $all, $bad);
        assert_not_contains('<script>', $all, $bad);
    }
});

test('R3 /auctions upcoming rows: date, drawing, label, heading link, seller · state, bid method and deposit, guide price, days left, source', function () use ($baseLot) {
    $html = auctions_list_html(r3_lots($baseLot), 'upcoming', utc('2026-12-24 12:00'));
    assert_same(2, substr_count($html, '<article class="hd-auc-row">'));
    assert_same(2, substr_count($html, '<span class="record-label">Auction lot</span>'));
    assert_contains('<div class="hd-auc-date"><b>14</b><span>January 2027</span></div>', $html);
    assert_contains('<h2><a href="/auction/up-lagos">Lot 1: Land in Okota, Lagos</a></h2><p class="hd-auc-meta">AMCON · Lagos</p><p class="hd-auc-how">Sealed paper bids · 10% deposit</p>', $html);
    assert_contains('<p class="hd-auc-how">Not stated · deposit not stated</p>', $html);
    assert_same(2, substr_count($html, '<span class="record-label">Auction lot</span><span class="hd-auc-status">Open for bids</span>'));
    assert_contains('<span class="hd-auc-guide-k">Guide price</span><b>₦180,000,000</b><span class="hd-auc-left">Closes in 22 days</span>', $html);
    assert_contains('<span class="hd-auc-guide-k">Guide price</span><b><span class="popup-no-contact">Not stated</span></b><span class="hd-auc-left">Closes in 29 days</span>', $html);
    assert_same(2, substr_count($html, '<p class="hd-auc-src"><a href="https://notices.example/amcon-11-lots/" target="_blank" rel="noopener">Source notice</a> <span class="hd-auc-pub">published by Naija Business (tenders and notices)</span></p>'));
    // within a day, and no deadline
    $soon = auction_public_row(array_merge($baseLot, ['bid_deadline' => '2026-12-24 20:00:00+00']));
    assert_contains('Closes within a day', auctions_list_html([$soon], 'upcoming', utc('2026-12-24 12:00')));
    $none = auctions_list_html([auction_public_row(array_merge($baseLot, ['bid_deadline' => null]))], 'upcoming', utc('2026-12-24 12:00'));
    assert_contains('<div class="hd-auc-date hd-auc-nodate">Date not stated</div>', $none);
    assert_not_contains('Closes in', $none);
});

test('R3 /auctions: honest empty state; past rows say "Result not published"', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    $past = [auction_public_row($baseLot)];
    $up = auctions_list_html($past, 'upcoming', $now);
    assert_contains('<p class="hd-auc-empty">No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.</p>', $up);
    assert_not_contains('Set an alert', $up);
    assert_not_contains('No result found yet', $up);
    $html = auctions_list_html($past, 'past', $now);
    assert_contains('<span class="hd-auc-lotno">Lot 3</span>', $html);
    assert_contains('<span class="hd-auc-result">Result not published</span>', $html);
    assert_not_contains('No result found yet', $html);
    // a sale where one lot has a guide price does not say "no guide prices stated"
    $two = r3_lots($baseLot);
    $two[1]['guide_price_kobo'] = 100000;
    assert_not_contains('no guide prices stated', auctions_list_html($two, 'past', $now));
    assert_contains('no guide prices stated', auctions_list_html(r3_lots($baseLot), 'past', $now));
});

test('R3 source and publisher: sources.name when stored, otherwise the source link host', function () use ($baseLot) {
    $named = auction_public_row(array_merge($baseLot, ['source_name' => 'Naija Business (tenders and notices)']));
    assert_same('Naija Business (tenders and notices)', auction_publisher($named));
    $host = auction_public_row(array_merge($baseLot, ['source_name' => null, 'source_url' => 'https://www.naijabusiness.com.ng/2026/02/x/']));
    assert_same('naijabusiness.com.ng', auction_publisher($host));
    $html = auction_lot_html($host, [], utc('2026-12-24 12:00'));
    assert_contains('<span class="hd-auc-pub">Published by naijabusiness.com.ng</span>', $html);
    assert_contains('<a class="hd-lot-btn-outline" href="https://www.naijabusiness.com.ng/2026/02/x/" target="_blank" rel="noopener">See source notice</a>', $html);
    assert_contains('>Source notice</a> <span class="hd-auc-pub">published by naijabusiness.com.ng</span>', auctions_list_html([$host], 'past', utc('2026-12-24 12:00')));
});

test('R3 house drawings: chosen from the property type, decorative, tone by lot number; a public photo wins', function () use ($baseLot) {
    $kinds = ['land' => 'land', 'terraced_house' => 'terrace', 'bungalow' => 'bungalow', 'flat' => 'block', 'duplex' => 'duplex',
              'detached_house' => 'villa', 'semi_detached_house' => 'villa', 'commercial' => 'duplex', 'mixed_use' => 'duplex', 'other' => 'duplex', null => 'duplex'];
    foreach ($kinds as $type => $kind) {
        $lot = auction_public_row(array_merge($baseLot, ['property_type' => $type === '' ? null : $type]));
        $svg = auction_lot_picture($lot);
        assert_contains('<svg class="hd-house hd-house-' . $kind . '" viewBox="0 0 400 260" preserveAspectRatio="xMidYMax slice" aria-hidden="true" focusable="false"', $svg, (string) $type);
        assert_not_contains('role="img"', $svg);
        assert_not_contains('<img', $svg);
    }
    assert_same(['day', 'dusk', 'clear'], [auction_drawing_tone(['lot_number' => '3']), auction_drawing_tone(['lot_number' => '1']), auction_drawing_tone(['lot_number' => '2'])]);
    $html = auction_lot_html(auction_public_row($baseLot), [], utc('2026-12-24 12:00'));
    assert_contains('<div class="hd-lot-art"><svg class="hd-house hd-house-villa"', $html);
    $photo = auction_public_row(array_merge($baseLot, ['photo_path' => '/uploads/auctions/lot-3.jpg']));
    assert_contains('<div class="hd-lot-art"><img class="hd-house" src="/uploads/auctions/lot-3.jpg" alt="Photo of auction lot 3" loading="lazy"></div>', auction_lot_html($photo, [], utc('2026-12-24 12:00')));
    $offsite = auction_public_row(array_merge($baseLot, ['photo_path' => 'https://elsewhere.example/x.jpg']));
    assert_not_contains('elsewhere.example', auction_lot_html($offsite, [], utc('2026-12-24 12:00')));
});

test('R3 lot page: top band with All auctions, h1, state · Lot N of M · seller, status label, deadline and source button', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    $lot = auction_public_row(array_merge($baseLot, ['source_name' => 'Naija Business (tenders and notices)']));
    $sib = [auction_public_row(array_merge($baseLot, ['slug' => 'other-lot', 'lot_number' => '1'])),
            auction_public_row(array_merge($baseLot, ['slug' => 'second-lot', 'lot_number' => '2'])), $lot];
    $html = auction_lot_html($lot, $sib, $now);
    $order = ['<header class="hd-header">', '<div class="hd-lot-top">', '<div class="hd-lot-art">', '<div class="hd-lot-panel">',
              '<a class="hd-lot-back" href="/auctions?tab=past">All auctions</a>',
              '<p class="hd-lot-labels"><span class="record-label">Auction lot</span><span class="hd-lot-status">Closed</span></p>',
              '<h1>Lot 3: Detached house in Okota, Lagos</h1>', '<p class="hd-lot-line">Lagos. Lot 3 of 3, AMCON.</p>',
              '<p class="hd-lot-when-k">Bids closed</p>', '<p class="hd-lot-when">4:00 pm, Wednesday 11 March 2026, Lagos time</p>',
              'See source notice</a>', '<h2>What the notice says</h2>', '<dl class="hd-lot-facts">',
              '<section class="hd-lot-others"><h2>Other lots in this sale</h2>', auction_site_note(), '<footer class="hd-footer">'];
    $last = -1;
    foreach ($order as $s) {
        $p = strpos($html, $s);
        assert_true($p !== false && $p > $last, "in order: $s");
        $last = $p;
    }
    assert_contains('<li><span class="hd-auc-lotno">Lot 1</span><a href="/auction/other-lot">Lot 1: Detached house in Okota, Lagos</a></li>', $html);
    // every fact the page showed before, in the label-and-value list
    preg_match_all('#<dt>([^<]+)</dt>#', $html, $m);
    assert_same(['Result', 'Record', 'Seller', 'Auctioneer', 'Sale', 'Lot number', 'Property type', 'Address', 'Area', 'LGA', 'State',
                 'Description', 'Title documents', 'Guide price', 'Bid deadline', 'Deposit', 'Bid method', 'How to bid', 'Contacts', 'Source notice'], $m[1]);
    assert_contains('<dt>Auctioneer</dt><dd><span class="popup-no-contact">Not stated</span></dd>', $html);
    assert_contains("Sealed bids.<br>\nBid box at 67 Marina.", $html, 'full how-to-bid text kept');
    assert_contains('Published by Naija Business (tenders and notices)', $html);
    // an open lot counts down and links back to the upcoming tab
    $open = auction_public_row(array_merge($baseLot, ['bid_deadline' => '2027-01-14 15:00:00+00']));
    $o = auction_lot_html($open, [], $now);
    assert_contains('<a class="hd-lot-back" href="/auctions">All auctions</a>', $o);
    assert_contains('<span class="hd-lot-status">Open for bids</span>', $o);
    assert_contains('<p class="hd-lot-when-k">Bids close in 22 days</p><p class="hd-lot-when">4:00 pm, Thursday 14 January 2027, Lagos time</p>', str_replace("\n    ", '', $o));
    assert_contains('<p class="hd-lot-line">Lagos. Lot 3, AMCON.</p>', $o, 'no "of M" without the sale list');
    $nd = auction_lot_html(auction_public_row(array_merge($baseLot, ['bid_deadline' => null])), [], $now);
    assert_contains('<p class="hd-lot-when">Not stated</p>', $nd);
    foreach (['sold' => 'Sold', 'unsold' => 'Unsold', 'withdrawn' => 'Withdrawn'] as $st => $label) {
        $x = auction_public_row(array_merge($baseLot, ['status' => $st, 'result_source_url' => 'https://bank.example/r.pdf']));
        assert_contains('<span class="hd-lot-status">' . $label . '</span>', auction_lot_html($x, [], $now));
    }
});

test('R3: a sold price shows only when the result is recorded with where it was published', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    $with = auction_public_row(array_merge($baseLot, ['status' => 'sold', 'sold_price_kobo' => 3000000000, 'result_source_url' => 'https://bank.example/results.pdf']));
    foreach ([auction_lot_html($with, [], $now), auctions_list_html([$with], 'past', $now)] as $html) {
        assert_contains('Sold for ₦30,000,000 (<a href="https://bank.example/results.pdf" target="_blank" rel="noopener">where it was published</a>)', $html);
    }
    $without = auction_public_row(array_merge($baseLot, ['status' => 'sold', 'sold_price_kobo' => 3000000000, 'result_source_url' => null]));
    foreach ([auction_lot_html($without, [], $now), auctions_list_html([$without], 'past', $now)] as $html) {
        assert_not_contains('₦30,000,000', $html);
        assert_contains('Sold (price not published)', $html);
    }
});

test('R3: omitted mockup features, no sample content, no contacts, no links to pages that do not exist', function () use ($baseLot) {
    $now = utc('2026-12-24 12:00');
    $lots = r3_lots($baseLot);
    $pages = [
        'upcoming' => auctions_list_html($lots, 'upcoming', $now), 'past' => auctions_list_html($lots, 'past', $now),
        'empty' => auctions_list_html([], 'upcoming', $now), 'lot' => auction_lot_html($lots[0], $lots, $now), 'open lot' => auction_lot_html($lots[2], $lots, $now),
    ];
    $banned = ['Get new lots by email', 'Alert me', 'type="email"', 'you@example.com', 'Watch this lot', 'Watching this lot', 'Before you bid',
               'Plan your bid', 'Your bid in naira', 'For sale nearby', 'Sample', 'sample', 'Verified', 'Title document seen', 'Seller identity checked',
               'Copy saved', 'saved copy', 'No result found yet', 'Set an alert', '6-bed detached house, Isolo', 'Bank recovery sale', '.dc.html', 'tel:', 'mailto:'];
    foreach ($pages as $name => $html) {
        foreach ($banned as $s) assert_not_contains($s, $html, $name);
        preg_match_all('#href="([^"]*)"#', $html, $m);
        foreach ($m[1] as $href) {
            assert_true(preg_match('#^(https?://[^/]+)?/?(for-sale|sell|account)(/|\?|$|\.|\#)#', $href) !== 1, "$name links to $href");
        }
        assert_not_contains('<header class="site-header">', $html, $name);
    }
});

test('sitemap: /auctions and one entry per lot after the estates; unchanged with no lots', function () {
    $xml = sitemap_xml([['id' => 'a-1', 'updated_at' => null]], [['slug' => 'amcon-lot-1', 'updated_at' => '2026-12-24 09:00:00+00'], ['slug' => 'Bad Slug', 'updated_at' => null]]);
    $locs = array_map('strval', simplexml_load_string($xml)->xpath('//*[local-name()="loc"]'));
    assert_same([
        'https://housedata.ng/', 'https://housedata.ng/access-bank.html', 'https://housedata.ng/submit.html',
        'https://housedata.ng/estate/a-1', 'https://housedata.ng/auctions', 'https://housedata.ng/auctions?tab=past',
        'https://housedata.ng/auction/amcon-lot-1',
    ], $locs);
    assert_same(sitemap_xml([['id' => 'a-1', 'updated_at' => null]]), sitemap_xml([['id' => 'a-1', 'updated_at' => null]], []));
});

// ---------------------------------------------------------------------
// Part 2: database, seed, admin and pages through a real web server
// ---------------------------------------------------------------------

function find_pg_bin(): ?string {
    $candidates = [];
    $out = @shell_exec('pg_config --bindir 2>/dev/null');
    if ($out) $candidates[] = trim($out);
    foreach (glob('/usr/lib/postgresql/*/bin') ?: [] as $dir) $candidates[] = $dir;
    foreach ($candidates as $dir) {
        if (is_executable("$dir/initdb") && is_executable("$dir/pg_ctl")) return $dir;
    }
    return null;
}

function free_port(): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function run(string $cmd): string {
    exec($cmd . ' 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException("command failed ($code): $cmd\n" . implode("\n", $out));
    return implode("\n", $out);
}

$pgBin = find_pg_bin();
if (!$pgBin) {
    test('database, seed, admin and page tests', function () { throw new SkipTest('no local Postgres (initdb/pg_ctl) found'); });
    test_summary();
}

$tmp = sys_get_temp_dir() . '/hd-auctions-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$asPg = '';
if (function_exists('posix_getuid') && posix_getuid() === 0) {
    run('chown -R postgres ' . escapeshellarg($tmp));
    $asPg = 'runuser -u postgres -- ';
}
$pgData = "$tmp/pgdata";
$pgSock = $tmp;
$pgPort = free_port();
$webPort = free_port();
$server = null;

register_shutdown_function(function () use (&$server, $asPg, $pgBin, $pgData, $tmp) {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @exec($asPg . escapeshellarg("$pgBin/pg_ctl") . ' -D ' . escapeshellarg($pgData) . ' -m immediate stop 2>&1');
    @exec('rm -rf ' . escapeshellarg($tmp));
});

run($asPg . escapeshellarg("$pgBin/initdb") . ' -A trust -U hd -D ' . escapeshellarg($pgData));
run($asPg . escapeshellarg("$pgBin/pg_ctl") . ' -D ' . escapeshellarg($pgData) . ' -w -l ' . escapeshellarg("$tmp/pg.log")
    . ' -o ' . escapeshellarg("-p $pgPort -k $pgSock -c listen_addresses=''") . ' start');
$conn = '-h ' . escapeshellarg($pgSock) . " -p $pgPort -U hd";
$psql = escapeshellarg("$pgBin/psql") . " -X -q -v ON_ERROR_STOP=1 $conn";
$pgDump = escapeshellarg("$pgBin/pg_dump") . " --schema-only --no-owner $conn";

$migrations = glob("$repo/db/migrations/*.sql");
$m0007 = "$repo/db/migrations/0007_auction_admin_fields.sql";
$rollback0007 = "$repo/db/rollback/0007_auction_admin_fields_rollback.sql";
$seed = "$repo/db/seeds/amcon_2026_02_notice.sql";
$upTo0006 = array_values(array_filter($migrations, fn ($f) => basename($f) < '0007'));

foreach (['hd', 'hd_phase1', 'hd_rollback'] as $db) run("$psql -d postgres -c " . escapeshellarg("CREATE DATABASE $db"));
foreach ($migrations as $f) run("$psql -d hd -f " . escapeshellarg($f));
foreach ($upTo0006 as $f) {
    run("$psql -d hd_phase1 -f " . escapeshellarg($f));
    run("$psql -d hd_rollback -f " . escapeshellarg($f));
}

$pdo = new PDO("pgsql:host=$pgSock;port=$pgPort;dbname=hd", 'hd', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function schema_lines(string $pgDump, string $db): array {
    return array_values(array_filter(explode("\n", run("$pgDump -d $db")), fn ($l) => !preg_match('/^\\\\(un)?restrict /', $l)));
}

test('migration 0007: rollback returns the schema exactly to Phase 1', function () use ($psql, $pgDump, $m0007, $rollback0007) {
    $phase1 = schema_lines($pgDump, 'hd_phase1');
    run("$psql -d hd_rollback -f " . escapeshellarg($m0007));
    assert_true($phase1 !== schema_lines($pgDump, 'hd_rollback'), '0007 should change the schema');
    run("$psql -d hd_rollback -f " . escapeshellarg($rollback0007));
    $after = schema_lines($pgDump, 'hd_rollback');
    $diff = array_merge(array_diff($phase1, $after), array_diff($after, $phase1));
    assert_same([], array_values(array_slice($diff, 0, 10)), 'schema lines that differ after rollback');
    assert_same(count($phase1), count($after));
    run("$psql -d hd_rollback -f " . escapeshellarg($m0007)); // applies again cleanly
});

test('migration 0007: admin-only fields hold their rules', function () use ($pdo) {
    $bad = [
        "INSERT INTO auction_events (title, seller_body, seller_body_kind, source_url, original_status) VALUES ('X', 'Y', 'other', 'https://e.x', 'maybe')",
        "INSERT INTO auction_events (title, seller_body, seller_body_kind, source_url, contacts) VALUES ('X', 'Y', 'other', 'https://e.x', '{}')",
        "INSERT INTO auction_events (title, seller_body, seller_body_kind) VALUES ('X', 'Y', 'other')",
    ];
    foreach ($bad as $sql) {
        $failed = false;
        try { $pdo->exec($sql); } catch (PDOException $e) { $failed = true; }
        assert_true($failed, "should have been refused: $sql");
    }
});

// --- AMCON seed -------------------------------------------------------

$seedOut1 = run("$psql -d hd -f " . escapeshellarg($seed));
$seedOut2 = run("$psql -d hd -f " . escapeshellarg($seed));

test('seed: the AMCON notice is one event with exactly 11 lots, and loading it twice adds nothing', function () use ($pdo, $seedOut2) {
    assert_same(1, (int) $pdo->query("SELECT count(*) FROM auction_events WHERE slug = 'amcon-auction-2026-03-11'")->fetchColumn());
    assert_same(11, (int) $pdo->query('SELECT count(*) FROM auction_lots')->fetchColumn());
    assert_same(11, (int) $pdo->query('SELECT count(*) FROM properties')->fetchColumn());
    assert_same(1, (int) $pdo->query('SELECT count(*) FROM source_documents')->fetchColumn());
    assert_contains('already loaded', $seedOut2);
    $nums = $pdo->query('SELECT lot_number FROM auction_lots ORDER BY lot_number::int')->fetchAll(PDO::FETCH_COLUMN);
    assert_same(array_map('strval', range(1, 11)), $nums);
});

test('seed: values from the notice — five states, 10% deposit, sealed paper bids, 4 pm 11 March 2026 Lagos time', function () use ($pdo) {
    $states = $pdo->query('SELECT state, count(*) AS n FROM properties GROUP BY state ORDER BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
    assert_same(['Enugu' => 6, 'Kaduna' => 1, 'Kogi' => 1, 'Lagos' => 2, 'Ogun' => 1], array_map('intval', $states));
    $e = $pdo->query("SELECT *, to_char(bid_deadline AT TIME ZONE 'Africa/Lagos', 'YYYY-MM-DD HH24:MI') AS lagos FROM auction_events")->fetch();
    assert_same('2026-03-11 16:00', $e['lagos']);
    assert_same('10.00', $e['deposit_percent']);
    assert_same(null, $e['deposit_amount_kobo']);
    assert_same('sealed_paper', $e['bid_method']);
    assert_same('amcon', $e['seller_body_kind']);
    assert_same('original_not_found', $e['original_status']);
    assert_same(null, $e['auctioneer'], 'the notice names no auctioneer');
});

test('seed: no guide, reserve or sold prices; nothing in price history', function () use ($pdo) {
    assert_same(0, (int) $pdo->query('SELECT count(*) FROM auction_lots WHERE guide_price_kobo IS NOT NULL OR sold_price_kobo IS NOT NULL')->fetchColumn());
    assert_same(0, (int) $pdo->query('SELECT count(*) FROM price_history')->fetchColumn());
    assert_same(11, (int) $pdo->query("SELECT count(*) FROM auction_lots WHERE status = 'upcoming'")->fetchColumn(), 'stored status untouched; closing is computed');
});

test('seed: the contact conflict is recorded, and matches the checker', function () use ($pdo) {
    $e = $pdo->query('SELECT contacts, review_flags FROM auction_events')->fetch();
    $flags = json_decode($e['review_flags'], true);
    assert_same(1, count($flags));
    assert_same('contact_conflict', $flags[0]['code']);
    assert_contains('0704 590 2963', $flags[0]['detail']);
    assert_contains('0704 224 2223', $flags[0]['detail']);
    assert_same(auction_contact_conflicts(json_decode($e['contacts'], true)), $flags, 'seed flag equals what the checker finds');
});

test('seed: every lot links to its source; the saved notice text matches its hash', function () use ($pdo, $repo) {
    $rows = $pdo->query('SELECT e.source_url, e.source_document_id, sd.address, sd.file_path, sd.content_hash, sd.byte_size
                         FROM auction_lots l JOIN auction_events e ON e.id = l.event_id JOIN source_documents sd ON sd.id = e.source_document_id')->fetchAll();
    assert_same(11, count($rows));
    $r = $rows[0];
    assert_same($r['source_url'], $r['address']);
    assert_contains('naijabusiness.com.ng', $r['source_url']);
    $file = "$repo/" . $r['file_path'];
    assert_true(is_file($file), 'saved notice text exists');
    assert_same($r['content_hash'], 'sha256:' . hash_file('sha256', $file));
    assert_same((int) $r['byte_size'], filesize($file));
    // The text really is the 11-lot notice the seed was taken from.
    $text = file_get_contents($file);
    for ($n = 1; $n <= 11; $n++) assert_true(preg_match('/^' . $n . ' \| /m', $text) === 1, "lot $n row in the saved notice");
    assert_contains('4:00 p.m. on Wednesday, March 11th, 2026', $text);
    $addresses = $pdo->query('SELECT address_text FROM properties')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($addresses as $a) assert_contains($a, $text, 'each address is word for word from the notice');
});

// --- Site copy + web server ------------------------------------------

$site = "$tmp/site";
foreach (['api', 'api/admin', 'scripts', 'dashboard'] as $d) mkdir("$site/$d", 0777, true);
foreach (glob("$repo/api/*.php") as $file) copy($file, "$site/api/" . basename($file));
foreach (glob("$repo/api/admin/*.php") as $file) copy($file, "$site/api/admin/" . basename($file));
foreach (['estate.php', 'auctions.php', 'auction.php', 'sitemap.php', 'index.html', 'index.php', 'estates.html', '404.html', 'sitemap.xml', 'app.js', 'styles.css',
          'dashboard/auctions.php', 'dashboard/auctions.js', 'scripts/dev-router.php'] as $file) copy("$repo/$file", "$site/$file");
file_put_contents("$site/api/mailer.php", '<?php function send_mail(string $to, string $subject, string $bodyHtml): bool { return true; }');
file_put_contents("$site/api/config.php", '<?php
define("DB_HOST", ' . var_export($pgSock, true) . ');
define("DB_PORT", "' . $pgPort . '");
define("DB_NAME", "hd");
define("DB_USER", "hd");
define("DB_PASS", "");
define("RATE_LIMIT_SALT", "auctions-test-salt");
define("SESSION_COOKIE_SECURE", false);
define("TURNSTILE_SITE_KEY", "");
define("TURNSTILE_SECRET_KEY", "");
');

$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$webPort", '-t', $site, "$site/scripts/dev-router.php"],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/web.log", 'a'], 2 => ['file', "$tmp/web.log", 'a']], $pipes);
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $webPort)) break;
    usleep(100000);
}

/** One HTTP request. $as: null (signed out), or a session token. */
function http(string $method, string $path, ?array $json = null, ?string $as = null, bool $csrf = true): array {
    global $webPort;
    $ch = curl_init("http://127.0.0.1:$webPort$path");
    $cookies = ['hd_csrf=test-csrf-token'];
    if ($as !== null) $cookies[] = 'hd_session=' . $as;
    $headers = ['Cookie: ' . implode('; ', $cookies)];
    if ($csrf) $headers[] = 'X-CSRF-Token: test-csrf-token';
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}

function make_session(PDO $pdo, string $email, bool $admin): string {
    $uid = (int) $pdo->query('INSERT INTO users (email, is_admin) VALUES (' . $pdo->quote($email) . ', ' . ($admin ? 'true' : 'false') . ') RETURNING id')->fetchColumn();
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO sessions (session_token_hash, user_id, expires_at) VALUES (:h, :u, now() + interval '1 day')")
        ->execute([':h' => hash('sha256', $token), ':u' => $uid]);
    return $token;
}

$adminToken = make_session($pdo, 'admin@example.com', true);
$userToken = make_session($pdo, 'user@example.com', false);
$amconSlug = $pdo->query("SELECT slug FROM auction_lots WHERE lot_number = '7'")->fetchColumn();

function count_rows(string $sql): int { global $pdo; return (int) $pdo->query($sql)->fetchColumn(); }

$future = (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->modify('+30 days')->format('Y-m-d\T16:00');
$sooner = (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->modify('+10 days')->format('Y-m-d\T10:00');
$newEvent = [
    'title' => 'Test Bank property auction', 'sellerBody' => 'Example Bank Plc', 'sellerBodyKind' => 'bank',
    'auctioneer' => 'Example Auctioneers Ltd', 'bidDeadline' => $future, 'depositPercent' => '10', 'bidMethod' => 'in_person',
    'howToBid' => 'Attend the auction in person.', 'sourceUrl' => 'https://bank.example/notices/auction.pdf', 'originalStatus' => 'original_found',
];
$newLots = [
    ['lotNumber' => '1', 'propertyType' => 'land', 'state' => 'Lagos', 'lga' => 'Ibeju-Lekki', 'area' => 'Akodo', 'address' => 'Plot 1, Example Road', 'description' => 'Bare land.'],
    ['lotNumber' => '2', 'propertyType' => 'flat', 'state' => 'FCT', 'area' => 'Gwarinpa', 'guidePriceNaira' => '45,000,000'],
    ['lotNumber' => '3', 'state' => 'Oyo'],
];

test('admin page: signed out or not an admin, it is refused; an admin gets the form', function () use ($adminToken, $userToken) {
    foreach ([null, $userToken] as $who) {
        $r = http('GET', '/dashboard/auctions.php', null, $who);
        assert_same(403, $r['status']);
        assert_contains('Admin sign-in required', $r['body']);
        assert_not_contains('id="a-form"', $r['body']);
    }
    $r = http('GET', '/dashboard/auctions.php', null, $adminToken);
    assert_same(200, $r['status']);
    assert_contains('id="a-form"', $r['body']);
    assert_contains('Source link *', $r['body']);
});

test('admin API: signed-out visitor and non-admin can neither read nor change anything', function () use ($userToken, $newEvent, $newLots) {
    $before = count_rows('SELECT count(*) FROM auction_events');
    foreach ([null, $userToken] as $who) {
        assert_same(403, http('GET', '/api/admin/auctions.php', null, $who)['status']);
        $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => $newEvent, 'lots' => $newLots], $who);
        assert_same(403, $r['status']);
        assert_same('forbidden', $r['json']['error'] ?? null);
        $lotId = count_rows('SELECT min(id) FROM auction_lots');
        assert_same(403, http('POST', '/api/admin/auctions.php', ['action' => 'remove_lot', 'lotId' => $lotId], $who)['status']);
    }
    assert_same($before, count_rows('SELECT count(*) FROM auction_events'));
    assert_same(11, count_rows('SELECT count(*) FROM auction_lots'));
});

test('admin API: a POST without the CSRF token is refused', function () use ($adminToken, $newEvent, $newLots) {
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => $newEvent, 'lots' => $newLots], $adminToken, false);
    assert_same(403, $r['status']);
    assert_same('csrf check failed', $r['json']['error'] ?? null);
    assert_same(1, count_rows('SELECT count(*) FROM auction_events'));
});

test('admin API: an event with no source link is refused and nothing is stored', function () use ($adminToken, $newEvent, $newLots) {
    foreach (['', '   ', 'not a link'] as $src) {
        $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => array_merge($newEvent, ['sourceUrl' => $src]), 'lots' => $newLots], $adminToken);
        assert_same(400, $r['status'], "source '$src'");
    }
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => array_diff_key($newEvent, ['sourceUrl' => 1]), 'lots' => $newLots], $adminToken);
    assert_same(400, $r['status']);
    assert_contains('source link is required', $r['json']['error']);
    assert_same(1, count_rows('SELECT count(*) FROM auction_events'));
    assert_same(11, count_rows('SELECT count(*) FROM properties'));
});

test('admin API: a bad lot rolls back the whole event', function () use ($adminToken, $newEvent) {
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => $newEvent,
        'lots' => [['lotNumber' => '1', 'state' => 'Lagos'], ['lotNumber' => '1', 'state' => 'Lagos']]], $adminToken);
    assert_same(409, $r['status']);
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => $newEvent, 'lots' => [['lotNumber' => '1']]], $adminToken);
    assert_same(400, $r['status']);
    assert_contains('lot 1: state is required', $r['json']['error']);
    assert_same(1, count_rows('SELECT count(*) FROM auction_events'));
});

$createdEventId = null;
test('admin API: an admin creates an event with several lots', function () use ($adminToken, $newEvent, $newLots, &$createdEventId) {
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'create_event', 'event' => $newEvent, 'lots' => $newLots], $adminToken);
    assert_same(201, $r['status'], $r['body']);
    $ev = $r['json']['event'];
    $createdEventId = $ev['id'];
    assert_same(3, count($ev['lots']));
    assert_same($newEvent['bidDeadline'], $ev['bid_deadline_lagos'], 'deadline read back in Lagos time');
    assert_same(['1', '2', '3'], array_column($ev['lots'], 'lot_number'));
    assert_same(4500000000, (int) $ev['lots'][1]['guide_price_kobo']);
    assert_same(null, $ev['lots'][0]['guide_price_kobo']);
    assert_same(1, count_rows("SELECT count(*) FROM price_history WHERE kind = 'guide' AND amount_kobo = 4500000000"));
    assert_same(2, count_rows('SELECT count(*) FROM auction_events'));
    assert_same((int) count_rows("SELECT id FROM users WHERE email = 'admin@example.com'"), count_rows("SELECT created_by FROM auction_events WHERE id = $createdEventId"));
    assert_true(auction_slug_is_valid($ev['lots'][0]['slug']), 'lot slug');
    // GET lists both events for the admin, with the AMCON contact conflict visible.
    $list = http('GET', '/api/admin/auctions.php', null, $adminToken)['json']['events'];
    assert_same(2, count($list));
    $amcon = array_values(array_filter($list, fn ($e) => $e['slug'] === 'amcon-auction-2026-03-11'))[0];
    assert_same('contact_conflict', $amcon['review_flags'][0]['code']);
    assert_same('closed', $amcon['lots'][0]['effective_status']);
});

test('admin API: an admin edits and removes lots, edits the event, and records a result', function () use ($adminToken, &$createdEventId, $sooner) {
    $ev = http('GET', "/api/admin/auctions.php?id=$createdEventId", null, $adminToken)['json']['event'];
    $lot3 = $ev['lots'][2];
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'update_lot', 'lotId' => $lot3['id'],
        'lot' => ['lotNumber' => '3', 'state' => 'Oyo', 'area' => 'Bodija', 'propertyType' => 'bungalow', 'description' => 'Bungalow.']], $adminToken);
    assert_same(200, $r['status'], $r['body']);
    assert_same('Bodija', $r['json']['event']['lots'][2]['area']);
    assert_same($lot3['slug'], $r['json']['event']['lots'][2]['slug'], 'slug stays the same after an edit');

    $r = http('POST', '/api/admin/auctions.php', ['action' => 'add_lot', 'eventId' => $createdEventId, 'lot' => ['lotNumber' => '4', 'state' => 'Kano']], $adminToken);
    assert_same(201, $r['status'], $r['body']);
    $lot4 = $r['json']['event']['lots'][3];
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'remove_lot', 'lotId' => $lot4['id']], $adminToken);
    assert_same(200, $r['status']);
    assert_same(3, count($r['json']['event']['lots']));
    assert_same(0, count_rows('SELECT count(*) FROM properties WHERE id = ' . (int) $lot4['property_id']), 'its property row goes too');

    // A sold price needs status sold and the link where the result was published.
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'update_lot', 'lotId' => $lot3['id'], 'lot' => ['lotNumber' => '3', 'state' => 'Oyo', 'soldPriceNaira' => '10000000']], $adminToken);
    assert_same(400, $r['status']);

    // Bring the deadline forward (still in the future), and add contacts that conflict.
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'update_event', 'eventId' => $createdEventId, 'event' => [
        'title' => 'Test Bank property auction', 'sellerBody' => 'Example Bank Plc', 'sellerBodyKind' => 'bank', 'auctioneer' => 'Example Auctioneers Ltd',
        'bidDeadline' => $sooner, 'depositPercent' => '10', 'bidMethod' => 'in_person', 'howToBid' => 'Attend the auction in person.',
        'sourceUrl' => 'https://bank.example/notices/auction.pdf', 'originalStatus' => 'original_found',
        'contactsText' => "Header | Example Auctioneers Ltd | 0803 111 1111\nFooter | Example Auctioneers Ltd | 0803 222 2222",
    ]], $adminToken);
    assert_same(200, $r['status'], $r['body']);
    assert_same('contact_conflict', $r['json']['event']['review_flags'][0]['code']);
    assert_same($sooner, $r['json']['event']['bid_deadline_lagos']);
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'update_event', 'eventId' => $createdEventId, 'event' => ['title' => 'x', 'sellerBody' => 'y', 'sellerBodyKind' => 'bank']], $adminToken);
    assert_same(400, $r['status'], 'editing cannot remove the source link either');
});

test('/auctions: upcoming tab lists open lots, closing date first; AMCON lots are not there', function () {
    $r = http('GET', '/auctions');
    assert_same(200, $r['status']);
    $m = page_meta($r['body']);
    assert_same('https://housedata.ng/auctions', $m['canonical']);
    assert_same('Property auctions in Nigeria — upcoming lots — Housedata.ng', $m['title']);
    assert_contains('Upcoming (3)', $r['body']);
    assert_contains('Past sales (11)', $r['body']);
    assert_not_contains('/auction/amcon-', $r['body']);
    assert_contains('Open for bids', $r['body']);
    assert_contains('Auction lot', $r['body']);
    assert_contains('₦45,000,000', $r['body'], 'a guide price an admin entered is shown');
    assert_same(2, substr_count($r['body'], 'Not stated'), 'two lots have no guide price');
});

test('/auctions?tab=past: the 11 AMCON lots, closed, each "Result not published"', function () use ($amconSlug) {
    $r = http('GET', '/auctions?tab=past');
    assert_same(200, $r['status']);
    $m = page_meta($r['body']);
    assert_same('https://housedata.ng/auctions?tab=past', $m['canonical']);
    assert_same(11, preg_match_all('#href="/auction/amcon-auction-2026-03-11-lot-#', $r['body']));
    assert_same(11, substr_count($r['body'], 'Result not published'));
    // One sale box for the notice: closing date, summary from stored fields, source with publisher.
    assert_same(1, substr_count($r['body'], '<div class="hd-auc-sale-box">'));
    assert_contains('<h2>AMCON auction sales of properties (11 lots), bids closed 11 March 2026</h2>', $r['body']);
    assert_contains('11 lots, sealed paper bids, 10% deposit, no guide prices stated.', $r['body']);
    assert_contains('>Read the published notice</a> <span class="hd-auc-pub">(published by Naija Business (tenders and notices))</span>', $r['body']);
    // Each lot row keeps its label, its source link and the publisher.
    assert_same(11, substr_count($r['body'], '<div class="hd-auc-past-row">'));
    assert_same(11, substr_count($r['body'], '<span class="record-label">Auction lot</span>'));
    assert_same(11, substr_count($r['body'], '>Source notice</a> <span class="hd-auc-pub">published by Naija Business (tenders and notices)</span>'));
    assert_not_contains('₦', $r['body'], 'no price invented');
    assert_contains('href="/auction/' . $amconSlug . '"', $r['body']);
    assert_same(200, http('GET', '/auctions/')['status']);
});

test('R3 /auctions?state=Enugu&tab=past: only the six Enugu lots; the filter lists the five states; unknown state shows all 11', function () {
    $r = http('GET', '/auctions?state=Enugu&tab=past');
    assert_same(200, $r['status']);
    assert_same(6, preg_match_all('#<a class="hd-auc-past-title" href="/auction/amcon-auction-2026-03-11-lot-#', $r['body']));
    assert_contains('11 lots (6 shown for this state), sealed paper bids, 10% deposit, no guide prices stated.', $r['body']);
    assert_contains('<option value="">All states</option><option value="Enugu" selected>Enugu</option><option value="Kaduna">Kaduna</option><option value="Kogi">Kogi</option><option value="Lagos">Lagos</option><option value="Ogun">Ogun</option></select>', $r['body']);
    assert_same('https://housedata.ng/auctions?tab=past', page_meta($r['body'])['canonical']);
    $all = http('GET', '/auctions?state=Nowhere&tab=past');
    assert_same(11, preg_match_all('#<a class="hd-auc-past-title" href="/auction/amcon-auction-2026-03-11-lot-#', $all['body']));
    assert_same(11, preg_match_all('#<a class="hd-auc-past-title" href=#', http('GET', '/auctions?tab=past&state[]=x')['body']), 'array input ignored');
});

test('/auction/{slug}: an AMCON lot page with seller, deadline, deposit, how to bid, source and result', function () use ($amconSlug) {
    $r = http('GET', '/auction/' . $amconSlug);
    assert_same(200, $r['status']);
    $m = page_meta($r['body']);
    assert_same('https://housedata.ng/auction/' . $amconSlug, $m['canonical']);
    assert_same('Lot 7: Detached house in GRA, Enugu — AMCON auction — Housedata.ng', $m['title']);
    assert_contains('Guide price: Not stated. Result: Result not published.', $m['description']);
    foreach (['Asset Management Corporation of Nigeria (AMCON)', '4:00 pm, Wednesday 11 March 2026, Lagos time (closed)', '10% of the bid amount',
              'Sealed paper bids', 'Plot 417 Tigris Crescent', 'Result not published', 'Original not found', 'Plot No. 3A Mount Street on Park Avenue',
              'phone numbers in this notice differ', 'Other lots in this sale'] as $s) {
        assert_contains($s, $m['text']);
    }
    assert_contains('href="https://www.naijabusiness.com.ng/2026/02/asset-management-corporation-of-nigeria-amcon-auction-sales-of-properties-11-lots/"', $r['body']);
    foreach (['0704 590 2963', '0704 224 2223', '0803 627 4306', '08033271497', 'tel:', 'osykamaluassociates@gmail.com'] as $s) {
        assert_not_contains($s, $r['body'], 'no contact is published');
    }
    assert_not_contains('₦', $r['body'], 'no price invented');
    // R3: top band, "Lot 7 of 11", publisher, house drawing (no photos are stored), no green banner
    assert_contains('<p class="hd-lot-line">Enugu. Lot 7 of 11, AMCON.</p>', $r['body']);
    assert_contains('<p class="hd-lot-when-k">Bids closed</p>', $r['body']);
    assert_contains('Published by Naija Business (tenders and notices)', $r['body']);
    assert_contains('<div class="hd-lot-art"><svg class="hd-house hd-house-villa"', $r['body']);
    assert_contains('<a class="hd-lot-back" href="/auctions?tab=past">All auctions</a>', $r['body']);
    assert_not_contains('<header class="site-header">', $r['body']);
    assert_same(0, count_rows('SELECT count(*) FROM media'));
});

test('/auction/{slug}: POST is refused with 405', function () use ($amconSlug) {
    assert_same(405, http('POST', '/auction/' . $amconSlug)['status']);
    assert_same(405, http('POST', '/auctions')['status']);
});

test('/auction/{slug}: unknown, malformed or upper-case slugs return 404', function () {
    foreach (['/auction/no-such-lot', '/auction/AMCON-auction', '/auction/bad%21slug', '/auction.php?slug=no-such-lot', '/auction/' . str_repeat('a', 121)] as $path) {
        $r = http('GET', $path);
        assert_same(404, $r['status'], $path);
        assert_contains("This page doesn't exist", $r['body'], $path);
    }
});

test('a published result shows on the lot page and moves the lot to Past', function () use ($adminToken, &$createdEventId) {
    $ev = http('GET', "/api/admin/auctions.php?id=$createdEventId", null, $adminToken)['json']['event'];
    $lot = $ev['lots'][0];
    $r = http('POST', '/api/admin/auctions.php', ['action' => 'update_lot', 'lotId' => $lot['id'], 'lot' => [
        'lotNumber' => '1', 'propertyType' => 'land', 'state' => 'Lagos', 'lga' => 'Ibeju-Lekki', 'area' => 'Akodo', 'address' => 'Plot 1, Example Road',
        'status' => 'sold', 'soldPriceNaira' => '30000000', 'resultSourceUrl' => 'https://bank.example/results.pdf']], $adminToken);
    assert_same(200, $r['status'], $r['body']);
    $page = http('GET', '/auction/' . $lot['slug']);
    assert_contains('Sold for ₦30,000,000', $page['body']);
    assert_contains('href="https://bank.example/results.pdf"', $page['body']);
    assert_contains('Past sales (12)', http('GET', '/auctions')['body']);
    assert_same(1, count_rows("SELECT count(*) FROM price_history WHERE kind = 'sold' AND amount_kobo = 3000000000"));
});

test('sitemap: estates, /auctions and every auction lot (past lots included)', function () use ($pdo) {
    $pdo->exec("INSERT INTO estates (id, name, state, lga, area, type, status, lat, lng, is_active) VALUES ('lagos-test-estate', 'Test Estate', 'Lagos', 'Ikeja', 'Ikeja', 'Private', 'Completed', 6.6, 3.3, true)");
    $r = http('GET', '/sitemap.xml');
    assert_same(200, $r['status']);
    $locs = array_map('strval', simplexml_load_string($r['body'])->xpath('//*[local-name()="loc"]'));
    $slugs = $pdo->query('SELECT slug FROM auction_lots')->fetchAll(PDO::FETCH_COLUMN);
    assert_same(3 + 1 + 2 + count($slugs), count($locs));
    assert_true(in_array('https://housedata.ng/estate/lagos-test-estate', $locs, true), 'estate still listed');
    assert_true(in_array('https://housedata.ng/auctions', $locs, true));
    foreach ($slugs as $s) assert_true(in_array("https://housedata.ng/auction/$s", $locs, true), "lot $s");
});

test('Phase 1 still works alongside: estate page, redirect, map at /estates (R2)', function () {
    assert_same(200, http('GET', '/estate/lagos-test-estate')['status']);
    $r = http('GET', '/?estate=lagos-test-estate');
    assert_same(301, $r['status']);
    assert_contains('id="map"', http('GET', '/estates')['body']);
});

test('R2 homepage: "Auctions closing next" lists only real upcoming lots, soonest first, linking to their pages', function () use ($pdo) {
    $now = new DateTimeImmutable('now');
    $all = auction_lots_fetch_all($pdo);
    $upcoming = auction_tabs($all, $now)['upcoming'];
    $body = http('GET', '/')['body'];
    assert_same(200, http('GET', '/')['status']);
    assert_contains('Auctions closing next', $body);
    assert_contains('<a class="hd-home-btn-white" href="/auctions">See the auction calendar</a>', $body);
    preg_match_all('#<a class="hd-home-lot" href="(/auction/[a-z0-9-]+)">#', $body, $m);
    $expected = array_map(fn ($l) => auction_lot_path($l['slug']), array_slice($upcoming, 0, 3));
    assert_same($expected, $m[1], 'homepage lots are the first three upcoming lots');
    if (!$upcoming) assert_contains('No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.', $body);
    foreach (['Sample lots', '6-bed detached house, Isolo', 'Block of 8 flats, Kaduna South', 'Warehouse and yard, Trans Amadi'] as $s) {
        assert_not_contains($s, $body);
    }
});

test_summary();
