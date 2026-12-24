<?php
/**
 * Server-rendered auction list (rebuild Phase 2).
 *
 * Reached through .htaccess (and scripts/dev-router.php locally):
 *
 *   /auctions            → upcoming lots, soonest closing first
 *   /auctions?tab=past   → past lots, most recently closed first
 *   &state=Lagos         → either tab, only lots in that state (plain GET form)
 *
 * Whether a lot is upcoming or past is worked out on every request from
 * its event's bid deadline in Lagos time (see api/_auctions.php), so lots
 * move to "Past" on their own the moment bidding closes.
 */
require_once __DIR__ . '/api/_auctions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$tab = ($_GET['tab'] ?? '') === 'past' ? 'past' : 'upcoming';
// ?state=Lagos: only lots in that state. An unknown state shows every lot in the tab.
$state = isset($_GET['state']) && is_string($_GET['state']) ? substr(trim($_GET['state']), 0, 40) : '';

try {
    if (!is_file(__DIR__ . '/api/config.php')) throw new RuntimeException('api/config.php missing');
    require_once __DIR__ . '/api/_db.php';
    $lots = auction_lots_fetch_all(db());
} catch (Throwable $e) {
    error_log('[auctions.php] lot query failed: ' . get_class($e));
    send_page_unavailable();
}

header('Content-Type: text/html; charset=UTF-8');
// Short cache: a lot can move from Upcoming to Past at its deadline.
header('Cache-Control: public, max-age=60');
echo auctions_list_html($lots, $tab, new DateTimeImmutable('now'), $state);
