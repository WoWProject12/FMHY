<?php
declare(strict_types=1);

/**
 * Packaged app downloads + simple download counters.
 */
final class AppDownloads
{
    /** @return array<string, array{file:string,name:string}> */
    public static function packages(): array
    {
        return [
            'android' => [
                'file' => 'HiddenArmory-Android.apk',
                'name' => 'Android',
            ],
            'windows' => [
                'file' => 'HiddenArmory-Windows.zip',
                'name' => 'Windows',
            ],
            'macos' => [
                'file' => 'HiddenArmory-macOS.zip',
                'name' => 'macOS',
            ],
            'linux' => [
                'file' => 'HiddenArmory-Linux.AppImage',
                'name' => 'Linux',
            ],
        ];
    }

    public static function resolve(string $keyOrFile): ?array
    {
        $keyOrFile = trim($keyOrFile);
        if ($keyOrFile === '') {
            return null;
        }
        $packages = self::packages();
        $lower = strtolower($keyOrFile);
        if (isset($packages[$lower])) {
            return ['key' => $lower] + $packages[$lower];
        }
        foreach ($packages as $key => $meta) {
            if (strcasecmp($meta['file'], $keyOrFile) === 0) {
                return ['key' => $key] + $meta;
            }
        }
        return null;
    }

    public static function absolutePath(string $file): string
    {
        return dirname(__DIR__) . '/public/assets/downloads/' . ltrim($file, '/');
    }

    public static function fileBytes(string $file): int
    {
        $path = self::absolutePath($file);
        if (!is_file($path)) {
            return 0;
        }
        $size = filesize($path);
        return $size === false ? 0 : (int) $size;
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        if ($bytes < 1024 * 1024) {
            return number_format(max(1, (int) round($bytes / 1024))) . ' KB';
        }
        $mb = $bytes / (1024 * 1024);
        return ($mb >= 10 ? number_format($mb, 0) : number_format($mb, 1)) . ' MB';
    }

    /** Guess the visitor's preferred download key from User-Agent. */
    public static function preferredKey(?string $ua = null): string
    {
        $ua = strtolower($ua ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return 'android';
        }
        if (str_contains($ua, 'android')) {
            return 'android';
        }
        if (str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ipod')) {
            return 'ios';
        }
        if (str_contains($ua, 'mac os') || str_contains($ua, 'macintosh')) {
            return 'macos';
        }
        if (str_contains($ua, 'windows')) {
            return 'windows';
        }
        if (str_contains($ua, 'linux')) {
            return 'linux';
        }
        return 'android';
    }

    public static function isInstalledClient(?string $ua = null): bool
    {
        $ua = $ua ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        return (bool) preg_match('/HiddenArmory(?:Android|Desktop)\//i', $ua);
    }

    /** @return array<string,int> */
    public static function counts(): array
    {
        $path = self::countsFile();
        if (!is_file($path)) {
            return self::emptyCounts();
        }
        $raw = @file_get_contents($path);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($json)) {
            return self::emptyCounts();
        }
        $out = self::emptyCounts();
        foreach ($out as $key => $_) {
            $out[$key] = max(0, (int) ($json[$key] ?? 0));
        }
        return $out;
    }

    public static function bump(string $key): int
    {
        $packages = self::packages();
        if (!isset($packages[$key])) {
            return 0;
        }
        $dir = dirname(self::countsFile());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = self::countsFile();
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            return (int) (self::counts()[$key] ?? 0);
        }
        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $counts = self::emptyCounts();
            if (is_array($json)) {
                foreach ($counts as $k => $_) {
                    $counts[$k] = max(0, (int) ($json[$k] ?? 0));
                }
            }
            $counts[$key] = (int) ($counts[$key] ?? 0) + 1;
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, json_encode($counts, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
            fflush($fh);
            return $counts[$key];
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public static function serve(string $keyOrFile): void
    {
        $pkg = self::resolve($keyOrFile);
        if ($pkg === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Unknown package';
            return;
        }
        $path = self::absolutePath($pkg['file']);
        if (!is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Package missing';
            return;
        }

        self::bump($pkg['key']);

        $size = filesize($path);
        $mime = match (true) {
            str_ends_with($pkg['file'], '.apk') => 'application/vnd.android.package-archive',
            str_ends_with($pkg['file'], '.zip') => 'application/zip',
            str_ends_with($pkg['file'], '.AppImage') => 'application/octet-stream',
            default => 'application/octet-stream',
        };

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) $size);
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $pkg['file']) . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');

        $fp = fopen($path, 'rb');
        if ($fp === false) {
            http_response_code(500);
            echo 'Read failed';
            return;
        }
        fpassthru($fp);
        fclose($fp);
    }

    /** @return array<string,int> */
    private static function emptyCounts(): array
    {
        $out = [];
        foreach (array_keys(self::packages()) as $key) {
            $out[$key] = 0;
        }
        return $out;
    }

    private static function countsFile(): string
    {
        $base = rtrim((string) (ba_config()['cache_dir'] ?? ''), '/');
        if ($base === '') {
            $base = dirname(__DIR__) . '/var/cache';
        }
        return $base . '/downloads/counts.json';
    }
}
