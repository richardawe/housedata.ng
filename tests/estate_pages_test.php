<?php
/**
 * Rebuild Phase 1 tests: the /estate/{id} page, the /?estate=id redirect,
 * the sitemap, and migration 0006 with its rollback.
 *
 * Part 1 calls the render functions in api/_pages.php directly (no
 * database). Part 2 spins up a throwaway local Postgres cluster and PHP's
 * built-in web server (with scripts/dev-router.php standing in for
 * .htaccess) in a temp folder — no live database or setting is touched.
 * Part 2 skips itself if no local Postgres binaries are found. HTTP calls
 * use PHP streams, so the curl extension is not needed.
 *
 *   php tests/estate_pages_test.php
 */
require __DIR__ . '/_harness.php';
require __DIR__ . '/../api/_pages.php';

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

/** Text of the <title> and the content of a named <meta>, via DOM so escaping is checked too. */
function page_meta(string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp = new DOMXPath($doc);
    $meta = fn (string $name) => ($n = $xp->query("//meta[@name='$name']/@content")->item(0)) ? $n->nodeValue : null;
    $canon = $xp->query("//link[@rel='canonical']/@href")->item(0);
    return [
        'title' => $doc->getElementsByTagName('title')->item(0)->textContent ?? null,
        'description' => $meta('description'),
        'canonical' => $canon ? $canon->nodeValue : null,
        'text' => $doc->textContent,
    ];
}

/** Inner HTML of the estate page's parts (fact strip, details, source, contact panel, picture band), via DOM. */
function estate_sections(string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($doc);
    $inner = function (string $q) use ($xp, $doc): string {
        $n = $xp->query($q)->item(0);
        return $n ? $doc->saveHTML($n) : '';
    };
    return [
        'strip' => $inner("//dl[@class='hd-est-strip']"),
        'details' => $inner("//section[h2='Estate details']"),
        'source' => $inner("//section[h2='Source and checks']"),
        'contact' => $inner("//aside[contains(@class,'hd-est-aside')]"),
        'pics' => $inner("//div[contains(@class,'hd-est-pics')]"),
        'main' => $inner('//main'),
    ];
}

$fullRow = [
    'id' => 'lagos-test-gardens',
    'name' => 'Test Gardens Estate',
    'state' => 'Lagos', 'lga' => 'Ikorodu', 'area' => 'Igbogbo',
    'type' => 'Government', 'status' => 'Completed',
    'unit_types' => '2 & 3 bed flats', 'units_text' => '480 units',
    'price_range' => '₦25M – ₦40M',
    'agency_key' => 'HOMS', 'agency_display_name' => 'Lagos HOMS',
    'agency_name' => 'Lagos HOMS', 'agency_phone' => '07000000000 / 08000000000',
    'agency_email' => 'info@example.gov.ng', 'agency_website' => 'https://example.gov.ng',
    'contact_name' => null, 'contact_phone' => null, 'contact_email' => null, 'contact_website' => null,
    'source_note' => 'Compiled from the agency website.',
    'verified' => false, 'verified_at' => null,
    'verified_photo1_path' => null, 'verified_photo2_path' => null, 'verified_photo3_path' => null,
    'verification_method' => null, 'verification_recorded_at' => null,
];

$emptyRow = array_merge($fullRow, [
    'id' => 'oyo-bare-estate', 'name' => 'Bare Estate', 'state' => 'Oyo', 'lga' => 'Ibadan North', 'area' => 'Bodija',
    'type' => 'Private', 'status' => 'Announced',
    'unit_types' => null, 'units_text' => '', 'price_range' => null,
    'agency_key' => null, 'agency_display_name' => null, 'agency_name' => null, 'agency_phone' => null,
    'agency_email' => null, 'agency_website' => null, 'source_note' => '  ',
]);

// ---------------------------------------------------------------------
// Part 1: rendering (no database)
// ---------------------------------------------------------------------

test('page: existing estate has its own title, description and canonical URL', function () use ($fullRow) {
    $m = page_meta(estate_page_html($fullRow));
    assert_same('Test Gardens Estate, Igbogbo, Lagos — Housedata.ng', $m['title']);
    assert_same('https://housedata.ng/estate/lagos-test-gardens', $m['canonical']);
    assert_contains('Test Gardens Estate is a government housing estate in Igbogbo, Ikorodu, Lagos', $m['description']);
    assert_contains('Price: ₦25M – ₦40M.', $m['description']);
});

test('page: shows the estate\'s existing data', function () use ($fullRow) {
    $html = estate_page_html($fullRow);
    foreach (['2 &amp; 3 bed flats', '480 units', '₦25M – ₦40M', 'Lagos HOMS', 'info@example.gov.ng',
              'href="tel:07000000000"', 'Compiled from the agency website.', 'status-completed', 'popup-type-gov'] as $s) {
        assert_contains($s, $html);
    }
    assert_not_contains('Not stated', $html, 'a fully filled estate has nothing "Not stated"');
});

