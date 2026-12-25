<?php
/**
 * Redesign R1/R2 tests: the shared top navigation bar and footer appear on
 * every page type in scope, the copies pasted into the static pages match
 * the PHP include exactly, nothing links to pages that do not exist yet,
 * and no mockup sample content made it onto the site. R2 adds the new
 * homepage (rendered here from fixture data), the estate map moved to
 * /estates (estates.html) and the SiteHeader mockup's items, where "For
 * sale", "Account" and "List a property" are shown but are not links.
 * No database.
 *
 *   php tests/site_chrome_test.php
 */
require __DIR__ . '/_harness.php';
require __DIR__ . '/../api/_home.php';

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

/** Text of every <a>…</a> in $html, tags stripped. */
function link_texts(string $html): array {
    preg_match_all('#<a\b[^>]*>(.*?)</a>#s', $html, $m);
    return array_map(fn ($t) => trim(html_entity_decode(strip_tags($t))), $m[1]);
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
$lotRow = [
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
];
$lot = auction_public_row($lotRow);

/** A lot closing on $deadline (UTC), for the homepage tests. */
function lot_closing(array $base, int $id, string $slug, string $deadline, array $extra = []): array {
    return auction_public_row(array_merge($base, ['id' => $id, 'slug' => $slug, 'lot_number' => (string) $id, 'event_id' => $id, 'bid_deadline' => $deadline], $extra));
}

// Estate counts as the homepage query returns them: every state and the FCT has at least one estate.
$estateCountRows = [];
foreach (NIGERIAN_STATES as $state) $estateCountRows[] = ['state' => $state, 'type' => 'Government', 'n' => 5];
$estateCountRows[] = ['state' => 'Lagos', 'type' => 'Private', 'n' => 21];
$estateCountRows[] = ['state' => 'Enugu', 'type' => 'Private', 'n' => 20];
$estateCountRows[] = ['state' => 'Ogun', 'type' => 'Private', 'n' => 19];
$estateCountRows[] = ['state' => 'FCT', 'type' => 'Private', 'n' => 18];
$estateCountRows[] = ['state' => 'Delta', 'type' => 'Private', 'n' => 14];
$homeStats = home_estate_stats($estateCountRows);
$homeLots = [
    lot_closing($lotRow, 11, 'later-lot', '2027-01-28 15:00:00+00', ['state' => 'Rivers', 'area' => 'Trans Amadi', 'property_type' => 'commercial', 'deposit_percent' => null]),
    lot_closing($lotRow, 12, 'soonest-lot', '2027-01-14 15:00:00+00'),
    lot_closing($lotRow, 13, 'middle-lot', '2027-01-21 15:00:00+00', ['state' => 'Kaduna', 'area' => 'Kaduna South', 'property_type' => 'flat', 'seller_body_kind' => 'bank', 'seller_body' => 'Test Bank Plc']),
    lot_closing($lotRow, 14, 'fourth-lot', '2027-02-01 15:00:00+00'),
    $lot, // closed in March 2026: never shown as "closing next"
];
$homeHtml = home_page_html($homeStats, home_upcoming_lots($homeLots, $now));

// Every page type in scope => [html, expected aria-current marks].
$pages = [
    '/ (homepage)' => [$homeHtml, []],
    'estates.html' => [file_get_contents("$repo/estates.html"), ['Estates=page']],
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

test('the current section is marked: Estates on the map and estate pages, Auctions on auction pages, nothing on the homepage', function () use ($pages) {
    foreach ($pages as $name => [$html, $expected]) {
        assert_same($expected, current_marks(chrome_block($html, 'header', 'hd-header', $name)), $name);
    }
});

test('header (SiteHeader mockup): logo to /, For sale, Auctions to /auctions, Estates to /estates, Account, List a property; no Sign in', function () {
    $h = site_header_html();
    assert_contains('<a class="hd-brand" href="/">', $h);
    assert_contains('housedata.ng</a>', $h);
    assert_same(['/', '/auctions', '/estates'], hrefs($h));
    assert_same(['housedata.ng', 'Auctions', 'Estates'], link_texts($h));
    // order as in the mockup
    $pos = array_map(fn ($l) => strpos($h, $l), ['>For sale<', '>Auctions<', '>Estates<', '>Account<', '>List a property<']);
    assert_true(!in_array(false, $pos, true), 'all five items present');
    $sorted = $pos; sort($sorted);
    assert_same($sorted, $pos, 'For sale, Auctions, Estates, Account, then List a property');
    assert_not_contains('Sign in', $h);
    assert_not_contains('hd-signin', $h);
    assert_not_contains('>Map<', $h);
});

test('header: For sale, Account and List a property are shown only as non-links (no href, not focusable)', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        $h = chrome_block($html, 'header', 'hd-header', $name);
        foreach (['For sale', 'Account', 'List a property'] as $label) {
            $class = $label === 'List a property' ? 'hd-list-btn' : 'hd-soon';
            assert_contains('<span class="' . $class . '" title="Coming soon">' . $label . '<span class="hd-sr"> (coming soon)</span></span>', $h, "$name: $label");
            assert_true(!in_array($label, link_texts($h), true), "$name: $label is not a link");
        }
        assert_true(preg_match('#<span[^>]*(tabindex|href|role="(link|button)")#', $h) !== 1, "$name: the spans are not focusable or link-like");
    }
});

test('footer: the approved text and links to Auctions, Map (/estates) and Submit an estate only', function () {
    $f = site_footer_html();
    assert_contains('We publish listings and auction notices. We never hold deposits, bids or purchase money. Have a lawyer check the title before you pay anyone.', $f);
    assert_same(['/auctions', '/estates', '/submit.html'], hrefs($f));
    assert_same(['Auctions', 'Map', 'Submit an estate'], link_texts($f));
});

test('no page links to /for-sale, /sell or /account', function () use ($pages, $repo) {
    $all = $pages + [
        'index.html (fallback)' => [file_get_contents("$repo/index.html")],
        'homepage, no data' => [home_page_html(null, null)],
        'homepage, no lots' => [home_page_html(home_estate_stats([]), [])],
    ];
    foreach ($all as $name => [$html]) {
        foreach (hrefs($html) as $href) {
            assert_true(preg_match('#^(https?://[^/]+)?/?(for-sale|sell|account)(/|\?|$|\.|\#)#', $href) !== 1, "$name links to $href");
        }
        // and no link at all whose text is one of the pages not built yet
        foreach (['For sale', 'Account', 'Your account', 'List a property', 'Properties for sale', 'See all properties for sale'] as $label) {
            assert_true(!in_array($label, link_texts($html), true), "$name: '$label' is a link");
        }
    }
});

