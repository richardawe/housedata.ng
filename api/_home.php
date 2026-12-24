<?php
/**
 * Redesign R2: the new homepage at / (Main mockup), built from real data
 * only. index.php loads the data and prints home_page_html().
 *
 *   - Search sends the typed words to the estate map at /estates?q=…,
 *     which fills its search box (there is no properties-for-sale page yet).
 *   - "New on the market" shows one honest line: no sample listings.
 *   - "Auctions closing next" lists the real upcoming lots, soonest first,
 *     or says plainly that there are none and links to past auctions.
 *   - The estates section uses real counts (total, government, private) and
 *     the five states with the most estates.
 *   - The selling band keeps its heading and text only: no fee line and no
 *     "List a property" button until the fee is set and /sell exists.
 *
 * Any section whose data cannot be read is shown with a plain "could not be
 * loaded" line rather than made-up numbers.
 */
require_once __DIR__ . '/_auctions.php';

/** How many upcoming lots and state bars the homepage shows. */
const HOME_LOT_COUNT = 3;
const HOME_STATE_COUNT = 5;

/**
 * Estate counts from one grouped query: total, by type, states covered and
 * the busiest states. $rows are ['state' => …, 'type' => …, 'n' => …].
 */
function home_estate_stats(array $rows): array {
    $byState = [];
    $types = ['Government' => 0, 'Private' => 0];
    $total = 0;
    foreach ($rows as $r) {
        $n = (int) $r['n'];
        $total += $n;
        $types[$r['type']] = ($types[$r['type']] ?? 0) + $n;
        $byState[$r['state']] = ($byState[$r['state']] ?? 0) + $n;
    }
    uksort($byState, fn ($a, $b) => ($byState[$b] <=> $byState[$a]) ?: strcmp($a, $b));
    $top = array_slice($byState, 0, HOME_STATE_COUNT, true);
    $missing = array_diff(NIGERIAN_STATES, array_keys($byState));
    return [
        'total' => $total,
        'government' => $types['Government'],
        'private' => $types['Private'],
        'states_covered' => count($byState),
        'every_state' => $total > 0 && count($missing) === 0,
        'top_states' => $top,
    ];
}

function home_estate_rows(PDO $pdo): array {
    return $pdo->query('SELECT state, type, count(*) AS n FROM estates WHERE is_active = true GROUP BY state, type')
        ->fetchAll(PDO::FETCH_ASSOC);
}

/** The next upcoming lots, soonest closing first (same order as /auctions). */
function home_upcoming_lots(array $lots, DateTimeInterface $now): array {
    return array_slice(auction_tabs($lots, $now)['upcoming'], 0, HOME_LOT_COUNT);
}

function home_plural(int $n, string $one, string $many): string {
    return number_format($n) . ' ' . ($n === 1 ? $one : $many);
}

/** "Lagos · AMCON · 10% deposit" for one lot row. */
function home_lot_meta(array $lot): string {
    $parts = [];
    if (stated($lot['state'] ?? null) !== null) $parts[] = $lot['state'];
    $seller = auction_seller_short($lot);
    if (trim($seller) !== '') $parts[] = $seller;
    $pct = stated($lot['deposit_percent'] ?? null);
    if ($pct !== null) $parts[] = rtrim(rtrim((string) $pct, '0'), '.') . '% deposit';
    elseif (stated($lot['deposit_amount_kobo'] ?? null) !== null) $parts[] = format_kobo((int) $lot['deposit_amount_kobo'], $lot['event_currency'] ?? 'NGN') . ' deposit';
    else $parts[] = 'deposit not stated';
    return implode(' · ', $parts);
}

function home_lots_html(?array $lots): string {
    if ($lots === null) {
        return '<p class="hd-home-empty">Auction lots could not be loaded just now. <a href="/auctions">Open the auction list</a>.</p>';
    }
    if (!$lots) {
        return '<p class="hd-home-empty">No upcoming auction lots right now. <a href="/auctions?tab=past">See past auctions</a>.</p>';
    }
    $html = '<ul class="hd-home-lots">';
    foreach ($lots as $lot) {
        $d = parse_timestamp($lot['bid_deadline'] ?? null);
        $date = $d === null
            ? '<span class="hd-home-lot-date hd-home-lot-nodate">Date not stated</span>'
            : '<span class="hd-home-lot-date"><b>' . h($d->setTimezone(lagos_tz())->format('j')) . '</b><span>' . h($d->setTimezone(lagos_tz())->format('F')) . '</span></span>';
        $html .= '<li><a class="hd-home-lot" href="' . h(auction_lot_path($lot['slug'])) . '">' . $date
            . '<span class="hd-home-lot-text"><b>' . h(auction_lot_heading($lot)) . '</b><span>' . h(home_lot_meta($lot)) . '</span></span></a></li>';
    }
    return $html . '</ul>';
}