test('page: empty fields show "Not stated" and nothing is made up', function () use ($emptyRow) {
    $html = estate_page_html($emptyRow);
    $m = page_meta($html);
    // details: unit types, scale, price, agency (4); contact name/phone/email/website (4); source (1);
    // plus the fact strip at the top, which repeats unit types and scale (2) = 11
    assert_same(11, substr_count(strstr($html, '<body'), 'Not stated'), 'Not stated count in the page body');
    $sections = estate_sections($html);
    assert_same(2, substr_count($sections['strip'], 'Not stated'), 'fact strip: unit types, scale');
    assert_same(4, substr_count($sections['details'], 'Not stated'), 'details: unit types, scale, price, agency');
    assert_same(4, substr_count($sections['contact'], 'Not stated'), 'contact: name, phone, email, website');
    assert_same(1, substr_count($sections['source'], 'Not stated'), 'source');
    assert_contains('Price: Not stated.', $m['description']);
    assert_not_contains('₦', $html, 'no price invented');
    assert_not_contains('tel:', $html, 'no phone invented');
    assert_not_contains('mailto:', $html, 'no email invented');
    assert_not_contains('<img', $html, 'no photo invented');
    assert_not_contains('Verified', $html);
    assert_contains('popup-type-priv', $html);
});

test('page: "Verified" only with a recorded verification, with its date and check', function () use ($fullRow) {
    $withPhotosButUnverified = array_merge($fullRow, ['verified_photo1_path' => '/uploads/verification/x/a.jpg']);
    $html = estate_page_html($withPhotosButUnverified);
    assert_not_contains('Verified', $html);
    assert_not_contains('<img', $html, 'unverified photos are not shown');

    $verified = array_merge($withPhotosButUnverified, [
        'verified' => 't', 'verified_at' => '2026-11-03 10:00:00+00',
        'verification_method' => 'document_review', 'verification_recorded_at' => '2026-11-03 10:00:00+00',
    ]);
    $html = estate_page_html($verified);
    assert_contains('Verified &mdash; confirmed 3 Nov 2026', $html);
    assert_contains('reviewed by Housedata.ng', $html);
    assert_contains('<img src="/uploads/verification/x/a.jpg"', $html);
});

test('page: estate text is HTML-escaped', function () use ($fullRow) {
    $html = estate_page_html(array_merge($fullRow, ['name' => '<script>alert(1)</script> Estate', 'contact_website' => 'javascript:alert(1)', 'agency_key' => null]));
    assert_not_contains('<script>alert', $html);
    assert_not_contains('href="javascript:', $html);
});

test('page: a place name is not repeated when area and LGA match', function () use ($fullRow) {
    $m = page_meta(estate_page_html(array_merge($fullRow, ['area' => 'Yola South', 'lga' => 'Yola South', 'state' => 'Adamawa'])));
    assert_contains('estate in Yola South, Adamawa, Nigeria.', $m['description']);
});

test('page: Source row does not repeat the "Source:" label; empty note shows "Not stated"', function () use ($fullRow) {
    $sourceRow = function (array $row): ?string {
        $doc = new DOMDocument();
        @$doc->loadHTML(estate_page_html($row));
        $n = (new DOMXPath($doc))->query("//div[contains(@class,'estate-page-row')][span[@class='k' and text()='Source']]/span[2]")->item(0);
        return $n ? $n->textContent : null;
    };
    $cases = [
        'Source: public property listings.' => 'public property listings.',
        'Source: not stated.' => 'not stated.',
        'Completed July 2020. Source: Estate Intel.' => 'Completed July 2020. Source: Estate Intel.',
        'Compiled from the agency website.' => 'Compiled from the agency website.',
        'Source:' => 'Not stated',
        '  ' => 'Not stated',
    ];
    foreach ($cases as $note => $expected) {
        assert_same($expected, $sourceRow(array_merge($fullRow, ['source_note' => $note])), "Source row for " . var_export($note, true));
    }
    $html = estate_page_html(array_merge($fullRow, ['source_note' => 'Source: public property listings.']));
    assert_not_contains('Source: Source:', strip_tags(str_replace('</span><span>', '</span>: <span>', $html)), 'label plus note');
    $html = estate_page_html(array_merge($fullRow, ['source_note' => 'Source: <b>A & B</b>.']));
    assert_contains('&lt;b&gt;A &amp; B&lt;/b&gt;.', $html, 'note is still HTML-escaped');
    assert_not_contains('<b>A', $html);
});

// --- R4: estate page in the new design (Property mockup) ----------------

test('R4 page: no old green title banner; the estate name is the only h1', function () use ($fullRow) {
    $html = estate_page_html($fullRow);
    assert_not_contains('<header class="site-header">', $html);
    assert_not_contains('class="eyebrow"', $html);
    assert_not_contains('Housedata.ng &middot; Estates', $html);
    assert_not_contains('estate-page-card', $html);
    assert_same(1, substr_count($html, '<h1'), 'one h1');
    assert_contains('<h1>Test Gardens Estate</h1>', $html);
    assert_contains('<p class="hd-est-place">Igbogbo &middot; Ikorodu &middot; Lagos</p>', $html);
    assert_contains('<body class="ab-body hd-est">', $html);
    assert_contains('<header class="hd-header">', $html, 'shared header kept');
    assert_contains('<footer class="hd-footer">', $html, 'shared footer kept');
});

