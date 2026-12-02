<?php
declare(strict_types=1);

/**
 * Resolve Classic / Forever item icon names via Wowhead tooltip API,
 * cache on disk, and expose zamimg CDN URLs.
 */
final class IconService
{
    private string $cacheDir;
    private int $ttl;

    public function __construct(?string $cacheDir = null, int $ttl = 86400 * 14)
    {
        $this->cacheDir = $cacheDir ?? (dirname(__DIR__) . '/var/cache/icons');
        $this->ttl = $ttl;
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    public function iconUrl(int $itemId, ?string $knownIcon = null): ?string
    {
        $icon = $knownIcon !== null && $knownIcon !== ''
            ? $this->sanitizeIcon($knownIcon)
            : $this->resolveIconName($itemId);
        if ($icon === null || $icon === '') {
            return null;
        }
        return 'https://wow.zamimg.com/images/wow/icons/large/' . $icon . '.jpg';
    }

    /** @param list<array<string,mixed>> $items */
    public function enrichItems(array $items): array
    {
        foreach ($items as &$item) {
            $id = (int) ($item['id'] ?? 0);
            $existingUrl = isset($item['icon_url']) ? (string) $item['icon_url'] : '';
            // Keep Blizzard Forever CDN icons (sharp at 56×56) when already present.
            if ($existingUrl !== '' && str_starts_with($existingUrl, 'http')) {
                continue;
            }
            $known = isset($item['icon']) ? (string) $item['icon'] : null;
            if ($known !== null && str_starts_with($known, 'http')) {
                $item['icon_url'] = $known;
                continue;
            }
            if ($id <= 0) {
                $item['icon_url'] = null;
                continue;
            }
            $name = ($known !== null && $known !== '')
                ? $this->sanitizeIcon($known)
                : $this->resolveIconName($id);
            $url = ($name !== null && $name !== '')
                ? ('https://wow.zamimg.com/images/wow/icons/large/' . $name . '.jpg')
                : null;
            $item['icon_url'] = $url;
            if ($url && ($known === null || $known === '')) {
                $item['icon'] = $name;
            }
        }
        unset($item);
        return $items;
    }

    public function resolveIconName(int $itemId): ?string
    {
        if ($itemId <= 0) {
            return null;
        }
        $file = $this->cacheDir . '/' . $itemId . '.json';
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($data) && !empty($data['icon']) && (int) ($data['expires'] ?? 0) > time()) {
                return $this->sanitizeIcon((string) $data['icon']);
            }
        }

        // dataEnv=4 → Classic Era / SoD-style classic tooltip set (works for Forever gear)
        $url = 'https://nether.wowhead.com/tooltip/item/' . $itemId . '?dataEnv=4&locale=0';
        $body = $this->httpGet($url);
        $icon = null;
        if ($body !== null) {
            $json = json_decode($body, true);
            if (is_array($json) && !empty($json['icon'])) {
                $icon = $this->sanitizeIcon((string) $json['icon']);
            }
        }

        @file_put_contents($file, json_encode([
            'icon' => $icon,
            'expires' => time() + $this->ttl,
        ]));

        return $icon;
    }

    private function sanitizeIcon(string $icon): string
    {
        $icon = strtolower(trim($icon));
        $icon = preg_replace('/[^a-z0-9_]/', '', $icon) ?? '';
        return $icon;
    }

    private function httpGet(string $url): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'User-Agent: ForeverArmory/1.0',
                ],
            ]);
            $out = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($out === false || $code < 200 || $code >= 300) {
                return null;
            }
            return (string) $out;
        }
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 8,
                'header' => "Accept: application/json\r\nUser-Agent: ForeverArmory/1.0\r\n",
            ],
        ]);
        $out = @file_get_contents($url, false, $ctx);
        return $out === false ? null : $out;
    }
}