function home_estates_html(?array $stats): string {
    if ($stats === null || $stats['total'] === 0) {
        return '<div class="hd-home-estates-text">
      <h2>Housing estates across Nigeria</h2>
      <p>' . ($stats === null ? 'Estate counts could not be loaded just now.' : 'No estates are listed yet.') . '</p>
      <a class="hd-home-btn-outline" href="/estates">Explore estates by state</a>
    </div>';
    }
    $heading = home_plural($stats['total'], 'housing estate', 'housing estates')
        . ($stats['every_state'] ? ', in every state' : ', across ' . home_plural($stats['states_covered'], 'state', 'states'));
    $max = max($stats['top_states']);
    $bars = '';
    foreach ($stats['top_states'] as $state => $n) {
        $w = $max > 0 ? round($n / $max * 100, 1) : 0;
        $bars .= '<li class="hd-home-bar"><span class="hd-home-bar-name">' . h($state) . '</span>'
            . '<span class="hd-home-bar-track" aria-hidden="true"><span class="hd-home-bar-fill" style="width: ' . $w . '%"></span></span>'
            . '<b class="hd-home-bar-n">' . (int) $n . '<span class="hd-sr"> estates</span></b></li>';
    }
    return '<div class="hd-home-estates-text">
      <h2>' . h($heading) . '</h2>
      <p>' . h(home_plural($stats['government'], 'government estate', 'government estates')) . ' and '
        . h(home_plural($stats['private'], 'private one', 'private ones')) . ', with status, location and the public source for each.</p>
      <a class="hd-home-btn-outline" href="/estates">Explore estates by state</a>
    </div>
    <div class="hd-home-bars">
      <p class="hd-sr">States with the most estates</p>
      <ul>' . $bars . '</ul>
    </div>';
}

/** The street drawing from the Main mockup's hero (decorative). */
function home_hero_svg(): string {
    return <<<'SVG'
<svg class="hd-home-street" viewBox="0 0 1440 300" preserveAspectRatio="xMidYMax slice" aria-hidden="true" focusable="false">
<circle cx="1210" cy="66" r="44" fill="#ffe08a"></circle>
<path d="M0 190c140-70 260-50 420-20s300-70 480-34 360-50 540 4v160H0z" fill="#7fb39a"></path>
<path d="M0 214c200-34 420-24 640-10s540-26 800 6v90H0z" fill="#5c9a7c"></path>
<g><path d="M60 118h150v132H60z" fill="#ffffff"></path><path d="M210 118h54v132h-54z" fill="#dbe4e4"></path><path d="M50 108h226v13H50z" fill="#26332d"></path><path d="M78 136h48v24H78zM144 136h48v24h-48zM78 178h48v24H78zM144 178h48v24h-48zM224 136h26v24h-26zM224 178h26v24h-26z" fill="#26414a"></path><path d="M78 136h48l-28 24H78zM144 178h48l-28 24h-20z" fill="#47707c"></path><path d="M70 163h130v6H70zM70 205h130v6H70z" fill="#0b5d3b"></path><path d="M118 218h34v32h-34z" fill="#8a4b26"></path></g>
<g><path d="M330 168h230v82H330z" fill="#fff4e2"></path><path d="M470 168h90v82h-90z" fill="#ecc9a0"></path><path d="M308 172l54-52h168l54 52z" fill="#a33d1c"></path><path d="M470 120h60l54 52H470z" fill="#842f14"></path><path d="M352 190h46v30h-46zM492 190h46v30h-46z" fill="#26414a"></path><path d="M352 190h46l-28 30h-18z" fill="#47707c"></path><path d="M426 186h30v64h-30z" fill="#6b3a1e"></path></g>
<g><path d="M690 92h210v158H690z" fill="#ffffff"></path><path d="M830 92h70v158h-70z" fill="#dbe4e4"></path><path d="M672 80h246v15H672z" fill="#26332d"></path><path d="M708 112h84v46h-84zM846 112h38v46h-38zM708 188h54v62h-54z" fill="#26414a"></path><path d="M708 112h84l-52 46h-32zM708 188h54l-38 62h-16z" fill="#47707c"></path><path d="M682 164h154v11H682z" fill="#26332d"></path><path d="M782 188h36v62h-36z" fill="#b93a16"></path><path d="M842 194h50v56h-50z" fill="#26332d"></path></g>
<g><path d="M1030 126h92v124h-92zM1214 126h94v124h-94z" fill="#fff4e2"></path><path d="M1122 112h92v138h-92z" fill="#ffd9a8"></path><path d="M1022 114h102v13h-102zM1116 100h104v13h-104zM1212 114h104v13h-104z" fill="#6e2a16"></path><path d="M1046 144h26v30h-26zM1084 144h24v30h-24zM1138 132h26v34h-26zM1176 132h24v34h-24zM1230 144h26v30h-26zM1268 144h24v30h-24z" fill="#26414a"></path><path d="M1048 202h24v48h-24zM1140 196h24v54h-24zM1232 202h24v48h-24z" fill="#8a4b26"></path><path d="M1080 206h34v44h-34zM1172 200h34v50h-34zM1264 206h36v44h-36z" fill="#26332d"></path></g>
<path d="M612 250c-3-60 0-108 8-150l8 1c-6 46-7 96-4 149zM968 250c-3-44 0-84 6-116l7 1c-5 36-6 74-3 115z" fill="#7a5a3c"></path>
<path d="M623 100c-30-20-56-12-70 14 26-12 48-12 70-9-20 9-34 26-34 48 11-22 22-34 38-42 6 20 20 34 42 40-12-17-20-29-31-45 20-3 37 6 51 23-6-31-31-48-62-34 6-14 17-23 34-25-20-9-37 3-38 30zM977 134c-24-16-44-10-56 11 21-10 38-10 56-7-16 7-27 21-27 38 9-17 18-27 30-33 5 16 16 27 34 32-10-14-16-23-25-36 16-2 30 5 41 18-5-25-25-38-50-27 5-11 14-18 27-20-16-7-29 2-30 24z" fill="#175438"></path>
<path d="M280 250c-4-22 8-36 22-32 14-2 24 14 20 32zM580 250c-4-18 6-30 18-27 12-2 20 12 17 27zM916 250c-2-14 8-24 20-20 12-2 18 10 15 20zM1330 250c-8-50 8-84 28-84s36 34 26 84z" fill="#1f6b45"></path>
<path d="M0 248h1440v52H0z" fill="#c98a5e"></path><path d="M0 274h1440v26H0z" fill="#a9653e"></path>
</svg>
SVG;
}

