<?php

/**
 * Template front controller untuk public_html/index.php (Hostinger Premium).
 *
 * SALIN berkas ini ke public_html/index.php. JANGAN ubah public/index.php milik repo.
 * Asumsi struktur di home directory:
 *
 *   ~/laravel_app/          <- aplikasi Laravel lengkap (.env, vendor, storage, ...)
 *   ~/public_html/          <- document root; isi dari public/ + build + .htaccess + storage symlink
 *
 * usePublicPath(__DIR__) membuat public_path()/Vite manifest menunjuk ke public_html,
 * sehingga build diletakkan di public_html/build (bukan laravel_app/public/build).
 */

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Maintenance file ditulis di storage/framework milik laravel_app.
$maintenance = dirname(__DIR__).'/laravel_app/storage/framework/maintenance.php';
if (file_exists($maintenance)) {
    require $maintenance;
}

require dirname(__DIR__).'/laravel_app/vendor/autoload.php';

/** @var Application $app */
$app = require_once dirname(__DIR__).'/laravel_app/bootstrap/app.php';

// PENTING: arahkan path publik ke document root Hostinger.
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