test('R4 page: "Estate" label with the status and type badges, on every estate', function () use ($fullRow, $emptyRow) {
    foreach ([[$fullRow, 'completed', 'Completed', 'gov', 'Government'], [$emptyRow, 'announced', 'Announced', 'priv', 'Private'],
              [array_merge($fullRow, ['status' => 'In Progress']), 'progress', 'In Progress', 'gov', 'Government']] as [$row, $cls, $status, $tcls, $type]) {
        assert_contains('<p class="hd-est-labels"><span class="record-label">Estate</span><span class="popup-status status-' . $cls . '">' . $status
            . '</span><span class="popup-type popup-type-' . $tcls . '">' . $type . '</span></p>', estate_page_html($row));
    }
});

test('R4 page: fact strip has Status, Type, Unit types and Scale only, never the price', function () use ($fullRow) {
    $s = estate_sections(estate_page_html($fullRow));
    preg_match_all('#<dt>([^<]+)</dt>#', $s['strip'], $m);
    assert_same(['Status', 'Type', 'Unit types', 'Scale'], $m[1]);
    assert_contains('<dd>2 &amp; 3 bed flats</dd>', $s['strip']);
    assert_contains('<dd>480 units</dd>', $s['strip']);
    assert_not_contains('₦', $s['strip'], 'no price in large type at the top');
    assert_contains('₦25M – ₦40M', $s['details'], 'price stays in the details list');
});

test('R4 page: details, source and contact rows keep every field and link', function () use ($fullRow) {
    $s = estate_sections(estate_page_html($fullRow));
    preg_match_all('#<span class="k">([^<]+)</span>#', $s['details'], $m);
    assert_same(['Status', 'Type', 'Area', 'LGA', 'State', 'Unit types', 'Scale', 'Price', 'Agency'], $m[1]);
    preg_match_all('#<span class="k">([^<]+)</span>#', $s['contact'], $m);
    assert_same(['Name', 'Phone', 'Email', 'Website'], $m[1]);
    assert_contains('<h2 id="hd-est-contact">Enquire</h2>', $s['contact']);
    assert_contains('<a href="tel:07000000000">07000000000 / 08000000000</a>', $s['contact']);
    assert_contains('<a href="mailto:info@example.gov.ng">info@example.gov.ng</a>', $s['contact']);
    assert_contains('<a href="https://example.gov.ng" target="_blank" rel="noopener">example.gov.ng</a>', $s['contact']);
    assert_contains('Compiled from the agency website.', $s['source']);
});

test('R4 page: the map link goes to /estates#estate=<id>, once', function () use ($fullRow) {
    $html = estate_page_html($fullRow);
    assert_contains('<a class="hd-est-back" href="/estates#estate=lagos-test-gardens">See this estate on the Housedata.ng map</a>', $html);
    assert_same(1, substr_count($html, 'href="/estates#estate=lagos-test-gardens"'));
});

test('R4 page: no photo shows a decorative house drawing, no <img>', function () use ($fullRow, $emptyRow) {
    foreach ([$fullRow, $emptyRow] as $row) {
        $s = estate_sections(estate_page_html($row));
        assert_contains('<svg class="hd-house', $s['pics']);
        assert_contains('aria-hidden="true"', $s['pics']);
        assert_not_contains('<img', $s['pics']);
    }
    // an unverified estate's stored photos are not shown either
    $s = estate_sections(estate_page_html(array_merge($fullRow, ['verified_photo1_path' => '/uploads/verification/x/a.jpg'])));
    assert_contains('<svg class="hd-house', $s['pics']);
    assert_not_contains('<img', $s['pics']);
});

test('R4 page: drawing kind from unit_types, duplex when mixed or none; tone from the id', function () use ($fullRow) {
    $cases = [
        'Serviced plots' => 'land', 'Land' => 'land', '3-bed terrace' => 'terrace', 'Terraced houses' => 'terrace',
        '2-bed bungalows' => 'bungalow', '2 & 3 bed flats' => 'block', 'Apartments' => 'block', '4-bed duplex' => 'duplex',
        'Detached houses' => 'villa', 'Villas' => 'villa',
        '2-bed flats, 3-bed bungalows' => 'duplex', 'Mixed' => 'duplex', 'Unconfirmed' => 'duplex',
        'Not yet detailed publicly' => 'duplex', '' => 'duplex',
    ];
    foreach ($cases as $text => $kind) {
        assert_same($kind, estate_drawing_kind(['unit_types' => $text]), var_export($text, true));
    }
    assert_same('duplex', estate_drawing_kind(['unit_types' => null]), 'null');
    assert_contains('<svg class="hd-house hd-house-block"', estate_page_html($fullRow));
    assert_contains('<svg class="hd-house hd-house-bungalow"', estate_page_html(array_merge($fullRow, ['unit_types' => '2-bed bungalows'])));
    assert_true(in_array(estate_drawing_tone($fullRow), ['day', 'dusk', 'clear'], true));
    assert_same(estate_drawing_tone($fullRow), estate_drawing_tone($fullRow), 'stable per id');
    $tones = [];
    foreach (range(1, 30) as $i) $tones[estate_drawing_tone(['id' => "estate-$i"])] = true;
    assert_same(3, count($tones), 'all three tones are used across estates');
});

