<?php
declare(strict_types=1);

/**
 * Warcraft Logs public API v1 (api_key auth).
 *
 * Pop raid half: unique characters on current-tier encounter rankings.
 * Host varies by client (www / classic / vanilla). V1 only exposes the top
 * 20 pages (≤2000 rows) per encounter × metric × difficulty — not every
 * logged character on WCL.
 */
final class WarcraftLogsClient
{
    private string $apiKey;
    private string $cacheDir;
    private int $cacheTtl;

    /** @var list<string> */
    private const METRICS = ['dps', 'hps'];

    /** @var list<int|null> retail normal / heroic / mythic (null = overall board) */
    private const RETAIL_DIFFICULTIES = [null, 3, 4, 5];

    /** Classic hosts: overall board only (faster + enough for population sample). */
    private const CLASSIC_DIFFICULTIES = [null];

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
     * Unique raid-logging characters for an armory game id.
     *
     * @param list<string> $regions upper-case region filters (US/EU). Empty = all US/EU.
     * @return array{
     *   zone_id:?int,zone_name:?string,host:string,as_of_ts:int,
     *   characters:list<array{name:string,server:string,region:string,faction:string,slug:string}>,
     *   coverage:array<string,mixed>
     * }
     */
    public function raidActivesForGame(
        string $game,
        array $regions = [],
        int $pagesPerEncounter = 20,
        int $maxEncounters = 0
    ): array {
        $game = strtolower(trim($game));
        $cfg = match ($game) {
            'mop' => [
                'host' => 'classic.warcraftlogs.com',
                'prefer' => ['Siege of Orgrimmar', 'Throne of Thunder', "Mogu'shan Vaults", 'HoF / ToES'],
                'difficulties' => self::CLASSIC_DIFFICULTIES,
            ],
            'anniversary' => [
                'host' => 'vanilla.warcraftlogs.com',
                'prefer' => ['Scarlet Enclave', 'Naxxramas', 'Temple of Ahn\'Qiraj'],
                'difficulties' => self::CLASSIC_DIFFICULTIES,
                // Anniversary progression zone ids on vanilla WCL (Scarlet Enclave set).
                'id_min' => 2011,
                'id_max' => 2499,
            ],
            'classic' => [
                'host' => 'vanilla.warcraftlogs.com',
                'prefer' => ['Classic Era Raids (40-Man)', 'Naxxramas', 'Temple of Ahn\'Qiraj'],
                'difficulties' => self::CLASSIC_DIFFICULTIES,
                // Era / progressive classic zone ids (exclude Anniversary 2011+ set).
                'id_min' => 2000,
                'id_max' => 2010,
                'also_ids' => [2500],
            ],
            default => [
                'host' => 'www.warcraftlogs.com',
                'prefer' => [],
                'difficulties' => self::RETAIL_DIFFICULTIES,
            ],
        };

        return $this->raidActives(
            (string) $cfg['host'],
            $regions,
            $pagesPerEncounter,
            $maxEncounters,
            is_array($cfg['prefer'] ?? null) ? $cfg['prefer'] : [],
            is_array($cfg['difficulties'] ?? null) ? $cfg['difficulties'] : self::CLASSIC_DIFFICULTIES,
            isset($cfg['id_min']) ? (int) $cfg['id_min'] : null,
            isset($cfg['id_max']) ? (int) $cfg['id_max'] : null,
            is_array($cfg['also_ids'] ?? null) ? $cfg['also_ids'] : [],
            $game
        );
    }

