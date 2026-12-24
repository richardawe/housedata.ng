<?php
/**
 * Dynamic sitemap (rebuild Phase 1), served at /sitemap.xml through
 * .htaccess (and scripts/dev-router.php locally). Lists the three
 * existing static pages plus one /estate/{id} entry per ACTIVE estate.
 *
 * If the database is unreachable it answers 503 rather than a short
 * sitemap, so search engines retry instead of dropping estate pages.
 */
require_once __DIR__ . '/api/_pages.php';

try {
    if (!is_file(__DIR__ . '/api/config.php')) throw new RuntimeException('api/config.php missing');
    require_once __DIR__ . '/api/_db.php';
    $estates = db()->query('SELECT id, updated_at FROM estates WHERE is_active = true ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[sitemap.php] estate query failed: ' . get_class($e));
    http_response_code(503);
    header('Retry-After: 300');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo "Sitemap temporarily unavailable.\n";
    exit;
}

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
echo sitemap_xml($estates);
