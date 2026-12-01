<?php
declare(strict_types=1);

/**
 * Prefer running with public as docroot:
 *   php -S 127.0.0.1:3847 -t public public/router.php
 *
 * This root router still works if you forget -t (serves public assets itself).
 */
require __DIR__ . '/lib/safe_path.php';

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$publicRoot = __DIR__ . '/public';

if ($uri !== '/') {
    $file = ba_safe_public_file($publicRoot, $uri);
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
require $publicRoot . '/index.php';