test('header and footer link only to pages that exist', function () use ($repo) {
    foreach (array_merge(hrefs(site_header_html()), hrefs(site_footer_html())) as $href) {
        $path = parse_url($href, PHP_URL_PATH);
        $ok = ($path === '/' && is_file("$repo/index.php")) || $path === '/auctions'
            || ($path === '/estates' && is_file("$repo/estates.html")) || is_file($repo . $path);
        assert_true($ok, "no page for $href");
    }
});

test('no mockup sample content, prices or check badges anywhere', function () use ($pages) {
    $banned = ['Your account', 'Estates by state', 'Properties for sale', 'See all properties for sale',
               '[YOUR FEE]', 'Sample listings', 'Sample lots', '₦285,000,000', '₦95,000,000', '₦68,000,000', '₦14,500,000',
               'Title document seen', 'Seller identity checked', 'Title not checked yet', '.dc.html', 'House.dc', 'Lekki Phase 1 · 450 sqm',
               '6-bed detached house, Isolo', 'Block of 8 flats, Kaduna South', 'Warehouse and yard, Trans Amadi',
               'Land in Ikorodu', '2-bed flat in Yaba', 'Auctions in Lagos', '3-bed house in Ajah under 100 million'];
    foreach ($pages as $name => [$html]) {
        $chrome = chrome_block($html, 'header', 'hd-header', $name) . chrome_block($html, 'footer', 'hd-footer', $name);
        foreach ($banned as $s) assert_not_contains($s, $chrome, "$name header/footer");
        foreach (['[YOUR FEE]', '.dc.html', 'Sample listings', 'Sample lots'] as $s) assert_not_contains($s, $html, $name);
    }
    foreach ([$pages['/ (homepage)'][0], home_page_html(null, null)] as $home) {
        // "Properties for sale will appear here once sellers list them." is the approved honest line (not a link; checked above)
        foreach (array_diff($banned, ['Properties for sale']) as $s) assert_not_contains($s, $home, 'homepage');
        assert_not_contains('Verified', $home, 'homepage');
        assert_true(preg_match('/₦\s?\d/', $home) !== 1, 'homepage shows no prices');
    }
});

test('every page loads Onest and redesign.css (versioned); pages with styles.css load it first', function () use ($pages) {
    foreach ($pages as $name => [$html]) {
        assert_contains('https://fonts.googleapis.com/css2?family=Onest:wght@400;500;600;700;800&display=swap', $html, $name);
        assert_contains('href="/redesign.css?v=' . REDESIGN_CSS_VERSION . '"', $html, $name);
        assert_not_contains('redesign.css?v=20261224r1', $html, $name);
        assert_not_contains('redesign.css?v=20261224r2', $html, $name);
        assert_not_contains('redesign.css?v=20261224r3', $html, $name);
        assert_not_contains('redesign.css?v=20261224r4', $html, $name);
        assert_not_contains('redesign.css?v=20261224r5', $html, $name);
        $styles = strpos($html, 'styles.css?v=20260716');
        if ($name !== '404.html' && $name !== '/ (homepage)') { // 404.html has its own inline styles; the homepage needs only redesign.css
            assert_true($styles !== false, "$name: styles.css?v=20260716 still loaded");
            assert_true($styles < strpos($html, '/redesign.css?v='), "$name: redesign.css loads after styles.css");
        }
    }
    assert_same('20261225r6', REDESIGN_CSS_VERSION);
});

test('/estates (estates.html): the whole map page moved unchanged, header inside .hd-screen, scripts versioned', function () use ($repo) {
    $html = file_get_contents("$repo/estates.html");
    $screen = strpos($html, '<div class="hd-screen">');
    assert_true($screen !== false, 'has .hd-screen');
    assert_true($screen < strpos($html, '<header class="hd-header">'), 'header inside .hd-screen');
    // R5: the title strip (in place of the old green banner) sits under the shared header, above the search row
    assert_true(strpos($html, '<header class="hd-header">') < strpos($html, '<div class="hd-map-top">'), 'title strip under the shared header');
    assert_true(strpos($html, '<div class="hd-map-top">') < strpos($html, 'id="search-input"'), 'title strip above the search row');
    assert_true(strpos($html, '</main>') < strpos($html, '<footer class="hd-footer">'), 'footer after the map');
    assert_contains('<link rel="canonical" href="https://housedata.ng/estates">', $html);
    assert_contains('<script src="/site-header.js?v=' . REDESIGN_CSS_VERSION . '"></script>', $html);
    assert_contains('<script src="/app.js?v=20261224r5"></script>', $html);
    assert_not_contains('app.js?v=20261224r2', $html);
    // every feature of the old homepage is still on the page
    foreach (['id="map"', 'id="search-input"', 'id="state-select"', 'data-filter-type="Government"', 'data-filter-status="Completed"',
              'id="lga-select"', 'data-view="list"', 'id="estate-list"', 'id="infra-toggle"', 'id="sheet-financing"',
              'id="modal-calculator"', 'id="modal-lead"', 'id="modal-about-mreif"', 'id="modal-about-fmbn"', 'id="modal-estate-detail"',
              'id="account-signin-btn"', 'id="account-signed-in"', 'id="bookmarked-filter-btn"', 'id="modal-login"', 'id="login-form"',
              '/vendor/leaflet/leaflet.js', '/infrastructure.js?v=20260716', '/analytics.js?v=20260716'] as $s) {
        assert_contains($s, $html);
    }
    // root-relative assets, so the page works at /estates (and /?estate=<unknown>, which serves it)
    assert_true(preg_match('#(src|href)="(?!/|https?:|data:|\#|mailto:|tel:)#', $html) !== 1, 'no relative asset or page paths');
});

test('the old index.html is only a fallback that sends visitors to / (or #estate= links to /estates), with no redirect loop at /', function () use ($repo) {
    $html = file_get_contents("$repo/index.html");
    assert_not_contains('id="map"', $html);
    assert_contains('<meta name="robots" content="noindex, follow">', $html);
    assert_contains('if (window.location.pathname !== "/")', $html);
    assert_contains('"/estates"', $html);
    assert_same(['https://housedata.ng/', '/', '/estates'], hrefs($html));
});

