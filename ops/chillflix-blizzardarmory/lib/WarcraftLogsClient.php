<?php
declare(strict_types=1);

/**
 * Warcraft Logs public API v1 (api_key auth).
 *
 * Used for Retail population’s raid-logging half: unique characters that
 * appear on current-tier encounter rankings.
 */
final class WarcraftLogsClient
{
    private string $apiKey;
    private string $cacheDir;
    private int $cacheTtl;

    public function __construct(string $apiKey, ?string $cacheDir = null, int $cacheTtl = 21600)
    {
        $this->apiKey = trim($apiKey);
        $this->cacheDir = $cacheDir !== null && $cacheDir !== ''
            ? rtrim($cacheDir, '/') . '/wcl'
            : sys_get_temp_dir() . '/wcl';
        $this->cacheTtl = max(300, $cacheTtl);
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    public function hasKey(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Unique raid-logging characters on the current Retail raid tier.
     *
     * @param list<string> $regions upper-case region filters (US/EU). Empty = all.
     * @return array{
     *   zone_id:?int,zone_name:?string,as_of_ts:int,
     *   characters:list<array{name:string,server:string,region:string,faction:string,slug:string}>
     * }
     */
    public function retailRaidActives(array $regions = [], int $pagesPerEncounter = 6, int $maxEncounters = 8): array
    {
        $regions = array_values(array_filter(array_map(
            static fn ($r) => strtoupper(trim((string) $r)),
            $regions
        )));
        $cacheKey = 'retail-raid-' . ($regions === [] ? 'all' : implode('-', $regions))
            . "-p{$pagesPerEncounter}-e{$maxEncounters}.json";
        $cacheFile = $this->cacheDir . '/' . $cacheKey;
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->cacheTtl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['characters'])) {
                return $cached;
            }
        }

        $empty = [
            'zone_id' => null,
            'zone_name' => null,
            'as_of_ts' => time(),
            'characters' => [],
        ];
        if (!$this->hasKey()) {
            return $empty;
        }

        $zone = $this->currentRetailRaidZone();
        if ($zone === null) {
            return $empty;
        }

        $encounters = is_array($zone['encounters'] ?? null) ? $zone['encounters'] : [];
        if ($encounters === []) {
            return $empty;
        }
        if ($maxEncounters > 0 && count($encounters) > $maxEncounters) {
            // Prefer first / mid / last bosses for broader coverage without 10× API cost.
            $picked = [];
            $picked[] = $encounters[0];
            $mid = (int) floor((count($encounters) - 1) / 2);
            if ($mid > 0) {
                $picked[] = $encounters[$mid];
            }
            $last = count($encounters) - 1;
            if ($last > 0) {
                $picked[] = $encounters[$last];
            }
            foreach ($encounters as $i => $enc) {
                if (count($picked) >= $maxEncounters) {
                    break;
                }
                if ($i === 0 || $i === $mid || $i === $last) {
                    continue;
                }
                $picked[] = $enc;
            }
            $encounters = $picked;
        }

        $seen = [];
        $characters = [];
        $pagesPerEncounter = max(1, min(20, $pagesPerEncounter));

