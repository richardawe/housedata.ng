<?php
/**
 * Server-rendered estate page (rebuild Phase 1).
 *
 * Reached through .htaccess (and scripts/dev-router.php locally):
 *
 *   /estate/{id}       → estate.php?id={id}
 *                        200 with the page for an ACTIVE estate,
 *                        404 (the site's 404 page) for an unknown or
 *                        inactive id.
 *   /?estate={id}      → estate.php?legacy=1&id={id}
 *                        301 to /estate/{id} for an active estate. Any
 *                        other id gets the estate map exactly as before
 *                        (estates.html, which was the homepage until
 *                        redesign R2; the map opens with nothing
 *                        selected), so old links never break.
 */
require_once __DIR__ . '/api/_pages.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
$legacy = ($_GET['legacy'] ?? '') === '1';

function send_map_page(): void {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-cache');
    readfile(__DIR__ . '/estates.html');
    exit;
}

function send_not_found(): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    readfile(__DIR__ . '/404.html');
    exit;
}

/** Returns the active estate row, null if unknown/inactive, or false if the database is unreachable. */
function load_estate(string $id) {
    // A missing config.php would be a fatal error inside require, not an
    // exception; check first so old /?estate= links still reach the map.
    if (!is_file(__DIR__ . '/api/config.php')) return false;
    try {
        require_once __DIR__ . '/api/_db.php';
        return estate_page_fetch(db(), $id);
    } catch (Throwable $e) {
        error_log('[estate.php] estate lookup failed: ' . get_class($e));
        return false;
    }
}

if ($legacy) {
    if (!estate_id_is_valid($id)) send_map_page();
    $row = load_estate($id);
    if (!is_array($row)) send_map_page();
    http_response_code(301);
    header('Location: ' . estate_page_path($id));
    header('Cache-Control: public, max-age=3600');
    exit;
}

if (!estate_id_is_valid($id)) send_not_found();

$row = load_estate($id);
if ($row === false) {
    http_response_code(503);
    header('Retry-After: 300');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo "Housedata.ng is temporarily unavailable. Please try again in a few minutes.\n";
    exit;
}
if ($row === null) send_not_found();

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: public, max-age=300');
echo estate_page_html($row);