test('R4 page: a verified estate shows its verified photos in the picture band instead of the drawing', function () use ($fullRow) {
    $verified = array_merge($fullRow, [
        'verified' => 't', 'verified_at' => '2026-11-03 10:00:00+00',
        'verification_method' => 'site_visit', 'verification_recorded_at' => '2026-11-03 10:00:00+00',
        'verified_photo1_path' => '/uploads/verification/x/a.jpg', 'verified_photo2_path' => '/uploads/verification/x/b.jpg',
        'verified_photo3_path' => 'https://elsewhere.example/c.jpg',
    ]);
    $s = estate_sections(estate_page_html($verified));
    assert_not_contains('<svg', $s['pics'], 'no drawing when there is a photo');
    assert_contains('<a href="/uploads/verification/x/a.jpg" target="_blank" rel="noopener"><img src="/uploads/verification/x/a.jpg" alt="Verified photo of Test Gardens Estate">', $s['pics']);
    assert_contains('<img src="/uploads/verification/x/b.jpg" alt="Verified photo of Test Gardens Estate" loading="lazy">', $s['pics']);
    assert_not_contains('elsewhere.example', estate_page_html($verified), 'only paths under /uploads/');
    assert_contains('Verified — confirmed 3 Nov 2026', $s['source'], 'verified line in Source and checks');
    assert_contains('Verified &mdash; confirmed 3 Nov 2026', estate_page_html($verified));
    assert_contains('<span class="k">Checked</span><span class="v">site visit</span>', $s['source']);

    // verified but no photo: the drawing
    $s = estate_sections(estate_page_html(array_merge($verified, ['verified_photo1_path' => null, 'verified_photo2_path' => null, 'verified_photo3_path' => null])));
    assert_contains('<svg class="hd-house', $s['pics']);
});

test('R4 page: canonical, robots, Open Graph and JSON-LD unchanged', function () use ($fullRow) {
    $html = estate_page_html($fullRow);
    foreach ([
        '<link rel="canonical" href="https://housedata.ng/estate/lagos-test-gardens">',
        '<meta name="robots" content="index, follow">',
        '<meta name="theme-color" content="#073d27">',
        '<meta property="og:type" content="website">',
        '<meta property="og:site_name" content="Housedata.ng">',
        '<meta property="og:title" content="Test Gardens Estate, Igbogbo, Lagos — Housedata.ng">',
        '<meta property="og:url" content="https://housedata.ng/estate/lagos-test-gardens">',
        '<meta property="og:image" content="https://housedata.ng/assets/og-image.png">',
        '<meta property="og:locale" content="en_NG">',
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Place","name":"Test Gardens Estate","url":"https://housedata.ng/estate/lagos-test-gardens","address":{"@type":"PostalAddress","addressLocality":"Igbogbo","addressRegion":"Lagos","addressCountry":"NG"}}</script>',
        '<link rel="stylesheet" href="/styles.css?v=20260716">',
        '<link rel="stylesheet" href="/redesign.css?v=' . REDESIGN_CSS_VERSION . '">',
    ] as $s) assert_contains($s, $html);
});

test('R4 page: none of the mockup\'s sample features, check badges or dead links', function () use ($fullRow, $emptyRow) {
    $verified = array_merge($fullRow, ['verified' => 't', 'verified_at' => '2026-11-03 10:00:00+00', 'verification_method' => 'phone_call',
        'verified_photo1_path' => '/uploads/verification/x/a.jpg']);
    foreach ([$fullRow, $emptyRow, $verified] as $row) {
        $html = estate_page_html($row);
        $main = estate_sections($html)['main'];
        foreach (['<form', '<input', '<textarea', 'Ask the seller', 'Send enquiry', 'Save property', 'Report this listing',
                  'monthly cost', 'Price history', 'Access road', '>Parking<', '>Garden<', '>House<', 'Sample', 'sample', '285,000,000',
                  'What we checked', 'About the property', 'Title document', 'Seller identity', 'Right to sell', 'Land registry',
                  'For sale', 'for sale', 'nearby', 'Back to results'] as $s) {
            assert_not_contains($s, $main, $row['id']);
        }
        foreach (['href="/for-sale', 'href="/sell', 'href="/account', 'href="/verify', 'href="/property'] as $s) {
            assert_not_contains($s, $html, $row['id']);
        }
    }
});

test('ids: only slug-shaped ids are accepted', function () {
    assert_true(estate_id_is_valid('lagos-oba-adeboruwa'));
    assert_true(!estate_id_is_valid(''), 'empty');
    assert_true(!estate_id_is_valid('../etc/passwd'), 'path');
    assert_true(!estate_id_is_valid(str_repeat('a', 81)), 'too long');
    assert_true(!estate_id_is_valid(['x']), 'array');
});

