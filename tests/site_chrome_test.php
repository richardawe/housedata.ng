<?php
/**
 * Redesign R1 tests: the shared top navigation bar and footer appear on
 * every page type in scope, the copies pasted into the static pages match
 * the PHP include exactly, nothing links to pages that do not exist yet,
 * and no mockup sample content made it onto the site. No database.
 *
 *   php tests/site_chrome_test.php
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

/** The one <header class="hd-header">…</header> / <footer class="hd-footer">…</footer> block in $html. */
function chrome_block(string $html, string $tag, string $class, string $where): string {
    $n = preg_match_all('#<' . $tag . ' class="' . $class . '">.*?</' . $tag . '>\n#s', $html, $m);
    assert_same(1, $n, "$where: exactly one .$class");
    return $m[0][0];
}

/** Markup with aria-current removed: the only part allowed to differ between pages. */
function without_current(string $html): string {
    return preg_replace('# aria-current="(page|true)"#', '', $html);
}

/** aria-current values in the header, as "Label=value". */
function current_marks(string $header): array {
    preg_match_all('#<a href="[^"]*" aria-current="(page|true)">([^<]+)</a>#', $header, $m, PREG_SET_ORDER);
    return array_map(fn ($x) => $x[2] . '=' . $x[1], $m);
}

function hrefs(string $html): array {
    preg_match_all('#href="([^"]*)"#', $html, $m);
    return $m[1];
}

$now = new DateTimeImmutable('2026-12-24 12:00', new DateTimeZone('UTC'));
$estateRow = [
    'id' => 'lagos-test-gardens', 'name' => 'Test Gardens Estate',
    'state' => 'Lagos', 'lga' => 'Ikorodu', 'area' => 'Igbogbo',
    'type' => 'Government', 'status' => 'Completed',
    'unit_types' => null, 'units_text' => null, 'price_range' => null,
    'agency_key' => null, 'agency_display_name' => null, 'agency_name' => null, 'agency_phone' => null,
    'agency_email' => null, 'agency_website' => null,
    'contact_name' => null, 'contact_phone' => null, 'contact_email' => null, 'contact_website' => null,
    'source_note' => 'Compiled from the agency website.',
    'verified' => false, 'verified_at' => null,
    'verified_photo1_path' => null, 'verified_photo2_path' => null, 'verified_photo3_path' => null,
    'verification_method' => null, 'verification_recorded_at' => null,
];
$lot = auction_public_row([
    'id' => 1, 'slug' => 'amcon-auction-2026-03-11-lot-3-okota-lagos', 'lot_number' => '3',
    'description' => 'Six bedroom detached house.', 'guide_price_kobo' => null, 'sold_price_kobo' => null,
    'currency' => 'NGN', 'status' => 'upcoming', 'result_source_url' => null, 'result_recorded_at' => null,
    'updated_at' => '2026-12-24 10:00:00+00', 'property_type' => 'detached_house', 'state' => 'Lagos',
    'lga' => null, 'area' => 'Okota', 'address_text' => 'Okota, Lagos.', 'event_id' => 1,
    'event_slug' => 'amcon-auction-2026-03-11', 'event_title' => 'AMCON auction sales of properties',
    'seller_body' => 'Asset Management Corporation of Nigeria (AMCON)', 'seller_body_kind' => 'amcon',
    'auctioneer' => null, 'bid_deadline' => '2026-03-11 15:00:00+00', 'deposit_percent' => '10.00',
    'deposit_amount_kobo' => null, 'event_currency' => 'NGN', 'bid_method' => 'sealed_paper',
    'how_to_bid' => 'Sealed bids.', 'source_url' => 'https://notices.example/amcon/',
    'original_status' => 'original_not_found', 'private_terms' => '[]', 'has_contact_conflict' => 'f',
    'source_document_address' => null,
]);

// Every page type in scope => [html, expected aria-current marks].
$pages = [
    'index.html' => [file_get_contents("$repo/index.html"), ['Map=page']],
    '404.html' => [file_get_contents("$repo/404.html"), []],
    'submit.html' => [file_get_contents("$repo/submit.html"), []],
    'verify-estate.html' => [file_get_contents("$repo/verify-estate.html"), []],
    'access-bank.html' => [file_get_contents("$repo/access-bank.html"), []],
    '/estate/{id}' => [estate_page_html($estateRow), ['Estates=true']],
    '/auctions' => [auctions_list_html([$lot], 'upcoming', $now), ['Auctions=page']],
    '/auctions?tab=past' => [auctions_list_html([$lot], 'past', $now), ['Auctions=true']],
    '/auction/{slug}' => [auction_lot_html($lot, [$lot], $now), ['Auctions=true']],
];

test('every page type has the top navigation bar and footer, once each', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        chrome_block($html, 'header', 'hd-header', $name);
        chrome_block($html, 'footer', 'hd-footer', $name);
    }
});

test('header and footer markup is the same on every page (static copies match the PHP include)', function () use ($pages) {
    $header = without_current(site_header_html());
    $footer = site_footer_html();
    foreach ($pages as $name => [$html]) {
        assert_same($header, without_current(chrome_block($html, 'header', 'hd-header', $name)), "$name header");
        assert_same($footer, chrome_block($html, 'footer', 'hd-footer', $name), "$name footer");
    }
});

test('the current section is marked: Map on the homepage, Estates on estate pages, Auctions on auction pages', function () use ($pages) {
    foreach ($pages as $name => [$html, $expected]) {
        assert_same($expected, current_marks(chrome_block($html, 'header', 'hd-header', $name)), $name);
    }
});