function home_page_html(?array $stats, ?array $lots): string {
    $title = 'Housedata.ng — Homes, land and auctions across Nigeria';
    $description = 'Housing estates in every Nigerian state and property auction notices from AMCON, NDIC, banks and courts, gathered from public sources in one place.';
    $ld = json_encode(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Housedata.ng', 'url' => SITE_ORIGIN . '/', 'description' => $description],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    return '<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . h($title) . '</title>
<meta name="description" content="' . h($description) . '">
<meta name="robots" content="index, follow">
<meta name="theme-color" content="#0b5d3b">
<link rel="canonical" href="' . SITE_ORIGIN . '/">

<meta property="og:type" content="website">
<meta property="og:site_name" content="Housedata.ng">
<meta property="og:title" content="' . h($title) . '">
<meta property="og:description" content="' . h($description) . '">
<meta property="og:url" content="' . SITE_ORIGIN . '/">
<meta property="og:image" content="https://housedata.ng/assets/og-image.png">
<meta property="og:locale" content="en_NG">
<meta name="twitter:card" content="summary_large_image">

<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
' . site_chrome_head_html() . '<script type="application/ld+json">' . $ld . '</script>
<script>
  // Old map links "/#estate=<id>" (the hash never reaches the server): the map is now at /estates.
  if (/^#estate=/.test(window.location.hash)) window.location.replace("/estates" + window.location.hash);
</script>
</head>
<body class="hd-home">

' . site_header_html() . '
<main>
<section class="hd-home-hero">
  <div class="hd-home-hero-inner">
    <h1>Homes, land and auctions across Nigeria</h1>
    <p class="hd-home-lede">Every property shows who is selling, where the details came from and what has been checked.</p>
    <form class="hd-home-search" action="/estates" method="get" role="search">
      <div class="hd-home-search-row">
        <label for="home-q" class="hd-sr">Search housing estates by name, area or state</label>
        <input id="home-q" name="q" type="search" placeholder="Estate, area or state, e.g. Ajah" autocomplete="off">
        <button type="submit">Search</button>
      </div>
      <p class="hd-home-search-note">Searches the housing estate map. <a href="/auctions">Browse property auctions</a></p>
    </form>
  </div>
  ' . home_hero_svg() . '
</section>

<section class="hd-home-section hd-home-new">
  <h2>New on the market</h2>
  <p>Properties for sale will appear here once sellers list them.</p>
</section>

<section class="hd-home-auctions">
  <div class="hd-home-auctions-inner">
    <div class="hd-home-auctions-text">
      <h2>Auctions closing next</h2>
      <p>Notices from AMCON, NDIC, banks and courts, gathered in one place. Past sales stay on record.</p>
      <a class="hd-home-btn-white" href="/auctions">See the auction calendar</a>
    </div>
    <div class="hd-home-auctions-list">
      ' . home_lots_html($lots) . '
    </div>
  </div>
</section>

<section class="hd-home-section hd-home-estates">
    ' . home_estates_html($stats) . '
</section>

<section class="hd-home-sell">
  <div class="hd-home-sell-inner">
    <h2>Selling? Pay only once we approve your listing</h2>
    <p>Owners, estate agents and developers can list. A person reviews every submission before it goes live.</p>
  </div>
</section>
</main>

' . site_footer_html() . '
<script src="/analytics.js?v=20260716"></script>
</body>
</html>
';
}