test('site-header.js opens the map page\'s sign-in dialog for ?signin=1 and no longer needs a header link', function () use ($repo) {
    $js = file_get_contents("$repo/site-header.js");
    assert_contains('var wantsSignin = params.get("signin") === "1";', $js);
    assert_contains('if (!wantsSignin && !loginError) return;', $js);
    assert_contains('if (wantsSignin) params.delete("signin");', $js);
    assert_contains('signinBtn.click()', $js);
    assert_not_contains('hd-signin', $js);
});

test('homepage: Main mockup sections, in order, with no green title banner', function () use ($homeHtml) {
    $order = ['<header class="hd-header">', '<h1>Homes, land and auctions across Nigeria</h1>',
              'Every property shows who is selling, where the details came from and what has been checked.',
              '<svg class="hd-home-street"', '<h2>New on the market</h2>', '<h2>Auctions closing next</h2>',
              'housing estates, in every state</h2>', '<h2>Selling? Pay only once we approve your listing</h2>',
              '<footer class="hd-footer">'];
    $last = -1;
    foreach ($order as $s) {
        $p = strpos($homeHtml, $s);
        assert_true($p !== false && $p > $last, "in order: $s");
        $last = $p;
    }
    assert_not_contains('<header class="site-header">', $homeHtml);
    assert_contains('<body class="hd-home">', $homeHtml);
    assert_contains('<link rel="canonical" href="https://housedata.ng/">', $homeHtml);
});

test('homepage: search sends the words to the estate map at /estates?q=', function () use ($homeHtml) {
    assert_contains('<form class="hd-home-search" action="/estates" method="get" role="search">', $homeHtml);
    assert_contains('<input id="home-q" name="q" type="search"', $homeHtml);
    assert_contains('<label for="home-q" class="hd-sr">', $homeHtml);
    assert_contains('<button type="submit">Search</button>', $homeHtml);
});

