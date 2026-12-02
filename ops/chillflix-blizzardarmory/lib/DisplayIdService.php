<?php
declare(strict_types=1);

/**
 * Resolve item display IDs for the Zam / wow-model-viewer paperdoll.
 * Forever / Classic → Wowhead classic XML; Retail → Wowhead retail XML.
 */
final class DisplayIdService
{
    private string $cacheDir;
    private int $ttl;

    public function __construct(?string $cacheDir = null, int $ttl = 86400 * 30)
    {
        $this->cacheDir = $cacheDir ?? (dirname(__DIR__) . '/var/cache/display');
        $this->ttl = $ttl;
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    public function displayId(int $itemId, string $game = 'forever'): ?int
    {
        if ($itemId <= 0) {
            return null;
        }
        $game = ArmoryGames::normalize($game);
        $cached = $this->readCache($itemId, $game);
        if ($cached !== null) {
            // 0 = confirmed "no model" (Hidden transmog etc). null cache = try fetch.
            return $cached > 0 ? $cached : null;
        }

        $url = $this->wowheadXmlUrl($itemId, $game);
        $body = $this->httpGet($url);
        if ($body === null) {
            // Transient Wowhead/network failure — do NOT negative-cache or gear stays naked.
            return null;
        }

        $displayId = 0;
        $resolved = false;
        if (preg_match('/icon\s+displayId="(\d+)"/', $body, $m)) {
            $displayId = (int) $m[1];
            $resolved = true;
        } elseif (str_contains($body, '<item') || str_contains($body, 'displayId')) {
            // Valid XML payload without a usable display id.
            $resolved = true;
        }

        // Some retail items ship displayId="0" in XML — try the HTML gatherer blob once.
        if ($displayId <= 0 && $game === 'retail') {
            $html = $this->httpGet('https://www.wowhead.com/item=' . $itemId);
            if ($html !== null && $html !== '') {
                $resolved = true;
                if (preg_match('/"' . $itemId . '"\s*:\s*\{[^}]*"displayid"\s*:\s*(\d+)/', $html, $m)) {
                    $displayId = (int) $m[1];
                } elseif (preg_match('/"displayid"\s*:\s*(\d+)/i', $html, $m)) {
                    $displayId = (int) $m[1];
                }
            }
        }

        if ($resolved) {
            $this->writeCache($itemId, $game, $displayId);
        }
        return $displayId > 0 ? $displayId : null;
    }

    /**
     * Warm missing display IDs with one parallel Wowhead XML round-trip.
     *
     * @param list<int> $itemIds
     * @return array<int, ?int> itemId => display id (null if unresolved)
     */
    public function prefetch(array $itemIds, string $game = 'forever'): array
    {
        $game = ArmoryGames::normalize($game);
        $resolved = [];
        $pending = [];
        foreach ($itemIds as $itemId) {
            $itemId = (int) $itemId;
            if ($itemId <= 0) {
                continue;
            }
            if (array_key_exists($itemId, $resolved)) {
                continue;
            }
            $cached = $this->readCache($itemId, $game);
            if ($cached !== null) {
                $resolved[$itemId] = $cached > 0 ? $cached : null;
                continue;
            }
            $pending[$itemId] = $this->wowheadXmlUrl($itemId, $game);
        }
        if ($pending === []) {
            return $resolved;
        }

        $bodies = $this->httpGetMany($pending);
        $retailHtml = [];
        foreach ($pending as $itemId => $_url) {
            $body = $bodies[$itemId] ?? null;
            if (!is_string($body) || $body === '') {
                // Leave uncached so displayId() can retry later.
                $resolved[$itemId] = null;
                continue;
            }
            $displayId = 0;
            $gotXml = false;
            if (preg_match('/icon\s+displayId="(\d+)"/', $body, $m)) {
                $displayId = (int) $m[1];
                $gotXml = true;
            } elseif (str_contains($body, '<item') || str_contains($body, 'displayId')) {
                $gotXml = true;
            }

            // Retail items often need the HTML gatherer blob when XML has displayId="0".
            if ($displayId <= 0 && $game === 'retail') {
                $retailHtml[$itemId] = 'https://www.wowhead.com/item=' . $itemId;
                continue;
            }

            if ($gotXml) {
                $this->writeCache($itemId, $game, $displayId);
            }
            $resolved[$itemId] = $displayId > 0 ? $displayId : null;
        }

        if ($retailHtml !== []) {
            $htmlBodies = $this->httpGetMany($retailHtml);
            foreach ($retailHtml as $itemId => $_url) {
                $html = $htmlBodies[$itemId] ?? null;
                $displayId = 0;
                if (is_string($html) && $html !== '') {
                    if (preg_match('/"' . $itemId . '"\s*:\s*\{[^}]*"displayid"\s*:\s*(\d+)/', $html, $m)) {
                        $displayId = (int) $m[1];
                    } elseif (preg_match('/"displayid"\s*:\s*(\d+)/i', $html, $m)) {
                        $displayId = (int) $m[1];
                    }
                    $this->writeCache($itemId, $game, $displayId);
                }
                $resolved[$itemId] = $displayId > 0 ? $displayId : null;
            }
        }

        return $resolved;
    }

    private function readCache(int $itemId, string $game): ?int
    {
        $file = $this->cacheDir . '/' . $game . '-' . $itemId . '.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || (int) ($data['expires'] ?? 0) <= time()) {
            @unlink($file);
            return null;
        }
        // Legacy negative-cache from failed fetches — drop so we can recover.
        if (empty($data['resolved']) && (int) ($data['display_id'] ?? 0) <= 0) {
            @unlink($file);
            return null;
        }
        return (int) ($data['display_id'] ?? 0);
    }

