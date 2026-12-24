<?php
/**
 * Admin page: enter auction events and their lots by hand (rebuild Phase 2).
 *
 * Gated on the server, not only in the browser: a signed-out visitor or a
 * non-admin gets 403 and never receives the form. All reads and writes go
 * through api/admin/auctions.php, which checks the admin session, CSRF
 * token and rate limit again on every request.
 */
$root = dirname(__DIR__);

function gate(int $code, string $message): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Auctions — Housedata.ng</title><meta name="robots" content="noindex, nofollow"><link rel="stylesheet" href="../styles.css?v=20260716">'
        . '<style>.v-gate{max-width:480px;margin:60px auto;text-align:center;}</style></head><body>'
        . '<section class="v-gate"><p>' . htmlspecialchars($message) . '</p>'
        . '<p><a href="/estates?signin=1">Sign in on the main site &rarr;</a>, then reload this page.</p></section></body></html>';
    exit;
}

if (!is_file($root . '/api/config.php')) gate(503, 'This page is not available right now.');
try {
    require_once $root . '/api/_db.php';
    require_once $root . '/api/_lib.php';
    $user = require_user();
} catch (Throwable $e) {
    error_log('[dashboard/auctions] session check failed: ' . get_class($e));
    gate(503, 'This page is not available right now.');
}
if (!$user || !$user['is_admin']) gate(403, 'Admin sign-in required to use this page.');

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
?><!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Auctions — Housedata.ng</title>
<meta name="robots" content="noindex, nofollow">
<link rel="stylesheet" href="../styles.css?v=20260716">
<style>
  .dash-main { max-width: 1040px; margin: 0 auto; padding: 28px 24px 60px; }
  .dash-section { margin-bottom: 36px; }
  .dash-h2 { font-family: var(--font-display); font-weight: 600; font-size: 18px; color: var(--green-deep); margin: 0 0 14px; }
  .dash-empty { color: var(--ink-faint); font-size: 13px; font-style: italic; }
  .dash-note { font-size: 11px; color: var(--ink-faint); border-top: 1px dashed var(--line-strong); padding-top: 12px; margin-top: 40px; }
  .v-card { border: 1px solid var(--line); border-radius: 10px; padding: 14px 16px; margin-bottom: 14px; }
  .v-card-name { font-weight: 700; }
  .v-card-row { font-size: 12.5px; color: var(--ink-soft); margin-bottom: 3px; }
  .v-card-row .k { color: var(--ink-faint); }
  .v-btn { font-family: var(--font-body); font-size: 12.5px; font-weight: 600; border-radius: 999px; padding: 6px 14px; cursor: pointer; border: 1px solid var(--line-strong); background: var(--surface); }
  .v-btn-approve { color: var(--green); border-color: var(--green); }
  .v-btn-reject { color: #a3332b; border-color: #a3332b; }
  .a-form fieldset { border: 1px solid var(--line); border-radius: 10px; padding: 12px 14px; margin: 0 0 14px; }
  .a-form legend { font-weight: 700; font-size: 13px; padding: 0 6px; }
  .a-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px 14px; }
  .a-form label { display: block; font-size: 12px; color: var(--ink-soft); }
  .a-form input, .a-form select, .a-form textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 6px 8px; border: 1px solid var(--line-strong); border-radius: 6px; margin-top: 3px; }
  .a-form textarea { min-height: 70px; }
  .a-wide { grid-column: 1 / -1; }
  .a-flag { background: #fbf3e2; border: 1px solid #ecd9ad; border-radius: 8px; padding: 6px 10px; font-size: 12.5px; margin: 6px 0; }
  .a-error { color: #a3332b; font-size: 13px; font-weight: 600; }
  .a-lots { width: 100%; border-collapse: collapse; font-size: 12.5px; margin-top: 8px; }
  .a-lots th, .a-lots td { border-top: 1px solid var(--line); padding: 5px 6px; text-align: left; vertical-align: top; }
  .a-hp { position: absolute; left: -10000px; }
</style>
</head>
<body>

<header class="site-header">
  <div class="header-inner">
    <div class="header-text">
      <p class="eyebrow">Housedata.ng &middot; Internal</p>
      <h1>Auctions</h1>
      <p class="strap">Enter auction notices by hand: one event per notice, one lot per property. Every event needs its source link.</p>
    </div>
  </div>
</header>

<main class="dash-main">
  <section class="dash-section">
    <h2 class="dash-h2" id="a-form-title">New auction event</h2>
    <form class="a-form" id="a-form" novalidate>
      <input type="hidden" name="eventId" value="">
      <fieldset>
        <legend>Event (from the notice)</legend>
        <div class="a-grid">
          <label class="a-wide">Title *<input name="title" required maxlength="300"></label>
          <label>Seller body *<input name="sellerBody" required maxlength="300" placeholder="Asset Management Corporation of Nigeria (AMCON)"></label>
          <label>Seller body kind *<select name="sellerBodyKind" required>
            <option value="">Choose…</option><option value="amcon">AMCON</option><option value="ndic">NDIC</option><option value="bank">Bank</option>
            <option value="court">Court</option><option value="auctioneer">Auctioneer</option><option value="other">Other</option></select></label>
          <label>Auctioneer<input name="auctioneer" maxlength="300"></label>
          <label>Bid deadline (Lagos time)<input type="datetime-local" name="bidDeadline"></label>
          <label>Deposit (% of bid)<input name="depositPercent" inputmode="decimal" placeholder="10"></label>
          <label>Deposit (fixed amount, ₦)<input name="depositAmountNaira" inputmode="decimal"></label>
          <label>Bid method<select name="bidMethod"><option value="">Not stated</option><option value="sealed_paper">Sealed paper bids</option>
            <option value="in_person">In person</option><option value="online_by_auctioneer">Online, through the auctioneer</option><option value="other">Other</option></select></label>
          <label class="a-wide">Source link * (the notice you used)<input name="sourceUrl" type="url" required placeholder="https://…"></label>
          <label>Original notice<select name="originalStatus"><option value="not_checked">Not checked</option>
            <option value="original_found">Original found (link above is the seller's own copy)</option>
            <option value="original_not_found">Original not found (link above is a notice site)</option></select></label>
          <label class="a-wide">How to bid (public)<textarea name="howToBid" maxlength="5000"></textarea></label>
          <label class="a-wide">Contacts from the notice — admin only, never shown publicly. One per line: Section | Name | phones | emails
            <textarea name="contactsText" maxlength="10000" placeholder="Lot table | Example Agents | 0803 000 0000, 0704 000 0000 | agent@example.com"></textarea></label>
          <label class="a-wide">Borrowers' or occupants' names in the notice — one per line; removed from public pages
            <textarea name="privateTerms" maxlength="5000"></textarea></label>
          <label class="a-wide">Admin notes (not public)<textarea name="adminNotes" maxlength="5000"></textarea></label>
          <label class="a-hp" aria-hidden="true">Leave empty<input name="company" tabindex="-1" autocomplete="off"></label>
        </div>
      </fieldset>
      <div id="a-lot-fields"></div>
      <p><button type="button" class="v-btn" id="a-add-lot-row">+ Add a lot</button></p>
      <p class="a-error" id="a-form-error" hidden></p>
      <p><button type="submit" class="v-btn v-btn-approve" id="a-save">Save event</button>
         <button type="button" class="v-btn" id="a-cancel" hidden>Cancel editing</button></p>
    </form>
  </section>

  <section class="dash-section">
    <h2 class="dash-h2">Events</h2>
    <div id="a-events"><p class="dash-empty">Loading…</p></div>
  </section>

  <p class="dash-note">Admin-gated on the server via the same session as the main site; every change is checked again by api/admin/auctions.php (admin session, CSRF token, rate limit). Guide prices stay empty unless the notice gives one. Lots close on their own at the deadline (Lagos time).</p>
</main>

<script src="auctions.js?v=20261224"></script>
</body>
</html>
