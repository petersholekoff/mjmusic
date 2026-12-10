<?php
/**
 * M&J Music admin backend entry point.
 * All authentication, CSRF, rate limiting and views live in lib/admin.php.
 */
declare(strict_types=1);
require_once '/home/mjmusic/lib/admin.php';

mj_admin_require_network();
mj_admin_start_session();
mj_admin_dispatch();

if (!mj_admin_enforce_session()) {
    $view = preg_replace('/[^a-z]/', '', (string)($_GET['view'] ?? 'login'));
    if ($view === 'forgot') { mj_admin_view_forgot(); exit; }
    if ($view === 'reset')  { mj_admin_view_reset(); exit; }
    mj_admin_view_login();
    exit;
}

$view = preg_replace('/[^a-z]/', '', (string)($_GET['view'] ?? 'dashboard'));
if (!array_key_exists($view, mj_admin_nav())) $view = 'dashboard';

mj_admin_render($view);