    /**
     * @param list<string> $regions
     * @param list<string> $preferNames
     * @param list<int|null> $difficulties
     * @param list<int> $alsoIds
     * @return array<string,mixed>
     */
    public function raidActives(
        string $host,
        array $regions = [],
        int $pagesPerEncounter = 20,
        int $maxEncounters = 0,
        array $preferNames = [],
        array $difficulties = self::RETAIL_DIFFICULTIES,
        ?int $idMin = null,
        ?int $idMax = null,
        array $alsoIds = [],
        string $cacheTag = 'raid'
    ): array {
        $host = strtolower(trim($host));
        $regions = array_values(array_filter(array_map(
            static fn ($r) => strtoupper(trim((string) $r)),
            $regions
        )));
        $pagesPerEncounter = max(1, min(20, $pagesPerEncounter));
        $diffKey = implode('-', array_map(static fn ($d) => $d === null ? 'o' : (string) $d, $difficulties));
        $cacheKey = 'raid-' . preg_replace('/[^a-z0-9]+/', '-', $cacheTag . '-' . $host) . '-'
            . ($regions === [] ? 'all' : implode('-', $regions))
            . "-p{$pagesPerEncounter}-e{$maxEncounters}-d{$diffKey}.json";
        $cacheFile = $this->cacheDir . '/' . $cacheKey;
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->cacheTtl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['characters'])) {
                return $cached;
            }
        }

        $diffLabels = array_map(static fn ($d) => $d === null ? 'overall' : $d, $difficulties);
        $empty = [
            'zone_id' => null,
            'zone_name' => null,
            'host' => $host,
            'as_of_ts' => time(),
            'characters' => [],
            'coverage' => [
                'encounters' => 0,
                'boards' => 0,
                'pages_fetched' => 0,
                'rows_seen' => 0,
                'metrics' => self::METRICS,
                'difficulties' => $diffLabels,
                'pages_cap' => $pagesPerEncounter,
                'complete_v1_window' => false,
                'note' => 'WCL V1 rankings only expose top pages per boss/metric/difficulty — not every logged report.',
            ],
        ];
        if (!$this->hasKey()) {
            return $empty;
        }

        $zone = $this->pickRaidZone($host, $preferNames, $idMin, $idMax, $alsoIds);
        if ($zone === null) {
            return $empty;
        }

        $encounters = is_array($zone['encounters'] ?? null) ? $zone['encounters'] : [];
        if ($encounters === []) {
            return $empty;
        }
        if ($maxEncounters > 0 && count($encounters) > $maxEncounters) {
            $encounters = array_slice($encounters, 0, $maxEncounters);
        }

        $boardSpecs = [];
        foreach ($encounters as $enc) {
            $encId = (int) ($enc['id'] ?? 0);
            if ($encId <= 0) {
                continue;
            }
            foreach (self::METRICS as $metric) {
                foreach ($difficulties as $difficulty) {
                    $boardSpecs[] = [
                        'encounter_id' => $encId,
                        'metric' => $metric,
                        'difficulty' => $difficulty,
                        'open' => true,
                    ];
                }
            }
        }

        $seen = [];
        $characters = [];
        $pagesFetched = 0;
        $rowsSeen = 0;

        for ($page = 1; $page <= $pagesPerEncounter; $page++) {
            $openIdx = [];
            $urls = [];
            foreach ($boardSpecs as $i => $spec) {
                if (empty($spec['open'])) {
                    continue;
                }
                $openIdx[] = $i;
                $urls[] = $this->rankingsUrl(
                    $host,
                    (int) $spec['encounter_id'],
                    $page,
                    (string) $spec['metric'],
                    $spec['difficulty']
                );
            }
            if ($urls === []) {
                break;
            }

            $boards = $this->fetchJsonMany($urls, 16);
            foreach ($openIdx as $j => $specIdx) {
                $board = $boards[$j] ?? null;
                if (!is_array($board)) {
                    $boardSpecs[$specIdx]['open'] = false;
                    continue;
                }
                $rows = is_array($board['rankings'] ?? null) ? $board['rankings'] : [];
                $pagesFetched++;
                $rowsSeen += count($rows);
                if ($rows === [] || empty($board['hasMorePages'])) {
                    $boardSpecs[$specIdx]['open'] = false;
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
                    if (!in_array($region, ['US', 'EU'], true)) {
                        continue;
                    }
                    $key = strtolower($name) . '|' . strtolower($server) . '|' . $region;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $factionRaw = $row['faction'] ?? null;
                    $faction = '';
                    if ($factionRaw === 0 || $factionRaw === '0') {
                        $faction = 'ALLIANCE';
                    } elseif ($factionRaw === 1 || $factionRaw === '1') {
                        $faction = 'HORDE';
                    }
                    $characters[] = [
                        'name' => $name,
                        'server' => $server,
                        'region' => $region,
                        'faction' => $faction,
                        'slug' => self::realmSlug($server),
                    ];
                }
            }
        }

        $plannedBoards = count($boardSpecs);
        $out = [
            'zone_id' => (int) ($zone['id'] ?? 0) ?: null,
            'zone_name' => (string) ($zone['name'] ?? ''),
            'host' => $host,
            'as_of_ts' => time(),
            'characters' => $characters,
            'coverage' => [
                'encounters' => count($encounters),
                'boards' => $plannedBoards,
                'pages_fetched' => $pagesFetched,
                'rows_seen' => $rowsSeen,
                'unique_us_eu' => count($characters),
                'metrics' => self::METRICS,
                'difficulties' => $diffLabels,
                'pages_cap' => $pagesPerEncounter,
                'complete_v1_window' => $pagesFetched > 0,
                'note' => 'Exhausted WCL V1 ranking windows for this tier. Still not every logged WCL report — only ranked parses.',
            ],
        ];
        @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $out;
    }

    /** Back-compat wrapper used by older Retail Pop path. */
    public function retailRaidActives(
        array $regions = [],
        int $pagesPerEncounter = 20,
        int $maxEncounters = 0
    ): array {
        return $this->raidActivesForGame('retail', $regions, $pagesPerEncounter, $maxEncounters);
    }

    /**
     * @param list<string> $preferNames
     * @param list<int> $alsoIds
     * @return array<string,mixed>|null
     */
    public function pickRaidZone(
        string $host,
        array $preferNames = [],
        ?int $idMin = null,
        ?int $idMax = null,
        array $alsoIds = []
    ): ?array {
        $zones = $this->getZones($host);
        if ($zones === []) {
            return null;
        }

        $candidates = [];
        foreach ($zones as $z) {
            if (!is_array($z) || !empty($z['frozen'])) {
                continue;
            }
            $name = (string) ($z['name'] ?? '');
            $id = (int) ($z['id'] ?? 0);
            if ($name === '' || stripos($name, 'Complete Raid') !== false) {
                continue;
            }
            if (stripos($name, 'Mythic+') !== false || stripos($name, 'PTR') !== false) {
                continue;
            }
            if (stripos($name, 'Arena') !== false || stripos($name, 'Dummy') !== false) {
                continue;
            }
            if (stripos($name, 'Challenge') !== false) {
                continue;
            }
            $encounters = is_array($z['encounters'] ?? null) ? $z['encounters'] : [];
            if ($encounters === []) {
                continue;
            }
            $inAlso = in_array($id, $alsoIds, true);
            if (!$inAlso && $idMin !== null && $id < $idMin) {
                continue;
            }
            if (!$inAlso && $idMax !== null && $id > $idMax) {
                continue;
            }
            $candidates[] = $z;
        }

        foreach ($preferNames as $want) {
            $want = strtolower(trim($want));
            foreach ($candidates as $z) {
                if (strtolower((string) ($z['name'] ?? '')) === $want) {
                    return $z;
                }
            }
            foreach ($candidates as $z) {
                if (stripos((string) ($z['name'] ?? ''), $want) !== false) {
                    return $z;
                }
            }
        }

        $best = null;
        $bestScore = -1;
        foreach ($candidates as $z) {
            $enc = is_array($z['encounters'] ?? null) ? count($z['encounters']) : 0;
            $id = (int) ($z['id'] ?? 0);
            $score = ($enc * 100000) + $id;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $z;
            }
        }

        return $best;
    }

    /** @return array<string,mixed>|null */
    public function currentRetailRaidZone(): ?array
    {
        return $this->pickRaidZone('www.warcraftlogs.com');
    }

    /** @return list<array<string,mixed>> */
    public function getZones(string $host = 'www.warcraftlogs.com'): array
    {
        $host = strtolower(trim($host)) ?: 'www.warcraftlogs.com';
        $cacheFile = $this->cacheDir . '/zones-' . preg_replace('/[^a-z0-9]+/', '-', $host) . '.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < 86400) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $raw = $this->getJson('https://' . $host . '/v1/zones');
        if (!is_array($raw)) {
            return [];
        }
        @file_put_contents($cacheFile, json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $raw;
    }

    private function rankingsUrl(string $host, int $encounterId, int $page, string $metric, ?int $difficulty): string
    {
        $params = [
            'metric' => $metric,
            'page' => max(1, min(20, $page)),
            'api_key' => $this->apiKey,
        ];
        if ($difficulty !== null) {
            $params['difficulty'] = $difficulty;
        }
        return 'https://' . $host . '/v1/rankings/encounter/'
            . $encounterId
            . '?'
            . http_build_query($params);
    }

    /**
     * Parallel GET many JSON URLs. Returns list aligned with input order.
     *
     * @param list<string> $urls
     * @return list<?array>
     */
    private function fetchJsonMany(array $urls, int $concurrency = 16): array
    {
        $out = array_fill(0, count($urls), null);
        if ($urls === []) {
            return $out;
        }
        $concurrency = max(4, min(24, $concurrency));
        $mh = curl_multi_init();
        if ($mh === false) {
            foreach ($urls as $i => $url) {
                $out[$i] = $this->getJson($url, false);
            }
            return $out;
        }

        $handles = [];
        $queue = array_keys($urls);
        $active = 0;

        $add = function (int $idx) use (&$handles, $mh, $urls, &$active): void {
            $ch = curl_init($urls[$idx]);
            if ($ch === false) {
                return;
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
            curl_multi_add_handle($mh, $ch);
            $handles[(int) $ch] = $idx;
            $active++;
        };

        while ($active < $concurrency && $queue !== []) {
            $add(array_shift($queue));
        }

        do {
            do {
                $status = curl_multi_exec($mh, $running);
            } while ($status === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $idx = $handles[(int) $ch] ?? null;
                if ($idx !== null) {
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $body = curl_multi_getcontent($ch);
                    if (is_string($body) && $code >= 200 && $code < 300) {
                        $json = json_decode($body, true);
                        $out[$idx] = is_array($json) ? $json : null;
                    }
                    unset($handles[(int) $ch]);
                    $active--;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if ($queue !== []) {
                    $add(array_shift($queue));
                }
            }

            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running || $handles !== [] || $queue !== []);

        curl_multi_close($mh);
        return $out;
    }

    public static function realmSlug(string $serverName): string
    {
        $s = strtolower(trim($serverName));
        $s = str_replace(["'", '’'], '', $s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? $s;
        return trim($s, '-') ?: 'unknown';
    }

    /** @return array<mixed>|null */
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