test('sitemap: keeps the three existing URLs and adds one entry per estate', function () {
    $xml = sitemap_xml([['id' => 'a-1', 'updated_at' => '2026-12-01 09:00:00+00'], ['id' => 'b-2', 'updated_at' => null], ['id' => 'bad id', 'updated_at' => null]]);
    $doc = simplexml_load_string($xml);
    $locs = array_map('strval', $doc->xpath('//*[local-name()="loc"]'));
    assert_same([
        'https://housedata.ng/', 'https://housedata.ng/access-bank.html', 'https://housedata.ng/submit.html',
        'https://housedata.ng/estate/a-1', 'https://housedata.ng/estate/b-2',
    ], $locs);
    assert_contains('<lastmod>2026-12-01</lastmod>', $xml);
});

// ---------------------------------------------------------------------
// Part 2: migration + rollback, and the pages through a real web server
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
    test('migration, redirect and page tests against a local database', function () { throw new SkipTest('no local Postgres (initdb/pg_ctl) found'); });
    test_summary();
}

$tmp = sys_get_temp_dir() . '/hd-pages-' . bin2hex(random_bytes(4));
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
$m0006 = "$repo/db/migrations/0006_rebuild_phase1_tables.sql";
$rollback = "$repo/db/rollback/0006_rebuild_phase1_tables_rollback.sql";
$before0006 = array_values(array_filter($migrations, fn ($f) => basename($f) < '0006'));
$newTables = ['agent_runs', 'auction_events', 'auction_lots', 'candidates', 'listings', 'media',
              'payments', 'price_history', 'properties', 'source_documents', 'sources'];

foreach (['hd', 'hd_before', 'hd_rollback'] as $db) run("$psql -d postgres -c " . escapeshellarg("CREATE DATABASE $db"));
foreach ($migrations as $f) run("$psql -d hd -f " . escapeshellarg($f));
foreach ($before0006 as $f) {
    run("$psql -d hd_before -f " . escapeshellarg($f));
    run("$psql -d hd_rollback -f " . escapeshellarg($f));
}

