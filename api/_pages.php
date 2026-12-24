<?php
/**
 * Server-rendered public pages (rebuild Phase 1): the /estate/{id} page
 * and the sitemap. Pure functions that take rows and return HTML/XML, so
 * tests can call them without a database; estate.php and sitemap.php do
 * the queries and send the responses.
 *
 * Brief rules applied here:
 *   - A field with no value shows "Not stated". Nothing is guessed or
 *     filled in: no price, contact, title status or photo is invented.
 *   - "Verified" only appears when estates.verified is true (set by the
 *     admin approval in api/admin/verification-review.php, which also
 *     writes the estate_verifications audit row), with the date and the
 *     check that was recorded.
 */

require_once __DIR__ . '/_site_chrome.php';

const SITE_ORIGIN = 'https://housedata.ng';
const NOT_STATED = 'Not stated';

/** Same lifecycle-status → badge-colour mapping as app.js's STATUS_CLASS. */
const ESTATE_STATUS_CLASS = [
    'Completed' => 'completed',
    'Announced' => 'announced',
    'Planned' => 'announced',
    'In Progress' => 'progress',
];

/** Plain-English label for estate_verifications.method. */
const VERIFICATION_METHOD_LABEL = [
    'phone_call' => 'phone call with the estate contact',
    'email_confirmation' => 'email confirmation from the estate contact',
    'site_visit' => 'site visit',
    'agency_portal' => 'agency portal record',
    'document_review' => 'details and photos confirmed by the estate contact, reviewed by Housedata.ng',
    'other' => 'other recorded check',
];

/** Estate ids are slugs (see data.js and generate_estate_slug()); anything else can't exist. */
function estate_id_is_valid($id): bool {
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) === 1;
}

function estate_page_path(string $id): string {
    return '/estate/' . rawurlencode($id);
}

function estate_page_url(string $id): string {
    return SITE_ORIGIN . estate_page_path($id);
}