test('header: logo to /, Map and Estates to /, Auctions to /auctions, Sign in to /?signin=1', function () {
    $h = site_header_html();
    assert_contains('<a class="hd-brand" href="/">', $h);
    assert_contains('housedata.ng</a>', $h);
    assert_same(['/', '/', '/', '/auctions', '/?signin=1'], hrefs($h));
    foreach (['>Map<', '>Estates<', '>Auctions<', '>Sign in<'] as $label) assert_contains($label, $h);
});

test('footer: the approved text and links to Auctions, Map and Submit an estate only', function () {
    $f = site_footer_html();
    assert_contains('We publish listings and auction notices. We never hold deposits, bids or purchase money. Have a lawyer check the title before you pay anyone.', $f);
    assert_same(['/auctions', '/', '/submit.html'], hrefs($f));
    foreach (['>Auctions<', '>Map<', '>Submit an estate<'] as $label) assert_contains($label, $f);
});

test('no page links to /for-sale, /sell or /account', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        foreach (hrefs($html) as $href) {
            assert_true(preg_match('#^/?(for-sale|sell|account)(/|\?|$|\.)#', $href) !== 1, "$name links to $href");
        }
    }
});

test('header and footer link only to pages that exist', function () use ($repo) {
    foreach (array_merge(hrefs(site_header_html()), hrefs(site_footer_html())) as $href) {
        $path = parse_url($href, PHP_URL_PATH);
        $ok = $path === '/' || $path === '/auctions' || is_file($repo . $path);
        assert_true($ok, "no page for $href");
    }
});

test('no mockup sample content or links to pages that do not exist yet', function () use ($pages) {
    $banned = ['For sale', 'List a property', 'Your account', 'Estates by state', 'Properties for sale',
               '[YOUR FEE]', 'Sample listings', 'Sample lots', '₦285,000,000', 'Title document seen',
               'Seller identity checked', '.dc.html', 'House.dc', 'Lekki Phase 1 · 450 sqm'];
    foreach ($pages as $name => [$html]) {
        $chrome = chrome_block($html, 'header', 'hd-header', $name) . chrome_block($html, 'footer', 'hd-footer', $name);
        foreach ($banned as $s) assert_not_contains($s, $chrome, "$name header/footer");
        foreach (['[YOUR FEE]', '.dc.html', 'Sample listings', 'Sample lots'] as $s) assert_not_contains($s, $html, $name);
    }
});

test('every page loads Onest and redesign.css (versioned) after styles.css; other versions unchanged', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        assert_contains('https://fonts.googleapis.com/css2?family=Onest:wght@400;500;600;700;800&display=swap', $html, $name);
        assert_contains('href="/redesign.css?v=' . REDESIGN_CSS_VERSION . '"', $html, $name);
        $styles = strpos($html, 'styles.css?v=20260716');
        if ($name !== '404.html') { // 404.html has its own inline styles, no styles.css
            assert_true($styles !== false, "$name: styles.css?v=20260716 still loaded");
            assert_true($styles < strpos($html, '/redesign.css?v='), "$name: redesign.css loads after styles.css");
        }
    }
    assert_same('20261224r1', REDESIGN_CSS_VERSION);
});

test('homepage: header inside .hd-screen above the title banner, footer below the map, site-header.js loaded', function () use ($repo) {
    $html = file_get_contents("$repo/index.html");
    $screen = strpos($html, '<div class="hd-screen">');
    assert_true($screen !== false, 'has .hd-screen');
    assert_true($screen < strpos($html, '<header class="hd-header">'), 'header inside .hd-screen');
    assert_true(strpos($html, '<header class="hd-header">') < strpos($html, '<header class="site-header">'), 'above the banner');
    assert_true(strpos($html, '</main>') < strpos($html, '<footer class="hd-footer">'), 'footer after the map');
    assert_contains('<script src="/site-header.js?v=' . REDESIGN_CSS_VERSION . '"></script>', $html);
    // the existing controls the header drives are still there
    foreach (['id="account-signin-btn"', 'id="account-signed-in"', 'id="bookmarked-filter-btn"', 'id="modal-login"', 'id="search-input"'] as $s) {
        assert_contains($s, $html);
    }
    assert_contains('<script src="app.js?v=20261224"></script>', $html);
});

test('existing title banners are kept on every page that had one', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        if ($name === '404.html') continue;
        assert_same(1, substr_count($html, '<header class="site-header">'), $name);
        assert_true(strpos($html, '<header class="hd-header">') < strpos($html, '<header class="site-header">'), "$name: new bar above the banner");
    }
});

test('redesign.css: design colours, Onest, 1240px width, 3px yellow focus, phone second row', function () use ($repo) {
    $css = file_get_contents("$repo/redesign.css");
    foreach (['#0b5d3b', '#12201a', '#a9d3e6', '#b93a16', '#ffc83d', '#dfe5e0', '1240px', '"Onest"',
              'outline: 3px solid var(--hd-yellow)', '@media (max-width: 639px)'] as $s) {
        assert_contains($s, $css);
    }
    // scoped: no bare element or body rules that would restyle existing pages
    assert_true(preg_match('#^\s*(body|html|a|p|h[1-6]|main|header|footer|nav)\s*[{,]#m', $css) !== 1, 'no unscoped element rules');
});

test_summary();
