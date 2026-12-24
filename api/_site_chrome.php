<?php
/**
 * Redesign R1: the shared top navigation bar and footer.
 *
 * The PHP pages (estate, auctions, auction lot) print these directly. The
 * static pages (index.html, 404.html, submit.html, verify-estate.html,
 * access-bank.html) carry the same markup pasted in by hand, because they
 * cannot include PHP; tests/site_chrome_test.php checks every copy matches
 * site_header_html() / site_footer_html() exactly, apart from which nav
 * link carries aria-current.
 *
 * Every link is root-relative so the markup works at any depth (/estate/x,
 * /auction/x, and 404.html, which is served for any missing address).
 */

/** Cache-busting version for redesign.css. Keep in step with the static pages. */
const REDESIGN_CSS_VERSION = '20261224r1';

/** The <head> lines that load Onest and redesign.css. Goes after styles.css. */
function site_chrome_head_html(): string {
    return '<link href="https://fonts.googleapis.com/css2?family=Onest:wght@400;500;600;700;800&display=swap" rel="stylesheet">' . "\n"
        . '<link rel="stylesheet" href="/redesign.css?v=' . REDESIGN_CSS_VERSION . '">' . "\n";
}

/**
 * The top navigation bar. $current is the section to mark: 'map',
 * 'estates' or 'auctions' (anything else marks nothing). $isPage says the
 * current address IS that link's target (aria-current="page"), rather than
 * a page inside that section (aria-current="true").
 */
function site_header_html(string $current = '', bool $isPage = false): string {
    $mark = fn (string $key) => $key === $current ? ' aria-current="' . ($isPage ? 'page' : 'true') . '"' : '';
    return '<header class="hd-header">
  <div class="hd-header-inner">
    <a class="hd-brand" href="/"><svg width="30" height="30" viewBox="0 0 30 30" aria-hidden="true" focusable="false"><rect width="30" height="30" rx="7" fill="#0b5d3b"/><path d="M7 15.5 15 8l8 7.5V23H7z" fill="#ffffff"/><rect x="13" y="16" width="4" height="7" fill="#ffc83d"/></svg>housedata.ng</a>
    <nav class="hd-nav" aria-label="Main">
      <a href="/"' . $mark('map') . '>Map</a>
      <a href="/"' . $mark('estates') . '>Estates</a>
      <a href="/auctions"' . $mark('auctions') . '>Auctions</a>
    </nav>
    <a class="hd-signin" id="hd-signin" href="/?signin=1">Sign in</a>
  </div>
</header>
';
}

/** The footer. */
function site_footer_html(): string {
    return '<footer class="hd-footer">
  <div class="hd-footer-inner">
    <div class="hd-footer-about">
      <p class="hd-footer-name">housedata.ng</p>
      <p class="hd-footer-text">We publish listings and auction notices. We never hold deposits, bids or purchase money. Have a lawyer check the title before you pay anyone.</p>
    </div>
    <nav class="hd-footer-links" aria-label="Footer">
      <a href="/auctions">Auctions</a>
      <a href="/">Map</a>
      <a href="/submit.html">Submit an estate</a>
    </nav>
  </div>
</footer>
';
}