$pdo = new PDO("pgsql:host=$pgSock;port=$pgPort;dbname=hd", 'hd', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

test('migration 0006: creates every table from the brief', function () use ($pdo, $newTables) {
    $rows = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($newTables as $t) assert_true(in_array($t, $rows, true), "missing table $t");
});

test('migration 0006: money columns are integers (kobo) with a currency column', function () use ($pdo) {
    $cols = $pdo->query("SELECT table_name, column_name, data_type FROM information_schema.columns
                         WHERE table_schema = 'public' AND (column_name LIKE '%kobo' OR column_name = 'currency')")->fetchAll();
    $byTable = [];
    foreach ($cols as $c) $byTable[$c['table_name']][$c['column_name']] = $c['data_type'];
    foreach (['listings', 'auction_events', 'auction_lots', 'payments', 'price_history'] as $t) {
        assert_true(isset($byTable[$t]['currency']), "$t has no currency column");
        foreach ($byTable[$t] as $name => $type) {
            if ($name !== 'currency') assert_same('bigint', $type, "$t.$name");
        }
    }
});

test('migration 0006: status values follow the brief and the rules hold', function () use ($pdo) {
    $pdo->exec("INSERT INTO estates (id, name, state, lga, area, type, status, lat, lng) VALUES ('fk-estate', 'FK', 'Lagos', 'Ikeja', 'Ikeja', 'Private', 'Completed', 6.6, 3.3)");
    $propertyId = $pdo->query("INSERT INTO properties (state, estate_id) VALUES ('Lagos', 'fk-estate') RETURNING id")->fetchColumn();
    $pdo->exec("INSERT INTO listings (property_id, seller_name, seller_email, seller_role, status) VALUES ($propertyId, 'S', 's@example.com', 'owner', 'changes_requested')");
    $eventId = $pdo->query("INSERT INTO auction_events (title, seller_body, seller_body_kind, source_url) VALUES ('Notice', 'AMCON', 'amcon', 'https://example.com/n.pdf') RETURNING id")->fetchColumn();
    $pdo->exec("INSERT INTO auction_lots (event_id, lot_number, status) VALUES ($eventId, '1', 'result_not_published')");

    $mustFail = [
        'unknown listing status' => "INSERT INTO listings (property_id, seller_name, seller_email, seller_role, status) VALUES ($propertyId, 'S', 's@example.com', 'owner', 'published')",
        'live listing without dates' => "INSERT INTO listings (property_id, seller_name, seller_email, seller_role, status) VALUES ($propertyId, 'S', 's@example.com', 'owner', 'live')",
        'price as text' => "INSERT INTO listings (property_id, seller_name, seller_email, seller_role, asking_price_kobo) VALUES ($propertyId, 'S', 's@example.com', 'owner', '25 million')",
        'unknown lot status' => "INSERT INTO auction_lots (event_id, lot_number, status) VALUES ($eventId, '2', 'estimated')",
        'sold price on an unsold lot' => "INSERT INTO auction_lots (event_id, lot_number, status, sold_price_kobo) VALUES ($eventId, '3', 'unsold', 100)",
        'same lot number twice' => "INSERT INTO auction_lots (event_id, lot_number) VALUES ($eventId, '1')",
        'auction event with no source' => "INSERT INTO auction_events (title, seller_body, seller_body_kind) VALUES ('X', 'NDIC', 'ndic')",
        'public ID document' => "INSERT INTO media (property_id, kind, path, visibility) VALUES ($propertyId, 'id_document', 'p/x.pdf', 'public')",
        'property linked to a missing estate' => "INSERT INTO properties (state, estate_id) VALUES ('Lagos', 'no-such-estate')",
        'duplicate candidate' => "INSERT INTO candidates (kind, dedupe_key, extracted_data) VALUES ('auction_lot', 'k1', '{}'), ('auction_lot', 'k1', '{}')",
    ];
    foreach ($mustFail as $label => $sql) {
        $failed = false;
        try { $pdo->exec($sql); } catch (PDOException $e) { $failed = true; }
        assert_true($failed, "should have been refused: $label");
    }
    $pdo->exec('DELETE FROM auction_lots; DELETE FROM auction_events; DELETE FROM listings; DELETE FROM properties');
    $pdo->exec("DELETE FROM estates WHERE id = 'fk-estate'");
});

/** Schema dump minus pg_dump's per-run random \restrict / \unrestrict token lines. */
function schema_lines(string $pgDump, string $db): array {
    return array_values(array_filter(explode("\n", run("$pgDump -d $db")), fn ($l) => !preg_match('/^\\\\(un)?restrict /', $l)));
}

test('rollback: schema returns exactly to how it was before 0006', function () use ($psql, $pgDump, $m0006, $rollback) {
    $before = schema_lines($pgDump, 'hd_before');
    run("$psql -d hd_rollback -f " . escapeshellarg($m0006));
    assert_true($before !== schema_lines($pgDump, 'hd_rollback'), '0006 should change the schema');
    run("$psql -d hd_rollback -f " . escapeshellarg($rollback));
    $after = schema_lines($pgDump, 'hd_rollback');
    $diff = array_merge(array_diff($before, $after), array_diff($after, $before));
    assert_same([], array_values(array_slice($diff, 0, 10)), 'schema lines that differ after rollback');
    assert_same(count($before), count($after), 'schema line count after rollback');
    // And the migration can be applied again afterwards.
    run("$psql -d hd_rollback -f " . escapeshellarg($m0006));
});

// --- Fixture estates -------------------------------------------------

$pdo->exec("INSERT INTO agencies (key, name, phone, email, website) VALUES ('HOMS', 'Lagos State Mortgage Board (Lagos HOMS)', '07044519311', 'info@lagoshoms.gov.ng', 'https://www.lagoshoms.gov.ng')");
$ins = $pdo->prepare('INSERT INTO estates (id, name, state, lga, area, type, status, lat, lng, unit_types, units_text, price_range, agency_key,
                      contact_name, contact_phone, contact_email, contact_website, source_note, is_active)
                      VALUES (:id, :name, :state, :lga, :area, :type, :status, 6.5, 3.4, :ut, :units, :price, :agency, :cn, :cp, :ce, :cw, :note, :active)');
$fixtures = [
    ['lagos-gov-estate', 'Gov Estate', 'Lagos', 'Ikorodu', 'Igbogbo', 'Government', 'Completed', '2 bed flats', '200 units', '₦30M', 'HOMS', null, null, null, null, 'Agency site.', true],
    ['abuja-private-estate', 'Private Estate', 'FCT', 'AMAC', 'Lugbe', 'Private', 'In Progress', '4 bed duplex', null, null, null, 'Dev Co', '08030000000', null, null, 'Developer site.', true],
    ['oyo-bare-estate', 'Bare Estate', 'Oyo', 'Ibadan North', 'Bodija', 'Private', 'Announced', null, null, null, null, null, null, null, null, null, true],
    ['lagos-hidden-estate', 'Hidden Estate', 'Lagos', 'Ikeja', 'Ikeja GRA', 'Private', 'Planned', null, null, null, null, null, null, null, null, null, false],
];
foreach ($fixtures as $f) {
    $ins->execute(array_combine([':id', ':name', ':state', ':lga', ':area', ':type', ':status', ':ut', ':units', ':price', ':agency', ':cn', ':cp', ':ce', ':cw', ':note', ':active'],
        array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $f)));
}
$activeIds = ['abuja-private-estate', 'lagos-gov-estate', 'oyo-bare-estate'];

// --- Site copy + web server ------------------------------------------

$site = "$tmp/site";
mkdir("$site/api", 0777, true);
mkdir("$site/scripts", 0777, true);
foreach (glob("$repo/api/*.php") as $file) copy($file, "$site/api/" . basename($file));
foreach (['estate.php', 'sitemap.php', 'index.html', 'index.php', 'estates.html', '404.html', 'sitemap.xml', 'app.js', 'styles.css'] as $file) copy("$repo/$file", "$site/$file");
copy("$repo/scripts/dev-router.php", "$site/scripts/dev-router.php");
file_put_contents("$site/api/config.php", '<?php
define("DB_HOST", ' . var_export($pgSock, true) . ');
define("DB_PORT", "' . $pgPort . '");
define("DB_NAME", "hd");
define("DB_USER", "hd");
define("DB_PASS", "");
define("RATE_LIMIT_SALT", "pages-test-salt");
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

/** GET without following redirects. Returns status, headers (lower-cased names) and body. */
function get(string $path): array {
    global $webPort;
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 20]]);
    $body = @file_get_contents("http://127.0.0.1:$webPort$path", false, $ctx);
    $status = 0;
    $headers = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) { $status = (int) $m[1]; continue; }
        [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
        $headers[strtolower(trim($k))] = trim($v);
    }
    return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
}

