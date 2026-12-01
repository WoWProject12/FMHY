<?php
declare(strict_types=1);

/**
 * Built-in server router (document root = public/):
 *   php -S 127.0.0.1:3847 -t public public/router.php
 *
 * Never returns false for URI-mapped files — serves only after realpath
 * confinement so the built-in server cannot re-resolve a traversal path.
 */
require dirname(__DIR__) . '/lib/safe_path.php';

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($uri !== '/') {
    $file = ba_safe_public_file(__DIR__, $uri);
    if ($file !== null) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'map' => 'application/json',
        ];
        if (isset($types[$ext])) {
            header('Content-Type: ' . $types[$ext]);
        }
        readfile($file);
        return true;
    }
}
require __DIR__ . '/index.php';