    private function writeCache(int $itemId, string $game, int $displayId): void
    {
        $file = $this->cacheDir . '/' . $game . '-' . $itemId . '.json';
        $ttl = $displayId > 0 ? $this->ttl : 86400; // confirmed empty (Hidden mog) — 1 day
        @file_put_contents($file, json_encode([
            'display_id' => $displayId,
            'expires' => time() + $ttl,
            'game' => $game,
            'resolved' => true,
        ]));
    }

    /** @param list<array<string,mixed>> $items */
    public function enrichItems(array $items, string $game = 'forever'): array
    {
        $game = ArmoryGames::normalize($game);
        foreach ($items as &$item) {
            if (!empty($item['display_id'])) {
                continue;
            }
            $id = (int) ($item['display_lookup_id'] ?? $item['id'] ?? 0);
            $did = $this->displayId($id, $game);
            if ($did === null && $id > 0 && $id !== (int) ($item['id'] ?? 0)) {
                $did = $this->displayId((int) ($item['id'] ?? 0), $game);
            }
            if ($did !== null) {
                $item['display_id'] = $did;
            }
        }
        unset($item);
        return $items;
    }

    private function wowheadXmlUrl(int $itemId, string $game): string
    {
        return match ($game) {
            'retail' => 'https://www.wowhead.com/item=' . $itemId . '&xml',
            'mop', 'anniversary' => 'https://www.wowhead.com/mop-classic/item=' . $itemId . '&xml',
            // Forever + Classic Era share classic-era item visuals closely enough for paperdoll.
            default => 'https://www.wowhead.com/classic/item=' . $itemId . '&xml',
        };
    }

    private function httpGet(string $url): ?string
    {
        $many = $this->httpGetMany([0 => $url]);
        $out = $many[0] ?? null;
        return is_string($out) ? $out : null;
    }

    /**
     * @param array<int|string, string> $urls
     * @return array<int|string, ?string>
     */
    private function httpGetMany(array $urls): array
    {
        $results = [];
        if ($urls === [] || !function_exists('curl_init')) {
            foreach ($urls as $key => $_url) {
                $results[$key] = null;
            }
            return $results;
        }

        $headers = [
            'User-Agent: Mozilla/5.0 (compatible; HiddenArmory/1.1; +https://www.chillflix.lol)',
            'Accept: application/xml,text/xml,text/html;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.8',
        ];

        if (!function_exists('curl_multi_init') || count($urls) === 1) {
            foreach ($urls as $key => $url) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_HTTPHEADER => $headers,
                ]);
                $out = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $results[$key] = ($out !== false && $code >= 200 && $code < 300) ? (string) $out : null;
            }
            return $results;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }
        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $key => $ch) {
            $out = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $results[$key] = (is_string($out) && $out !== '' && $code >= 200 && $code < 300) ? $out : null;
        }
        curl_multi_close($mh);
        return $results;
    }
}