test('estate page: government estate is served with its data', function () {
    $r = get('/estate/lagos-gov-estate');
    assert_same(200, $r['status']);
    $m = page_meta($r['body']);
    assert_same('Gov Estate, Igbogbo, Lagos — Housedata.ng', $m['title']);
    assert_same('https://housedata.ng/estate/lagos-gov-estate', $m['canonical']);
    assert_contains('Price: ₦30M.', $m['description']);
    assert_contains('Lagos State Mortgage Board (Lagos HOMS)', $r['body']);
    assert_contains('info@lagoshoms.gov.ng', $r['body']);
});

test('estate page: private estate with no price shows "Not stated"', function () {
    $r = get('/estate/abuja-private-estate');
    assert_same(200, $r['status']);
    $m = page_meta($r['body']);
    assert_contains('Price: Not stated.', $m['description']);
    assert_contains('Dev Co', $r['body']);
    assert_contains('href="tel:08030000000"', $r['body']);
    assert_true(substr_count($r['body'], 'Not stated') >= 4, 'scale, price, email, website not stated');
});

test('estate page: estate with every optional field empty', function () {
    $r = get('/estate/oyo-bare-estate');
    assert_same(200, $r['status']);
    // 9 fields not stated, plus unit types and scale repeated in the fact strip
    assert_same(11, substr_count(strstr($r['body'], '<body'), 'Not stated'), 'Not stated count in the page body');
    assert_not_contains('Verified', $r['body']);
    assert_contains('<span class="record-label">Estate</span>', $r['body']);
    assert_contains('<svg class="hd-house hd-house-duplex"', $r['body'], 'no unit types: the duplex drawing');
    assert_not_contains('<img', $r['body']);
    assert_not_contains('<header class="site-header">', $r['body']);
});

test('estate page: unknown, inactive and malformed ids return 404', function () {
    foreach (['/estate/no-such-estate', '/estate/lagos-hidden-estate', '/estate/bad%21id', '/estate.php?id=no-such-estate'] as $path) {
        $r = get($path);
        assert_same(404, $r['status'], $path);
        assert_contains("This page doesn't exist", $r['body'], $path);
    }
});

test('redirect: /?estate=id answers 301 to /estate/id', function () {
    foreach (['/?estate=lagos-gov-estate', '/index.html?estate=lagos-gov-estate', '/?utm_source=x&estate=lagos-gov-estate'] as $path) {
        $r = get($path);
        assert_same(301, $r['status'], $path);
        assert_same('/estate/lagos-gov-estate', $r['headers']['location'] ?? null, $path);
    }
});

test('redirect: unknown or inactive id still opens the homepage as today', function () {
    foreach (['/?estate=no-such-estate', '/?estate=lagos-hidden-estate', '/?estate=', '/?estate=%3Cscript%3E'] as $path) {
        $r = get($path);
        assert_same(200, $r['status'], $path);
        assert_contains('id="map"', $r['body'], $path);
    }
});

test('estate map at /estates and estates API still work (R2 moved the map from /)', function () {
    $r = get('/estates');
    assert_same(200, $r['status']);
    assert_contains('id="map"', $r['body']);
    assert_contains('<script src="/app.js?v=', $r['body']);
    assert_contains('<link rel="canonical" href="https://housedata.ng/estates">', $r['body']);
    $api = get('/api/estates.php');
    assert_same(200, $api['status']);
    assert_same(3, count(json_decode($api['body'], true)), 'active estates from the API');
});

test('R2 routes: /estates/ 301s to /estates, /index.html 301s to /, /?signin=1 302s to /estates?signin=1', function () {
    $r = get('/estates/');
    assert_same(301, $r['status']);
    assert_same('/estates', $r['headers']['location'] ?? null);
    $r = get('/estates/?q=Lugbe');
    assert_same('/estates?q=Lugbe', $r['headers']['location'] ?? null);
    $r = get('/index.html');
    assert_same(301, $r['status']);
    assert_same('/', $r['headers']['location'] ?? null);
    $r = get('/?signin=1');
    assert_same(302, $r['status']);
    assert_same('/estates?signin=1', $r['headers']['location'] ?? null);
    $r = get('/estates?signin=1');
    assert_same(200, $r['status']);
    assert_contains('id="modal-login"', $r['body']);
});