function h($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Trimmed value, or null when empty/whitespace. */
function stated($value): ?string {
    if ($value === null) return null;
    $value = trim((string) $value);
    return $value === '' ? null : $value;
}

/** Non-empty place parts, with repeats dropped (area and LGA are often the same name). */
function place_parts(array $row, array $keys): array {
    $out = [];
    foreach ($keys as $k) {
        $v = stated($row[$k] ?? null);
        if ($v !== null && !in_array(mb_strtolower($v), array_map('mb_strtolower', $out), true)) $out[] = $v;
    }
    return $out;
}

/** Escaped value, or the "Not stated" marker. */
/**
 * The estate page's Source row already has the label "Source", so a note
 * that starts with "Source:" is shown without it (otherwise the row reads
 * "Source: Source: ..."). The stored note is unchanged, and the map popup,
 * which has no label, still prints the full note.
 */
function source_row_text($note): ?string {
    $note = stated($note);
    if ($note === null) return null;
    return stated(preg_replace('/^Source:\s*/i', '', $note));
}

function value_or_not_stated($value): string {
    $value = stated($value);
    return $value === null ? '<span class="popup-no-contact">' . NOT_STATED . '</span>' : h($value);
}

/**
 * Loads one ACTIVE estate with its agency contact and its latest recorded
 * verification. Returns null if the id is unknown or the estate is
 * inactive.
 */
function estate_page_fetch(PDO $pdo, string $id): ?array {
    $stmt = $pdo->prepare(
        'SELECT e.*, a.name AS agency_name, a.phone AS agency_phone, a.email AS agency_email, a.website AS agency_website,
                v.method AS verification_method, v.verified_at AS verification_recorded_at
         FROM estates e
         LEFT JOIN agencies a ON a.key = e.agency_key
         LEFT JOIN LATERAL (
             SELECT method, verified_at FROM estate_verifications
             WHERE estate_id = e.id ORDER BY verified_at DESC LIMIT 1
         ) v ON true
         WHERE e.id = :id AND e.is_active = true'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Same rule as format_estate() in api/estates.php: agency contact if linked, else the estate's own. */
function estate_enquiry_contact(array $row): array {
    if (!empty($row['agency_key'])) {
        return [
            'name' => $row['agency_name'] ?? null,
            'phone' => $row['agency_phone'] ?? null,
            'email' => $row['agency_email'] ?? null,
            'website' => $row['agency_website'] ?? null,
        ];
    }
    return [
        'name' => $row['contact_name'] ?? null,
        'phone' => $row['contact_phone'] ?? null,
        'email' => $row['contact_email'] ?? null,
        'website' => $row['contact_website'] ?? null,
    ];
}

function estate_is_verified(array $row): bool {
    $v = $row['verified'] ?? false;
    return $v === true || $v === 't' || $v === 1 || $v === '1' || $v === 'true';
}

function format_date_en_gb(?string $timestamp): ?string {
    if (!$timestamp) return null;
    try {
        return (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('Africa/Lagos'))->format('j M Y');
    } catch (Exception $e) {
        return null;
    }
}

function estate_page_title(array $row): string {
    $place = implode(', ', place_parts($row, ['area', 'state']));
    return $row['name'] . ($place !== '' ? ', ' . $place : '') . ' — Housedata.ng';
}

/** Built only from the estate's own fields; a missing price says so instead of guessing. */
function estate_meta_description(array $row): string {
    $type = ($row['type'] ?? '') === 'Private' ? 'private' : 'government';
    $place = implode(', ', place_parts($row, ['area', 'lga', 'state']));
    $price = stated($row['price_range'] ?? null);
    $text = $row['name'] . ' is a ' . $type . ' housing estate in ' . $place . ', Nigeria. '
        . 'Status: ' . (stated($row['status'] ?? null) ?? NOT_STATED) . '. '
        . 'Price: ' . ($price ?? NOT_STATED) . '.';
    $text = preg_replace('/\s+/u', ' ', $text);
    return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 297)) . '…' : $text;
}

function estate_contact_html(array $contact): string {
    $rows = [];
    $rows[] = ['Name', value_or_not_stated($contact['name'])];

    $phone = stated($contact['phone']);
    $rows[] = ['Phone', $phone === null ? value_or_not_stated(null)
        : '<a href="tel:' . h(preg_replace('/\s/', '', explode(' / ', $phone)[0])) . '">' . h($phone) . '</a>'];

    $email = stated($contact['email']);
    $rows[] = ['Email', $email === null ? value_or_not_stated(null)
        : '<a href="mailto:' . h($email) . '">' . h($email) . '</a>'];

    $website = stated($contact['website']);
    $websiteOk = $website !== null && preg_match('#^https?://#i', $website);
    $rows[] = ['Website', !$websiteOk ? value_or_not_stated($website)
        : '<a href="' . h($website) . '" target="_blank" rel="noopener">' . h(preg_replace('#^https?://#i', '', $website)) . '</a>'];

    $html = '';
    foreach ($rows as [$k, $v]) {
        $html .= '<div class="popup-row estate-page-row"><span class="k">' . h($k) . '</span><span>' . $v . '</span></div>';
    }
    return $html;
}

function estate_page_html(array $row): string {
    $id = (string) $row['id'];
    $title = estate_page_title($row);
    $description = estate_meta_description($row);
    $canonical = estate_page_url($id);
    $statusCls = ESTATE_STATUS_CLASS[$row['status'] ?? ''] ?? 'completed';
    $typeCls = ($row['type'] ?? '') === 'Private' ? 'priv' : 'gov';
    $place = implode(' &middot; ', array_map('h', place_parts($row, ['area', 'lga', 'state'])));

    $details = [
        'Status' => $row['status'] ?? null,
        'Type' => $row['type'] ?? null,
        'Area' => $row['area'] ?? null,
        'LGA' => $row['lga'] ?? null,
        'State' => $row['state'] ?? null,
        'Unit types' => $row['unit_types'] ?? null,
        'Scale' => $row['units_text'] ?? null,
        'Price' => $row['price_range'] ?? null,
        'Agency' => $row['agency_display_name'] ?? null,
    ];
    $detailsHtml = '';
    foreach ($details as $k => $v) {
        $detailsHtml .= '<div class="popup-row estate-page-row"><span class="k">' . h($k) . '</span><span>' . value_or_not_stated($v) . '</span></div>';
    }

    $verificationHtml = '';
    $photosHtml = '';
    if (estate_is_verified($row)) {
        $date = format_date_en_gb($row['verified_at'] ?? null) ?? format_date_en_gb($row['verification_recorded_at'] ?? null);
        $method = VERIFICATION_METHOD_LABEL[$row['verification_method'] ?? ''] ?? null;
        $verificationHtml = '<p class="popup-verified">&#10003; Verified &mdash; confirmed ' . ($date !== null ? h($date) : NOT_STATED) . '</p>'
            . '<div class="popup-row estate-page-row"><span class="k">Checked</span><span>' . value_or_not_stated($method) . '</span></div>';
        $photos = array_values(array_filter([
            stated($row['verified_photo1_path'] ?? null),
            stated($row['verified_photo2_path'] ?? null),
            stated($row['verified_photo3_path'] ?? null),
        ], fn ($p) => $p !== null && str_starts_with($p, '/uploads/')));
        if ($photos) {
            $photosHtml = '<div class="popup-verified-photos">';
            foreach ($photos as $p) {
                $photosHtml .= '<a href="' . h($p) . '" target="_blank" rel="noopener"><img src="' . h($p) . '" alt="Verified photo of ' . h($row['name']) . '" loading="lazy"></a>';
            }
            $photosHtml .= '</div>';
        }
    }

    $sourceHtml = '<div class="popup-row estate-page-row"><span class="k">Source</span><span>' . value_or_not_stated(source_row_text($row['source_note'] ?? null)) . '</span></div>';
    $mapLink = '/estates#estate=' . rawurlencode($id);

    $ld = [
        '@context' => 'https://schema.org',
        '@type' => 'Place',
        'name' => $row['name'],
        'url' => $canonical,
        'address' => array_filter([
            '@type' => 'PostalAddress',
            'addressLocality' => stated($row['area'] ?? null),
            'addressRegion' => stated($row['state'] ?? null),
            'addressCountry' => 'NG',
        ]),
    ];
    $ldJson = json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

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

<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 32 32\'%3E%3Ccircle cx=\'16\' cy=\'16\' r=\'16\' fill=\'%23073d27\'/%3E%3Ccircle cx=\'16\' cy=\'14\' r=\'6\' fill=\'none\' stroke=\'%23a97a26\' stroke-width=\'2.4\'/%3E%3Cpath d=\'M16 20 L16 25\' stroke=\'%23a97a26\' stroke-width=\'2.4\' stroke-linecap=\'round\'/%3E%3C/svg%3E">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,500;8..60,600;8..60,700&family=Inter:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">

<link rel="stylesheet" href="/styles.css?v=20260716">
' . site_chrome_head_html() . '<style>
  /* Estate page only: the popup rows, given room on a full page. */
  .estate-page-card { background: var(--surface); border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 10px; padding: 20px; }
  .estate-page-card .popup-name { font-size: 22px; }
  .estate-page-row { font-size: 14px; }
  .estate-page-row .k { width: 96px; }
  .estate-page-card .popup-verified, .estate-page-card .popup-note { font-size: 12.5px; }
  .estate-page-card .popup-verified-photos img { width: 120px; height: 92px; }
</style>
<script type="application/ld+json">' . $ldJson . '</script>
</head>
<body class="ab-body">

' . site_header_html('estates') . '
<header class="site-header">
  <div class="header-inner">
    <div class="header-text">
      <p class="eyebrow">Housedata.ng &middot; Estates</p>
      <h1>' . h($row['name']) . '</h1>
      <p class="strap">' . $place . '</p>
    </div>
  </div>
</header>

<main class="ab-main">
  <section class="ab-section estate-page-card">
    <span class="popup-status status-' . h($statusCls) . '">' . h($row['status']) . '</span>
    <span class="popup-type popup-type-' . $typeCls . '">' . h($row['type']) . '</span>
    <p class="popup-name">' . h($row['name']) . '</p>
    <p class="popup-area">' . $place . '</p>
    ' . $detailsHtml . '
    <div class="popup-enquire">
      <div class="popup-enquire-label">Enquire</div>
      ' . estate_contact_html(estate_enquiry_contact($row)) . '
    </div>
    <div class="popup-enquire">
      <div class="popup-enquire-label">Source and checks</div>
      ' . $sourceHtml . '
      ' . $verificationHtml . '
      ' . $photosHtml . '
    </div>
  </section>

  <p class="ab-back"><a href="' . h($mapLink) . '">&larr; See this estate on the Housedata.ng map</a></p>
</main>

' . site_footer_html() . '
</body>
</html>
';
}

/**
 * Sitemap: the three existing static URLs (same lastmod/changefreq/
 * priority as the old static sitemap.xml) plus one entry per ACTIVE
 * estate. $estates rows need id and updated_at.
 *
 * Phase 2: once there is at least one auction lot, /auctions, its past
 * tab and one /auction/{slug} entry per lot follow the estates (past lots
 * included: they stay online permanently). $auctionLots rows need slug
 * and updated_at.
 */
function sitemap_xml(array $estates, array $auctionLots = []): string {
    $static = [
        ['/', '2026-07-05', 'weekly', '1.0'],
        ['/access-bank.html', '2026-07-03', 'monthly', '0.6'],
        ['/submit.html', '2026-07-05', 'monthly', '0.5'],
    ];
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $entry = function (string $loc, ?string $lastmod, string $freq, string $priority): string {
        return "  <url>\n    <loc>" . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>\n"
            . ($lastmod ? "    <lastmod>$lastmod</lastmod>\n" : '')
            . "    <changefreq>$freq</changefreq>\n    <priority>$priority</priority>\n  </url>\n";
    };
    foreach ($static as [$path, $lastmod, $freq, $priority]) {
        $xml .= $entry(SITE_ORIGIN . $path, $lastmod, $freq, $priority);
    }
    foreach ($estates as $e) {
        if (!estate_id_is_valid($e['id'] ?? null)) continue;
        $lastmod = null;
        if (!empty($e['updated_at'])) {
            try { $lastmod = (new DateTimeImmutable($e['updated_at']))->format('Y-m-d'); } catch (Exception $ex) {}
        }
        $xml .= $entry(estate_page_url($e['id']), $lastmod, 'monthly', '0.7');
    }
    $lots = array_values(array_filter($auctionLots, fn ($l) => is_string($l['slug'] ?? null) && preg_match('/^[a-z0-9-]{1,120}$/', $l['slug'])));
    if ($lots) {
        $xml .= $entry(SITE_ORIGIN . '/auctions', null, 'daily', '0.8');
        $xml .= $entry(SITE_ORIGIN . '/auctions?tab=past', null, 'weekly', '0.6');
        foreach ($lots as $l) {
            $lastmod = null;
            if (!empty($l['updated_at'])) {
                try { $lastmod = (new DateTimeImmutable($l['updated_at']))->format('Y-m-d'); } catch (Exception $ex) {}
            }
            $xml .= $entry(SITE_ORIGIN . '/auction/' . $l['slug'], $lastmod, 'weekly', '0.7');
        }
    }
    return $xml . "</urlset>\n";
}
