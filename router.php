<?php
// Router for PHP built-in server (emulates the site's .htaccess rewrites).
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$root = __DIR__ . '/public_html';

// Existing static files and PHP scripts: let the built-in server handle them.
if ($uri !== '/' && is_file($root . $uri)) {
    return false;
}

// /downloads and /releases (pretty aliases)
if (preg_match('#^/downloads/?$#', $uri)) {
    require $root . '/downloads.php';
    return true;
}
if (preg_match('#^/releases/?$#', $uri)) {
    require $root . '/releases.php';
    return true;
}

// /song/<slug> -> song.php?id=<slug>
if (preg_match('#^/song/([^/]+)/?$#', $uri, $m)) {
    $_GET['id'] = rawurldecode($m[1]);
    require $root . '/song.php';
    return true;
}

// /sitemap.xml -> sitemap.php
if ($uri === '/sitemap.xml') {
    require $root . '/sitemap.php';
    return true;
}

// Directory index (e.g. /downloads/)
if (is_dir($root . $uri)) {
    $index = rtrim($root . $uri, '/') . '/index.php';
    if (is_file($index)) {
        require $index;
        return true;
    }
}

require $root . '/index.php';
return true;