        foreach ($encounters as $enc) {
            $encId = (int) ($enc['id'] ?? 0);
            if ($encId <= 0) {
                continue;
            }
            for ($page = 1; $page <= $pagesPerEncounter; $page++) {
                $board = $this->getEncounterRankings($encId, $page);
                $rows = is_array($board['rankings'] ?? null) ? $board['rankings'] : [];
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = trim((string) ($row['name'] ?? ''));
                    $server = trim((string) ($row['serverName'] ?? ''));
                    $region = strtoupper(trim((string) ($row['regionName'] ?? '')));
                    if ($name === '' || $server === '' || $region === '') {
                        continue;
                    }
                    if ($regions !== [] && !in_array($region, $regions, true)) {
                        continue;
                    }
                    // Armory Pop focuses on US/EU.
                    if (!in_array($region, ['US', 'EU'], true)) {
                        continue;
                    }
                    $key = strtolower($name) . '|' . strtolower($server) . '|' . $region;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $factionId = (int) ($row['faction'] ?? -1);
                    $faction = $factionId === 1 ? 'HORDE' : ($factionId === 0 ? 'ALLIANCE' : '');
                    $characters[] = [
                        'name' => $name,
                        'server' => $server,
                        'region' => $region,
                        'faction' => $faction,
                        'slug' => self::realmSlug($server),
                    ];
                }
                if (empty($board['hasMorePages'])) {
                    break;
                }
            }
        }

        $out = [
            'zone_id' => (int) ($zone['id'] ?? 0) ?: null,
            'zone_name' => (string) ($zone['name'] ?? ''),
            'as_of_ts' => time(),
            'characters' => $characters,
        ];
        @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function currentRetailRaidZone(): ?array
    {
        $zones = $this->getZones();
        if ($zones === []) {
            return null;
        }

        // Prefer the newest non-frozen raid with multiple boss encounters.
        $best = null;
        $bestId = -1;
        foreach ($zones as $z) {
            if (!is_array($z) || !empty($z['frozen'])) {
                continue;
            }
            $name = (string) ($z['name'] ?? '');
            if ($name === '' || stripos($name, 'Complete Raid') !== false) {
                continue;
            }
            if (stripos($name, 'Mythic+') !== false || stripos($name, 'PTR') !== false) {
                continue;
            }
            if (stripos($name, 'Arena') !== false || stripos($name, 'Dummy') !== false) {
                continue;
            }
            $encounters = is_array($z['encounters'] ?? null) ? $z['encounters'] : [];
            if (count($encounters) < 3) {
                continue;
            }
            $id = (int) ($z['id'] ?? 0);
            // Retail raid zones are typically low ids (< 100) or specific tiers.
            // Prefer highest id among plausible raid zones.
            if ($id > $bestId) {
                $bestId = $id;
                $best = $z;
            }
        }

        // Fallback: newest frozen full raid (previous tier) if nothing live.
        if ($best === null) {
            foreach ($zones as $z) {
                if (!is_array($z)) {
                    continue;
                }
                $name = (string) ($z['name'] ?? '');
                $encounters = is_array($z['encounters'] ?? null) ? $z['encounters'] : [];
                if (count($encounters) < 5) {
                    continue;
                }
                if (stripos($name, 'Complete') !== false || stripos($name, 'PTR') !== false) {
                    continue;
                }
                $id = (int) ($z['id'] ?? 0);
                if ($id > 0 && $id < 100 && $id > $bestId) {
                    $bestId = $id;
                    $best = $z;
                }
            }
        }

        return $best;
    }

    /** @return list<array<string,mixed>> */
    public function getZones(): array
    {
        $cacheFile = $this->cacheDir . '/zones.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < 86400) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $raw = $this->getJson('/v1/zones');
        if (!is_array($raw)) {
            return [];
        }
        @file_put_contents($cacheFile, json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $raw;
    }

    /** @return array<string,mixed>|null */
    public function getEncounterRankings(int $encounterId, int $page = 1, string $metric = 'dps'): ?array
    {
        if ($encounterId <= 0) {
            return null;
        }
        $page = max(1, min(20, $page));
        $query = http_build_query([
            'metric' => $metric,
            'page' => $page,
            'api_key' => $this->apiKey,
        ]);
        return $this->getJson('/v1/rankings/encounter/' . $encounterId . '?' . $query, false);
    }

    public static function realmSlug(string $serverName): string
    {
        $s = strtolower(trim($serverName));
        $s = str_replace(["'", '’'], '', $s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? $s;
        return trim($s, '-') ?: 'unknown';
    }

    /**
     * @return array<mixed>|null
     */
    private function getJson(string $pathOrUrl, bool $appendKey = true): ?array
    {
        $url = str_starts_with($pathOrUrl, 'http')
            ? $pathOrUrl
            : 'https://www.warcraftlogs.com' . $pathOrUrl;
        if ($appendKey) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'api_key=' . rawurlencode($this->apiKey);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: HiddenArmory/1.0 (+https://chillflix.lol)',
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code < 200 || $code >= 300) {
            return null;
        }
        $json = json_decode((string) $body, true);
        return is_array($json) ? $json : null;
    }
}
