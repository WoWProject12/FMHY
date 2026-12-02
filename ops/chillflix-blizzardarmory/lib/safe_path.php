<?php
declare(strict_types=1);

/**
 * Resolve a request URI to a file under $root, or null if unsafe / missing.
 * Rejects ".." segments and any path that escapes the document root.
 */
function ba_safe_public_file(string $root, string $uri): ?string
{
    $uri = rawurldecode($uri);
    if ($uri === '' || $uri[0] !== '/') {
        return null;
    }
    if (str_contains($uri, "\0") || preg_match('#(^|/)\.\.(/|$)#', $uri)) {
        return null;
    }

    $rootReal = realpath($root);
    if ($rootReal === false || !is_dir($rootReal)) {
        return null;
    }

    // Build candidate without relying on the file existing yet for join safety
    $relative = str_replace('\\', '/', $uri);
    $relative = ltrim($relative, '/');
    if ($relative === '') {
        return null;
    }

    $candidate = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $real = realpath($candidate);
    if ($real === false || !is_file($real)) {
        return null;
    }

    $prefix = $rootReal . DIRECTORY_SEPARATOR;
    if (!str_starts_with($real, $prefix) && $real !== $rootReal) {
        return null;
    }

    return $real;
}
