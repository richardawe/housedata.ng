<?php
/**
 * Local preview only: a router for PHP's built-in web server that copies
 * the rewrite rules in .htaccess (which the built-in server ignores).
 *
 *   php -S 127.0.0.1:8000 scripts/dev-router.php
 *
 * then open http://127.0.0.1:8000/estate/<id>, /auctions or
 * /auction/<slug>. Needs an api/config.php
 * pointing at a LOCAL database. Refuses to run under any other server.
 * Keep in step with the "Pages" block in .htaccess.
 */
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }

$root = rtrim($_SERVER['DOCUMENT_ROOT'], '/');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
$query = [];
parse_str(parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '', $query);

// .htaccess: RewriteCond %{QUERY_STRING} (^|&)estate=([^&]*)  +  RewriteRule ^(index\.html)?$
if (($path === '/' || $path === '/index.html') && array_key_exists('estate', $query)) {
    $_GET = ['legacy' => '1', 'id' => is_string($query['estate']) ? $query['estate'] : ''];
    require $root . '/estate.php';
    return true;
}

// .htaccess: RewriteRule ^index\.html$ / [R=301,L]
if ($path === '/index.html') {
    $qs = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
    http_response_code(301);
    header('Location: /' . ($qs !== null && $qs !== '' ? '?' . $qs : ''));
    return true;
}

// .htaccess: RewriteRule ^estates/$ /estates [R=301,L]
if ($path === '/estates/') {
    $qs = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
    http_response_code(301);
    header('Location: /estates' . ($qs !== null && $qs !== '' ? '?' . $qs : ''));
    return true;
}

// .htaccess: RewriteRule ^estates$ estates.html (the estate map, formerly the homepage)
if ($path === '/estates') {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($root . '/estates.html');
    return true;
}

// .htaccess: DirectoryIndex index.php index.html (the homepage, redesign R2)
if ($path === '/') {
    $_GET = $query;
    require $root . '/index.php';
    return true;
}

// .htaccess: RewriteRule ^estate/([A-Za-z0-9_-]{1,80})/?$ estate.php?id=$1
if (preg_match('#^/estate/([A-Za-z0-9_-]{1,80})/?$#', $path, $m)) {
    $_GET = ['id' => $m[1]];
    require $root . '/estate.php';
    return true;
}

// .htaccess: RewriteRule ^sitemap\.xml$ sitemap.php
if ($path === '/sitemap.xml') {
    require $root . '/sitemap.php';
    return true;
}

// .htaccess: RewriteRule ^auctions/?$ auctions.php [L,QSA]
if (preg_match('#^/auctions/?$#', $path)) {
    $_GET = $query;
    require $root . '/auctions.php';
    return true;
}

// .htaccess: RewriteRule ^auction/([a-z0-9-]{1,120})/?$ auction.php?slug=$1
if (preg_match('#^/auction/([a-z0-9-]{1,120})/?$#', $path, $m)) {
    $_GET = ['slug' => $m[1]];
    require $root . '/auction.php';
    return true;
}

// .htaccess: ErrorDocument 404 /404.html
if ($path !== '/' && !file_exists($root . $path)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    readfile($root . '/404.html');
    return true;
}

return false;