test('homepage: "New on the market" is one honest line, with no listings and no link', function () use ($homeHtml) {
    preg_match('#<section class="hd-home-section hd-home-new">(.*?)</section>#s', $homeHtml, $m);
    assert_same('<h2>New on the market</h2>
  <p>Properties for sale will appear here once sellers list them.</p>', trim($m[1]));
});

test('homepage: selling band keeps heading and text, with no fee line and no List a property button', function () use ($homeHtml) {
    preg_match('#<section class="hd-home-sell">(.*?)</section>#s', $homeHtml, $m);
    assert_contains('Owners, estate agents and developers can list. A person reviews every submission before it goes live.', $m[1]);
    assert_same([], hrefs($m[1]));
    assert_not_contains('List a property', $m[1]);
    assert_not_contains('fee', strtolower($m[1]));
});

test('homepage: "Auctions closing next" shows the next three real upcoming lots, soonest first, each linking to its lot page', function () use ($homeHtml) {
    assert_contains('<a class="hd-home-btn-white" href="/auctions">See the auction calendar</a>', $homeHtml);
    preg_match_all('#<a class="hd-home-lot" href="([^"]+)"><span class="hd-home-lot-date"><b>(\d+)</b><span>(\w+)</span></span><span class="hd-home-lot-text"><b>([^<]+)</b><span>([^<]+)</span>#', $homeHtml, $m, PREG_SET_ORDER);
    assert_same([
        ['/auction/soonest-lot', '14', 'January', 'Lot 12: Detached house in Okota, Lagos', 'Lagos · AMCON · 10% deposit'],
        ['/auction/middle-lot', '21', 'January', 'Lot 13: Flat in Kaduna South, Kaduna', 'Kaduna · Test Bank Plc · 10% deposit'],
        ['/auction/later-lot', '28', 'January', 'Lot 11: Commercial property in Trans Amadi, Rivers', 'Rivers · AMCON · deposit not stated'],
    ], array_map(fn ($x) => array_slice($x, 1), $m));
    assert_not_contains('fourth-lot', $homeHtml);
    assert_not_contains('amcon-auction-2026-03-11-lot-3-okota-lagos', $homeHtml, 'a closed lot is not "closing next"');
});

test('homepage: with no upcoming lots it says so plainly and links to past auctions; if lots cannot be read it says that', function () {
    $none = home_page_html(null, []);
    assert_contains('<p class="hd-home-empty">No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.</p>', $none);
    assert_not_contains('class="hd-home-lot"', $none);
    $down = home_page_html(null, null);
    assert_contains('<p class="hd-home-empty">Auction lots could not be loaded just now. <a href="/auctions">Open the auction list</a>.</p>', $down);
});

test('homepage: estate counts and state bars come from the data', function () use ($homeHtml, $homeStats) {
    $total = 37 * 5 + 21 + 20 + 19 + 18 + 14;
    assert_same($total, $homeStats['total']);
    assert_same(185, $homeStats['government']);
    assert_same(92, $homeStats['private']);
    assert_true($homeStats['every_state'], 'every state covered');
    assert_contains('<h2>' . number_format($total) . ' housing estates, in every state</h2>', $homeHtml);
    assert_contains('185 government estates and 92 private ones, with status, location and the public source for each.', $homeHtml);
    assert_contains('<a class="hd-home-btn-outline" href="/estates">Explore estates by state</a>', $homeHtml);
    preg_match_all('#<span class="hd-home-bar-name">([^<]+)</span><span class="hd-home-bar-track" aria-hidden="true"><span class="hd-home-bar-fill" style="width: ([\d.]+)%"></span></span><b class="hd-home-bar-n">(\d+)<#', $homeHtml, $m);
    assert_same(['Lagos', 'Enugu', 'Ogun', 'FCT', 'Delta'], $m[1]);
    assert_same(['26', '25', '24', '23', '19'], $m[3]);
    assert_same(['100', '96.2', '92.3', '88.5', '73.1'], $m[2]);
});

test('homepage: "in every state" only when every state and the FCT has an estate; singular wording; no data', function () {
    $s = home_estate_stats([['state' => 'Lagos', 'type' => 'Government', 'n' => 1], ['state' => 'Oyo', 'type' => 'Private', 'n' => 1]]);
    assert_true(!$s['every_state']);
    $html = home_page_html($s, []);
    assert_contains('<h2>2 housing estates, across 2 states</h2>', $html);
    assert_contains('1 government estate and 1 private one,', $html);
    $empty = home_page_html(null, []);
    assert_contains('Estate counts could not be loaded just now.', $empty);
    assert_true(preg_match('#\d+ housing estates#', $empty) !== 1, 'no number without data');
});

test('redesign.css: design colours, Onest, 1240px width, 3px yellow focus, phone second row, header items', function () use ($repo) {
    $css = file_get_contents("$repo/redesign.css");
    foreach (['#0b5d3b', '#12201a', '#a9d3e6', '#b93a16', '#ffc83d', '#dfe5e0', '1240px', '"Onest"',
              'outline: 3px solid var(--hd-yellow)', '@media (max-width: 639px)', '.hd-list-btn', '.hd-nav .hd-soon', '.hd-sr',
              '.hd-home-hero', '.hd-home-auctions', '.hd-home-sell',
              '.hd-auc-band', '.hd-auc-tabs', '.hd-auc-row', '.hd-auc-sale-box', '.hd-lot-top', '.hd-lot-panel', '.hd-lot-facts', '#fbe6de'] as $s) {
        assert_contains($s, $css);
    }
    assert_not_contains('.hd-signin', $css);
    // scoped: no bare element or body rules that would restyle existing pages
    assert_true(preg_match('#^\s*(body|html|a|p|h[1-6]|main|header|footer|nav)\s*[{,]#m', $css) !== 1, 'no unscoped element rules');
});

test('auction list and lot pages (R3): no green title banner, the rust band or top band, and the source link wraps on a phone', function () use ($pages, $repo) {
    foreach (['/auctions', '/auctions?tab=past', '/auction/{slug}'] as $name) {
        $html = $pages[$name][0];
        assert_not_contains('<header class="site-header">', $html, $name);
        assert_not_contains('class="eyebrow"', $html, $name);
        assert_contains('<body class="ab-body hd-auc">', $html, $name);
        assert_true(strpos($html, '</header>') < strpos($html, $name === '/auction/{slug}' ? '<div class="hd-lot-top">' : '<section class="hd-auc-band">'), "$name: band under the shared header");
    }
    $css = file_get_contents("$repo/redesign.css");
    assert_true(preg_match('#\.hd-lot-src \{[^}]*overflow-wrap: anywhere#', $css) === 1, 'source link text wraps');
    // R3 styles are scoped too: every new rule starts with .hd-auc or .hd-lot
    $r3 = substr($css, strpos($css, '*/', strpos($css, 'auctions list and lot pages (R3')) + 2);
    $r4At = strpos($r3, '/* ---------------------------- estate pages (R4');
    if ($r4At !== false) $r3 = substr($r3, 0, $r4At); // R4 rules follow, checked by their own test
    $r3 = preg_replace('#/\*.*?\*/#s', '', $r3);
    preg_match_all('#(?:^|[{}])\s*([^{}]+)\{#', $r3, $m);
    $selectors = array_filter($m[1], fn ($sel) => !str_starts_with(trim($sel), '@'));
    assert_true(count($selectors) > 50, 'found the R3 rules');
    foreach ($selectors as $sel) {
        foreach (explode(',', $sel) as $one) {
            assert_true(preg_match('#^\s*\.hd-(auc|lot|house)#', $one) === 1, 'unscoped R3 rule: ' . trim($one));
        }
    }
});

test('estate pages (R4): new design scoped to body.hd-est; long values wrap; lot styles untouched', function () use ($repo) {
    $html = estate_page_html($GLOBALS['estateRow']);
    assert_contains('<body class="ab-body hd-est">', $html);
    assert_not_contains('<header class="site-header">', $html);
    assert_true(strpos($html, '<header class="hd-header">') < strpos($html, '<main class="hd-est-main">'), 'content under the shared header');
    $css = file_get_contents("$repo/redesign.css");
    $at = strpos($css, 'estate pages (R4');
    assert_true($at !== false, 'R4 section present');
    $r4 = substr($css, strpos($css, '*/', $at) + 2);
    $r5At = strpos($r4, '/* ---------------------------- estate map (R5');
    if ($r5At !== false) $r4 = substr($r4, 0, $r5At); // R5 rules follow, checked by their own test
    $r4 = preg_replace('#/\*.*?\*/#s', '', $r4);
    assert_true(preg_match('#\.hd-est-fact \.v \{[^}]*overflow-wrap: anywhere#', $r4) === 1, 'long website, email and source values wrap');
    preg_match_all('#(?:^|[{}])\s*([^{}]+)\{#', $r4, $m);
    $selectors = array_filter($m[1], fn ($sel) => !str_starts_with(trim($sel), '@'));
    assert_true(count($selectors) > 30, 'found the R4 rules');
    foreach ($selectors as $sel) {
        foreach (explode(',', $sel) as $one) {
            assert_true(preg_match('#^\s*\.hd-est#', $one) === 1, 'unscoped R4 rule: ' . trim($one));
        }
    }
});

test('estate map (R5): body.hd-map, no old green banner, the compact title strip keeps the one h1', function () use ($repo) {
    $html = file_get_contents("$repo/estates.html");
    assert_contains('<body class="hd-map">', $html);
    assert_same(1, substr_count($html, '<body'), 'one body');
    assert_not_contains('<header class="site-header">', $html);
    assert_not_contains('class="eyebrow"', $html);
    assert_not_contains('class="header-inner"', $html);
    assert_same(1, preg_match_all('#<h1[\s>]#', $html), 'exactly one h1');
    assert_contains('<div class="hd-map-title">
  <h1>Nigeria Government &amp; Private Housing Estates</h1>
  <p class="hd-map-strap">A single view of government and private housing across all 36 states and the FCT, compiled from public sources and state/federal housing agencies.</p>', $html);
    // head and SEO unchanged
    foreach (['<title>Housedata.ng — Nigeria Government &amp; Private Housing Estates</title>', '<meta name="robots" content="index, follow">',
              '<meta name="theme-color" content="#073d27">', '<meta property="og:url" content="https://housedata.ng/estates">',
              '<meta name="twitter:card" content="summary_large_image">', '"@type": "WebSite"'] as $s) assert_contains($s, $html);
});

test('estate map (R5): every id, data attribute and class the scripts use is still on the page', function () use ($repo) {
    $html = file_get_contents("$repo/estates.html");
    $ids = ['map', 'search-input', 'stale-data-banner', 'account-signin-btn', 'account-signed-in', 'bookmarked-filter-btn', 'saved-count',
            'account-email', 'account-signout-btn', 'compact-count', 'filter-badge', 'sheet-backdrop', 'sheet-filters', 'state-select',
            'count-all', 'lga-select', 'sheet-financing', 'sidebar', 'sidebar-count', 'estate-list', 'sheet-infra', 'infra-toggle', 'infra-sub',
            'infra-toggle-rail', 'infra-toggle-road', 'modal-estate-detail', 'estate-detail-content', 'modal-login', 'login-form', 'login-email',
            'login-turnstile', 'login-submit', 'login-status', 'modal-calculator', 'calc-context', 'calc-program', 'calc-price', 'calc-equity',
            'calc-rate', 'calc-term', 'calc-loan-amount', 'calc-monthly', 'calc-interest', 'calc-total', 'calc-lead-btn', 'calc-apply-link',
            'calc-program-disclaimer', 'modal-lead', 'lead-context', 'lead-form', 'lead-financier', 'lead-name', 'lead-email', 'lead-phone',
            'lead-company', 'lead-turnstile', 'lead-error', 'lead-submit', 'lead-success', 'modal-about-mreif', 'modal-about-fmbn'];
    foreach ($ids as $id) assert_same(1, substr_count($html, 'id="' . $id . '"'), "id=\"$id\" once");
    foreach (['data-view="map"', 'data-view="list"', 'data-open-sheet="sheet-filters"', 'data-open-sheet="sheet-financing"', 'data-open-sheet="sheet-infra"',
              'data-close-sheet', 'data-open-modal="modal-login"', 'data-open-modal="modal-calculator"', 'data-open-modal="modal-about-mreif"',
              'data-open-modal="modal-about-fmbn"', 'data-close-modal', 'data-filter-type="all"', 'data-filter-type="Government"', 'data-filter-type="Private"',
              'data-filter-status="all"', 'data-filter-status="Completed"', 'data-filter-status="Announced"', 'data-filter-status="In Progress"',
              'class="view-btn is-active"', 'class="compact-bar"', 'class="toolbar"', 'class="legend"', 'class="infra-control"', 'class="layout"',
              'class="map-pane"', 'class="search-bar"', 'class="hd-screen"', 'href="/submit.html"', 'href="/access-bank.html"',
              '>Completed</span>', '>Announced / Planned</span>', '>In progress</span>', '>Government</span>', '>Private</span>',
              'placeholder="Search estate, area, or state…"', 'aria-label="Search estates"'] as $s) {
        assert_contains($s, $html);
    }
    // app.js still finds what it renders into, and the popup carries the green "Estate" label beside the badges
    $js = file_get_contents("$repo/app.js");
    assert_contains('<div class="popup-labels"><span class="record-label">Estate</span>', $js);
    foreach (['popup-status status-', 'popup-type popup-type-', 'Full estate page &rarr;', '/estate/', 'data-bookmark-id', 'popup-finance-btn',
              '&#10003; Verified &mdash; confirmed', 'estate.verified', 'new URLSearchParams(window.location.search).get("q")', '#estate='] as $s) {
        assert_contains($s, $js);
    }
});

test('estate map (R5): new CSS is all scoped to .hd-map, with the phone legend fix', function () use ($repo) {
    $css = file_get_contents("$repo/redesign.css");
    $at = strpos($css, '/* ---------------------------- estate map (R5');
    assert_true($at !== false, 'R5 section present');
    $r5 = substr($css, strpos($css, '*/', $at) + 2);
    $r6At = strpos($r5, '/* ---------------------------- secondary pages (R6');
    if ($r6At !== false) $r5 = substr($r5, 0, $r6At); // R6 rules follow, checked by their own test
    $r5 = preg_replace('#/\*.*?\*/#s', '', $r5);
    preg_match_all('#(?:^|[{}])\s*([^{}]+)\{#', $r5, $m);
    $selectors = array_filter($m[1], fn ($sel) => !str_starts_with(trim($sel), '@'));
    assert_true(count($selectors) > 100, 'found the R5 rules');
    foreach ($selectors as $sel) {
        foreach (explode(',', $sel) as $one) {
            assert_true(preg_match('#^\s*(body)?\.hd-map[\s.:\[\#>]#', $one) === 1 || trim($one) === '.hd-map', 'unscoped R5 rule: ' . trim($one));
        }
    }
    // design colours and Onest headings
    foreach (['#b9c5bd', 'var(--hd-green)', 'var(--hd-ink)', 'var(--hd-line)', '#53615a', 'outline: 3px solid var(--hd-yellow)'] as $s) assert_contains($s, $r5);
    assert_true(preg_match('#\.hd-map \.modal-card \{[^}]*border-top: 0#', $r5) === 1, 'no gold top border on dialogs');
    // phone legend: spans the map with side margins, wraps, sits above the attribution
    assert_true(preg_match('#@media \(max-width: 860px\) \{.*?\.hd-map \.legend \{[^}]*left: 8px;[^}]*right: 8px;[^}]*bottom: 24px;[^}]*flex-wrap: wrap#s', $r5) === 1, 'phone legend fits the screen');
    // phone bar: wraps so Filters, Financing and Infrastructure share a full second line (no clipping, no sideways scroll)
    assert_true(preg_match('#@media \(max-width: 639px\) \{.*?\.hd-map \.compact-bar \{[^}]*flex-wrap: wrap.*?\.hd-map \.compact-actions \{[^}]*flex: 1 1 100%;[^}]*overflow-x: visible#s', $r5) === 1, 'phone bar wraps and fits');
    assert_true(preg_match('#\.hd-map \.leaflet-popup-content \{[^}]*max-height:[^}]*overflow-y: auto#', $r5) === 1, 'popup capped to fit the map');
    assert_true(preg_match('#\.hd-map \.account-btn\[hidden\] \{ display: none; \}#', $r5) === 1, 'Sign in hides when signed in');
    // styles.css is not edited for the map
    assert_not_contains('hd-map', file_get_contents("$repo/styles.css"));
});

test('estate map (R5): nothing on /estates links to /for-sale, /sell or /account', function () use ($repo) {
    $html = file_get_contents("$repo/estates.html");
    foreach (hrefs($html) as $href) {
        assert_true(preg_match('#^(https?://[^/]+)?/?(for-sale|sell|account)(/|\?|$|\.|\#)#', $href) !== 1, "estates.html links to $href");
    }
    $js = file_get_contents("$repo/app.js") . file_get_contents("$repo/site-header.js");
    foreach (['/for-sale', '/sell', '"/account', "'/account"] as $s) assert_not_contains($s, $js);
});

test('failed or expired sign-in links (R5) end on /estates?login=error, which opens the sign-in dialog with a note', function () use ($repo) {
    $auth = file_get_contents("$repo/api/auth.php");
    assert_not_contains('/?login=error', $auth);
    assert_same(3, substr_count($auth, '/estates?login=error'), 'all three targets moved');
    assert_contains("header('Location: /estates?login=error');", $auth);
    assert_same(2, substr_count($auth, 'window.location.href = "/estates?login=error";'));
    $index = file_get_contents("$repo/index.php");
    assert_contains("if ((\$_GET['login'] ?? '') === 'error') {
    http_response_code(302);
    header('Location: /estates?login=error');
    header('Cache-Control: no-store');", $index);
    assert_contains("header('Location: /estates?signin=1');", $index);
    $js = file_get_contents("$repo/site-header.js");
    assert_contains('params.get("login") === "error"', $js);
    assert_contains('"That sign-in link has expired or was already used. Enter your email to get a new one."', $js);
    assert_contains('document.getElementById("login-status")', $js);
    assert_contains('params.delete("login")', $js);
    assert_contains('window.history.replaceState', $js);
    assert_contains('if (!isSignedIn()) {', $js);
});

test('routes: /estates in .htaccess and the dev router; the map links point at /estates', function () use ($repo) {
    $ht = file_get_contents("$repo/.htaccess");
    foreach (['DirectoryIndex index.php index.html', 'RewriteRule ^estates$ estates.html [L]', 'RewriteRule ^estates/$ /estates [R=301,L]',
              'RewriteRule ^index\.html$ / [R=301,L]'] as $s) assert_contains($s, $ht);
    assert_true(strpos($ht, 'RewriteRule ^(index\.html)?$ estate.php?legacy=1&id=%2 [L]') < strpos($ht, 'RewriteRule ^index\.html$ / [R=301,L]'),
        '/index.html?estate= still reaches estate.php first');
    $router = file_get_contents("$repo/scripts/dev-router.php");
    foreach (["\$path === '/estates'", "readfile(\$root . '/estates.html')", "require \$root . '/index.php'"] as $s) assert_contains($s, $router);
    assert_contains("readfile(__DIR__ . '/estates.html');", file_get_contents("$repo/estate.php"));
    assert_contains('<a class="hd-est-back" href="/estates#estate=lagos-test-gardens">See this estate on the Housedata.ng map</a>', estate_page_html($GLOBALS['estateRow']));
    assert_contains('<a class="home-link" href="/estates">Back to the map</a>', file_get_contents("$repo/404.html"));
    foreach (['submit.html', 'verify-estate.html', 'access-bank.html', 'estates.html', '404.html'] as $f) {
        assert_true(preg_match('#href="(\.\./)?index\.html#', file_get_contents("$repo/$f")) !== 1, "$f: no links to index.html");
    }
});

// ---------------------------- R6: 404, submit, verify, Access Bank ----------------------------

$r6Pages = [
    '404.html' => ['<body class="hd-page hd-404">', "This page doesn't exist"],
    'submit.html' => ['<body class="ab-body hd-page hd-submit">', 'Submit your estate'],
    'verify-estate.html' => ['<body class="ab-body hd-page hd-verify">', 'Confirm your listing'],
    'access-bank.html' => ['<body class="ab-body hd-page hd-access">', 'Financing with Access Bank'],
];

test('R6: body classes, one body and exactly one h1 with the same text as before', function () use ($repo, $r6Pages) {
    foreach ($r6Pages as $f => [$body, $h1]) {
        $html = file_get_contents("$repo/$f");
        assert_contains($body, $html, $f);
        assert_same(1, substr_count($html, '<body'), "$f: one body");
        assert_same(1, preg_match_all('#<h1[\s>]#', $html), "$f: exactly one h1");
        preg_match('#<h1>(.*?)</h1>#s', $html, $m);
        assert_same($h1, $m[1] ?? null, "$f: h1 text");
    }
});

test('R6: no old green banner on submit, verify and Access Bank; the title block sits under the shared header', function () use ($repo) {
    foreach (['submit.html', 'verify-estate.html', 'access-bank.html'] as $f) {
        $html = file_get_contents("$repo/$f");
        assert_not_contains('<header class="site-header">', $html, $f);
        assert_not_contains('class="eyebrow"', $html, $f);
        assert_not_contains('class="header-inner"', $html, $f);
        assert_not_contains('class="strap"', $html, $f);
        $top = strpos($html, '<div class="hd-page-top">');
        assert_true($top !== false, "$f: title block");
        assert_true(strpos($html, '</header>') < $top && $top < strpos($html, '<main class="ab-main">'), "$f: title block between the shared header and the content");
        assert_true(strpos($html, 'styles.css?v=20260716') < strpos($html, '/redesign.css?v='), "$f: styles.css still loads first");
    }
});

test('R6: straps and disclaimers unchanged word for word', function () use ($repo) {
    $submit = file_get_contents("$repo/submit.html");
    $verify = file_get_contents("$repo/verify-estate.html");
    $ab = file_get_contents("$repo/access-bank.html");
    assert_contains('<p class="hd-page-strap">Developer or agency with an estate that isn\'t listed yet? Add it here. Every submission is reviewed before it goes live — nothing publishes automatically.</p>', $submit);
    assert_contains('<p class="hd-page-strap">A quick way to confirm your estate\'s details directly with us and get it marked Verified.</p>', $verify);
    assert_contains('<p class="hd-page-strap">How Access Bank\'s mortgage products could finance a home found on Housedata.ng — this is not an official partnership, just a useful summary compiled from Access Bank\'s public site.</p>', $ab);
    assert_contains('<p class="modal-disclaimer">Figures are illustrative only, not a loan offer. Access Bank\'s real rate depends on income, credit, and market conditions at time of application.</p>', $ab);
    assert_contains('<p class="modal-disclaimer ab-disclaimer" id="ab-disclaimer"></p>', $ab);
    assert_contains('disclaimer: "housedata.ng is not affiliated with Access Bank. Figures below are compiled from Access Bank\'s public site (accessbankplc.com) as of July 2026 — verify current rates and terms directly with the bank before applying.",', file_get_contents("$repo/access-bank-data.js"));
    assert_contains('Rate not publicly disclosed — contact Access Bank', file_get_contents("$repo/access-bank.js"));
    assert_contains('<p class="modal-disclaimer">Find coordinates by right-clicking the location on Google Maps and copying the numbers shown.</p>', $submit);
    assert_contains('<p class="ab-lede">A team member will review this shortly. If approved, it goes live immediately with no further action from you — you\'ll get an email either way.</p>', $submit);
    assert_contains('<p class="ab-lede">A team member will review your details and photos shortly. Once approved, the listing will show a Verified badge.</p>', $verify);
    assert_contains('Upload 3 photos of the estate (JPEG or PNG, up to 5MB each).', $verify);
    foreach (['<h2 class="ab-h2">The estate</h2>', '<h2 class="ab-h2 hd-page-h2-gap">Your details</h2>', '<h2 class="ab-h2 hd-page-h2-gap">Public enquiry contact (optional)</h2>'] as $s) assert_contains($s, $submit);
});

test('R6: every form id, state and script hook is still present exactly once', function () use ($repo) {
    $ids = [
        'submit.html' => ['submit-form-section', 'submit-form', 'sub-name', 'sub-state', 'sub-lga', 'sub-area', 'sub-type', 'sub-status', 'sub-lat', 'sub-lng',
            'sub-unit-types', 'sub-units-text', 'sub-price-range', 'sub-developer-org', 'sub-submitter-name', 'sub-submitter-email', 'sub-submitter-phone',
            'sub-contact-name', 'sub-contact-phone', 'sub-contact-email', 'sub-contact-website', 'sub-source-note', 'sub-company', 'submit-error', 'submit-btn', 'submit-done'],
        'verify-estate.html' => ['verify-loading', 'verify-invalid', 'verify-invalid-reason', 'verify-done', 'verify-form-section', 'verify-estate-name',
            'verify-estate-location', 'verify-form', 'verify-contact-person', 'verify-contact-phone', 'verify-notes', 'verify-image1', 'verify-image2', 'verify-image3',
            'verify-error', 'verify-submit'],
        'access-bank.html' => ['ab-product-grid', 'ab-calc-price', 'ab-calc-equity', 'ab-calc-rate', 'ab-calc-term', 'ab-calc-loan-amount', 'ab-calc-monthly',
            'ab-calc-interest', 'ab-calc-total', 'ab-limit-individual', 'ab-limit-corporate', 'ab-limit-tenor', 'ab-limit-age', 'ab-other-list',
            'ab-eligibility-list', 'ab-apply-link', 'ab-mreif-channel-link', 'ab-disclaimer'],
    ];
    foreach ($ids as $f => $list) {
        $html = file_get_contents("$repo/$f");
        foreach ($list as $id) assert_same(1, substr_count($html, 'id="' . $id . '"'), "$f: id=\"$id\" once");
    }
    $submit = file_get_contents("$repo/submit.html");
    $verify = file_get_contents("$repo/verify-estate.html");
    $ab = file_get_contents("$repo/access-bank.html");
    // the honeypot stays hidden off-screen, exactly as before
    assert_contains('<input type="text" id="sub-company" name="company" autocomplete="off" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;">', $submit);
    // required fields and limits
    foreach (['id="sub-name" required maxlength="200"', 'id="sub-state" required maxlength="60"', 'id="sub-lga" required maxlength="80"', 'id="sub-area" required maxlength="200"',
              'id="sub-lat" step="any" required', 'id="sub-lng" step="any" required', 'id="sub-developer-org" required maxlength="200"',
              'id="sub-submitter-name" required maxlength="120"', 'id="sub-submitter-email" required maxlength="200"', 'id="sub-source-note" maxlength="500"'] as $s) assert_contains($s, $submit);
    foreach (['<option value="Private" selected>Private</option>', '<option value="Government">Government</option>', '<option value="Announced" selected>Announced</option>',
              '<option value="Planned">Planned</option>', '<option value="In Progress">In Progress</option>', '<option value="Completed">Completed</option>',
              '<option value="Stalled">Stalled</option>'] as $s) assert_contains($s, $submit);
    foreach (['<p class="modal-disclaimer" id="submit-error" hidden></p>', '<section class="ab-section" id="submit-done" hidden>',
              '<script src="submit.js?v=20260716"></script>', '<a href="/estates">&larr; Browse housing estates on Housedata.ng</a>', '<a href="/">&larr; Back to Housedata.ng</a>'] as $s) assert_contains($s, $submit);
    foreach (['<section class="ab-section" id="verify-loading">', '<section class="ab-section" id="verify-invalid" hidden>', '<section class="ab-section" id="verify-done" hidden>',
              '<section class="ab-section" id="verify-form-section" hidden>', '<p class="modal-disclaimer" id="verify-error" hidden></p>', 'id="verify-contact-person" required maxlength="120"',
              '<script src="verify-estate.js?v=20260716"></script>', '<meta name="robots" content="noindex, nofollow">'] as $s) assert_contains($s, $verify);
    foreach ([1, 2, 3] as $n) assert_contains('<input type="file" id="verify-image' . $n . '" accept="image/jpeg,image/png" required>', $verify);
    foreach (['<a class="finance-btn finance-btn-primary" id="ab-apply-link" href="#" target="_blank" rel="noopener">', '<a class="modal-external-link" id="ab-mreif-channel-link" href="#" target="_blank" rel="noopener">',
              '<script src="access-bank-data.js?v=20260703"></script>', '<script src="access-bank.js?v=20260703"></script>', '<script src="analytics.js?v=20260703"></script>',
              'id="ab-calc-price" min="1000000" step="500000" value="30000000"', 'id="ab-calc-equity" min="20" max="90" step="1" value="20"',
              'id="ab-calc-rate" min="1" max="30" step="0.05" value="15"', 'id="ab-calc-term" min="1" max="30" step="1" value="20"'] as $s) assert_contains($s, $ab);
    // head and SEO unchanged
    foreach (['<title>Submit your estate — Housedata.ng</title>', '<meta name="robots" content="index, follow">', '<link rel="canonical" href="https://housedata.ng/submit.html">',
              '<meta name="theme-color" content="#073d27">'] as $s) assert_contains($s, $submit);
    foreach (['<title>Financing with Access Bank — Housedata.ng</title>', '<link rel="canonical" href="https://housedata.ng/access-bank.html">',
              '<meta property="og:url" content="https://housedata.ng/access-bank.html">', '<meta property="og:image" content="https://housedata.ng/assets/og-image.png">'] as $s) assert_contains($s, $ab);
    // none of the four pages loads site-header.js
    foreach (['404.html', 'submit.html', 'verify-estate.html', 'access-bank.html'] as $f) assert_not_contains('site-header.js', file_get_contents("$repo/$f"), $f);
});

test('R6: 404.html has no inline styles or old fonts, the approved wording, and root-relative links', function () use ($repo) {
    $html = file_get_contents("$repo/404.html");
    assert_not_contains('<style', $html);
    assert_not_contains('style="', $html);
    foreach (['Source+Serif', 'family=Inter', 'IBM+Plex+Mono'] as $s) assert_not_contains($s, $html);
    assert_not_contains('styles.css', $html);
    assert_contains('<meta name="robots" content="noindex">', $html);
    assert_contains('<p class="eyebrow">Housedata.ng &middot; 404</p>', $html);
    assert_contains("<p class=\"nf-text\">The page you're looking for isn't here. You can browse housing estates on the map or head back to the homepage.</p>", $html);
    assert_not_contains('single-page map', $html);
    assert_contains('<a class="home-link" href="/estates">Back to the map</a>', $html);
    // served at deep addresses such as /estate/<unknown>, so nothing may be relative
    assert_true(preg_match('#(src|href)="(?!/|https?:|data:|\#|mailto:|tel:)#', $html) !== 1, 'no relative asset or page paths');
});

test('R6: new CSS is all scoped to .hd-page, .hd-404, .hd-submit, .hd-verify or .hd-access, with the design values', function () use ($repo) {
    $css = file_get_contents("$repo/redesign.css");
    $at = strpos($css, '/* ---------------------------- secondary pages (R6');
    assert_true($at !== false, 'R6 section present');
    assert_true($at > strpos($css, '/* ---------------------------- estate map (R5'), 'R6 follows R5');
    $r6 = preg_replace('#/\*.*?\*/#s', '', substr($css, strpos($css, '*/', $at) + 2));
    preg_match_all('#(?:^|[{}])\s*([^{}]+)\{#', $r6, $m);
    $selectors = array_filter($m[1], fn ($sel) => !str_starts_with(trim($sel), '@'));
    assert_true(count($selectors) > 60, 'found the R6 rules');
    foreach ($selectors as $sel) {
        foreach (explode(',', $sel) as $one) {
            assert_true(preg_match('#^\s*\.hd-(page|404|submit|verify|access)([\s.:\[\#>]|$)#', $one) === 1, 'unscoped R6 rule: ' . trim($one));
            assert_true(preg_match('#\.ab-body#', $one) !== 1, 'R6 rule on .ab-body: ' . trim($one));
        }
    }
    foreach (['border: 1px solid #8b9a91', 'min-height: 52px', 'padding: 0 14px', 'font-size: 16px', '#e6f0e9', '#f7f9f7', '#53615a', 'border: 2px dashed #8b9a91',
              'outline: 3px solid var(--hd-yellow)', 'var(--hd-green-hover)', 'font-variant-numeric: tabular-nums', 'min-height: 44px'] as $s) assert_contains($s, $r6);
    // buttons filled green; product cards without the gold top border; pale green Apply box; verify page footer at the bottom
    assert_true(preg_match('#\.hd-page \.finance-btn-primary \{[^}]*background: var\(--hd-green\)#', $r6) === 1, 'green primary button');
    assert_true(preg_match('#\.hd-page \.finance-btn-primary:disabled \{[^}]*opacity#', $r6) === 1, 'dimmed disabled button');
    assert_true(preg_match('#\.hd-access \.ab-product-card \{[^}]*border: 1px solid var\(--hd-line\)[^}]*border-radius: var\(--hd-radius-md\)#', $r6) === 1, 'product card border');
    assert_true(preg_match('#\.hd-access \.ab-cta-section \{[^}]*background: \#e6f0e9#', $r6) === 1, 'pale green Apply box');
    assert_true(preg_match('#\.hd-verify \{[^}]*display: flex;[^}]*flex-direction: column#', $r6) === 1 && preg_match('#\.hd-verify \.ab-main \{[^}]*flex: 1 0 auto#', $r6) === 1, 'verify footer at the bottom');
    assert_true(preg_match('#\.hd-404 a\.home-link \{[^}]*min-height: 52px;[^}]*background: var\(--hd-green\);[^}]*border-radius: 10px#s', $r6) === 1, '404 button');
    foreach (['var(--gold', '#a97a26', 'Source Serif', 'IBM Plex', 'font-mono', 'font-display'] as $s) assert_not_contains($s, $r6);
});

test('R6: styles.css unchanged (same blob as R5) and the JavaScript the pages use still renders the same text', function () use ($repo) {
    // git blob id of styles.css at R5 (f185503); a styles.css edit must be a deliberate, reviewed change to this test
    $css = file_get_contents("$repo/styles.css");
    assert_same('a5ceebd77cc3acbbc9cd9be322fffd4bf2468088', sha1('blob ' . strlen($css) . "\0" . $css));
    assert_not_contains('hd-page', $css);
    // analytics.js still tracks the ab-calc- inputs
    assert_contains('ab-calc-', file_get_contents("$repo/analytics.js"));
});

test('R6: nothing on the four pages links to /for-sale, /sell or /account', function () use ($repo) {
    foreach (['404.html', 'submit.html', 'verify-estate.html', 'access-bank.html'] as $f) {
        foreach (hrefs(file_get_contents("$repo/$f")) as $href) {
            assert_true(preg_match('#^(https?://[^/]+)?/?(for-sale|sell|account)(/|\?|$|\.|\#)#', $href) !== 1, "$f links to $href");
        }
    }
});

test_summary();
