<?php
/**
 * Server-rendered auction lot page (rebuild Phase 2).
 *
 *   /auction/{slug}   → auction.php?slug={slug}
 *                       200 with the lot page, or the site's 404 page for
 *                       an unknown or malformed slug.
 *
 * Shows the seller, deadline (Lagos time), deposit, how to bid, a link to
 * the source notice and the result. A lot whose deadline has passed shows
 * as closed without anyone editing it; with no recorded result it says
 * "Result not published".
 */
require_once __DIR__ . '/api/_auctions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$slug = isset($_GET['slug']) && is_string($_GET['slug']) ? $_GET['slug'] : '';
if (!auction_slug_is_valid($slug)) send_page_not_found(__DIR__);

try {
    if (!is_file(__DIR__ . '/api/config.php')) throw new RuntimeException('api/config.php missing');
    require_once __DIR__ . '/api/_db.php';
    $lot = auction_lot_fetch(db(), $slug);
    $siblings = $lot ? auction_event_lots_fetch(db(), (int) $lot['event_id']) : [];
} catch (Throwable $e) {
    error_log('[auction.php] lot query failed: ' . get_class($e));
    send_page_unavailable();
}
if ($lot === null) send_page_not_found(__DIR__);

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: public, max-age=60');
echo auction_lot_html($lot, $siblings, new DateTimeImmutable('now'));