test('R5 route: /?login=error 302s to /estates?login=error (no-store), which serves the map with its sign-in dialog', function () {
    $r = get('/?login=error');
    assert_same(302, $r['status']);
    assert_same('/estates?login=error', $r['headers']['location'] ?? null);
    assert_same('no-store', $r['headers']['cache-control'] ?? null);
    $r = get('/?signin=1');
    assert_same('/estates?signin=1', $r['headers']['location'] ?? null, '/?signin=1 unchanged');
    assert_same('no-store', $r['headers']['cache-control'] ?? null);
    $r = get('/?login=other');
    assert_same(200, $r['status'], 'only login=error redirects');
    assert_contains('<h1>Homes, land and auctions across Nigeria</h1>', $r['body']);
    $r = get('/estates?login=error');
    assert_same(200, $r['status']);
    assert_contains('<body class="hd-map">', $r['body']);
    assert_contains('id="modal-login"', $r['body']);
    assert_contains('id="login-status"', $r['body']);
    assert_not_contains('<header class="site-header">', $r['body']);
});

test('R2 homepage at /: the new design with real estate counts, not the map', function () {
    $r = get('/');
    assert_same(200, $r['status']);
    $b = $r['body'];
    assert_not_contains('id="map"', $b);
    assert_contains('<h1>Homes, land and auctions across Nigeria</h1>', $b);
    assert_contains('<form class="hd-home-search" action="/estates" method="get" role="search">', $b);
    // fixtures: 3 active estates (1 government, 2 private) in Lagos, FCT and Oyo; the inactive one is not counted
    assert_contains('<h2>3 housing estates, across 3 states</h2>', $b);
    assert_contains('1 government estate and 2 private ones, with status, location and the public source for each.', $b);
    preg_match_all('#<span class="hd-home-bar-name">([^<]+)</span>.*?<b class="hd-home-bar-n">(\d+)<#', $b, $m);
    assert_same(['FCT', 'Lagos', 'Oyo'], $m[1]);
    assert_same(['1', '1', '1'], $m[2]);
    assert_contains('<a class="hd-home-btn-outline" href="/estates">Explore estates by state</a>', $b);
    assert_contains('No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.', $b);
});

test('R2 homepage still renders, without numbers, when the database is unreachable', function () use ($site) {
    $config = file_get_contents("$site/api/config.php");
    file_put_contents("$site/api/config.php", str_replace('define("DB_NAME", "hd");', 'define("DB_NAME", "no_such_database");', $config));
    try {
        $r = get('/');
        assert_same(200, $r['status']);
        assert_contains('Estate counts could not be loaded just now.', $r['body']);
        assert_contains('Auction lots could not be loaded just now.', $r['body']);
        assert_true(preg_match('#\d+ housing estates#', $r['body']) !== 1, 'no made-up count');
    } finally {
        file_put_contents("$site/api/config.php", $config);
    }
});

test('sitemap: lists every active estate and the three existing URLs', function () use ($pdo, $activeIds) {
    $r = get('/sitemap.xml');
    assert_same(200, $r['status']);
    assert_contains('application/xml', $r['headers']['content-type'] ?? '');
    $doc = simplexml_load_string($r['body']);
    assert_true($doc !== false, 'sitemap is valid XML');
    $locs = array_map('strval', $doc->xpath('//*[local-name()="loc"]'));
    $expected = array_merge(
        ['https://housedata.ng/', 'https://housedata.ng/access-bank.html', 'https://housedata.ng/submit.html'],
        array_map(fn ($id) => "https://housedata.ng/estate/$id", $activeIds)
    );
    assert_same($expected, $locs);
    $activeInDb = (int) $pdo->query('SELECT count(*) FROM estates WHERE is_active')->fetchColumn();
    assert_same($activeInDb + 3, count($locs));
});

test('estate page: verified estate shows the recorded check', function () use ($pdo) {
    $pdo->exec("INSERT INTO users (email, is_admin) VALUES ('admin@example.com', true)");
    $pdo->exec("INSERT INTO estate_verifications (estate_id, verified_by, method, verified_at) VALUES ('lagos-gov-estate', 1, 'site_visit', '2026-10-01 12:00:00+00')");
    $pdo->exec("UPDATE estates SET verified = true, verified_at = '2026-10-01 12:00:00+00' WHERE id = 'lagos-gov-estate'");
    $r = get('/estate/lagos-gov-estate');
    assert_contains('Verified &mdash; confirmed 1 Oct 2026', $r['body']);
    assert_contains('site visit', $r['body']);
    assert_contains('<svg class="hd-house', $r['body'], 'verified, but no photo: still the drawing');

    $pdo->exec("UPDATE estates SET verified_photo1_path = '/uploads/verification/t/1.jpg' WHERE id = 'lagos-gov-estate'");
    $r = get('/estate/lagos-gov-estate');
    assert_contains('<img src="/uploads/verification/t/1.jpg" alt="Verified photo of Gov Estate">', $r['body']);
    assert_not_contains('<svg class="hd-house', $r['body'], 'photo replaces the drawing');
});

test_summary();
