<?php
/**
 * Redesign R2: the homepage at / (Main mockup).
 *
 * The estate map that used to be the homepage now lives at /estates
 * (estates.html). This file is picked up for / by Apache's DirectoryIndex
 * (set in .htaccess) and by PHP's built-in server, which serves index.php
 * for a directory before index.html.
 *
 *   /?estate=<id>   never reaches here: .htaccess and the routers send it
 *                   to estate.php?legacy=1 (301 to /estate/<id>), but it is
 *                   handled here too in case a router misses it.
 *   /?signin=1      302 to /estates?signin=1, where the map page opens its
 *                   existing sign-in dialog.
 *   /?login=error   302 to /estates?login=error (R5): a failed or expired
 *                   sign-in link (old links and cached confirm pages still
 *                   send visitors here) opens that dialog with a note.
 *
 * Estate counts and upcoming auction lots come from the database. If it is
 * unreachable the page still renders, saying those parts could not be
 * loaded, instead of failing or showing made-up numbers.
 */
require_once __DIR__ . '/api/_home.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

if (array_key_exists('estate', $_GET)) {
    $_GET = ['legacy' => '1', 'id' => is_string($_GET['estate']) ? $_GET['estate'] : ''];
    require __DIR__ . '/estate.php';
    exit;
}

if (($_GET['signin'] ?? '') === '1') {
    http_response_code(302);
    header('Location: /estates?signin=1');
    header('Cache-Control: no-store');
    exit;
}

if (($_GET['login'] ?? '') === 'error') {
    http_response_code(302);
    header('Location: /estates?login=error');
    header('Cache-Control: no-store');
    exit;
}

$stats = null;
$lots = null;
if (is_file(__DIR__ . '/api/config.php')) {
    try {
        require_once __DIR__ . '/api/_db.php';
        $pdo = db();
        try {
            $stats = home_estate_stats(home_estate_rows($pdo));
        } catch (Throwable $e) {
            error_log('[index.php] estate count query failed: ' . get_class($e));
        }
        try {
            $lots = home_upcoming_lots(auction_lots_fetch_all($pdo), new DateTimeImmutable('now'));
        } catch (Throwable $e) {
            error_log('[index.php] auction lot query failed: ' . get_class($e));
        }
    } catch (Throwable $e) {
        error_log('[index.php] database unavailable: ' . get_class($e));
    }
}

header('Content-Type: text/html; charset=UTF-8');
// Short cache: a lot can drop off "closing next" at its deadline.
header('Cache-Control: public, max-age=60');
echo home_page_html($stats, $lots);
