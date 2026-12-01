<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/BlizzardClient.php';
require_once __DIR__ . '/helpers.php';

/**
 * Realm population snapshots.
 *
 * Classic (Era / MoP / Anniversary / Forever): Ironforge.pro public API —
 * WCL raid uploads + PvP leaderboards (same methodology as ironforge.pro).
 *
 * Retail: Ironforge does not publish Modern. Their site cites WCL + PvP for
 * Classic; for Retail we approximate the PvP half directly from Blizzard’s
 * current-season PvP leaderboards (2v2 / 3v3 / RBG / Shuffle / Blitz). A WCL
 * v2 client id/secret would add the raid half — we don’t have one configured.
 */
final class PopulationService
{
    private string $cacheDir;
    private int $ttl = 3600;
    private ?BlizzardClient $blizzard;

    /** Retail brackets that match Ironforge’s PvP half (arena + RBG + rated BG modes). */
    private const RETAIL_PVP_BRACKETS = [
        '2v2',
        '3v3',
        'rbg',
        'shuffle',
        'shuffle-overall',
        'blitz',
        'blitz-overall',
    ];

    public function __construct(?string $cacheDir = null, ?BlizzardClient $blizzard = null)
    {
        $this->blizzard = $blizzard;
        $this->cacheDir = $cacheDir !== null && $cacheDir !== ''
            ? rtrim($cacheDir, '/') . '/population'
            : (function_exists('ba_config')
                ? rtrim((string) ((ba_config()['cache_dir'] ?? '') ?: sys_get_temp_dir()), '/') . '/population'
                : sys_get_temp_dir() . '/population');
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    /** Every client is shown in Pop mode. */
    public static function supports(string $game): bool
    {
        return ArmoryGames::get(ArmoryGames::normalize($game)) !== null;
    }

    /** Games with a working population feed today. */
    public static function hasLiveCounts(string $game): bool
    {
        return in_array(ArmoryGames::normalize($game), ['classic', 'mop', 'anniversary', 'retail'], true);
    }

    /** Ironforge timeframe key for our armory game id. */
    public static function ironforgeKey(string $game): ?string
    {
        return match (ArmoryGames::normalize($game)) {
            'classic' => 'era',
            'mop' => 'classic', // Ironforge calls MoP “classic”
            'anniversary' => 'anniversary',
            'forever' => 'forever', // endpoint exists but currently 500s upstream
            default => null, // retail — built from Blizzard PvP instead
        };
    }

    /**
     * @return array{
     *   game:string,ironforge_key:?string,supported:bool,has_live_counts:bool,source:string,methodology:string,
     *   week:?int,as_of:?string,as_of_ts:?int,region:string,notice:?string,
     *   totals:array{total:int,alliance:int,horde:int},
     *   groups:list<array<string,mixed>>,
     *   realms:list<array<string,mixed>>
     * }
     */
    public function snapshot(string $game, string $region = 'all'): array
    {
        $game = ArmoryGames::normalize($game);
        $region = strtoupper(ba_region($region));
        if ($region === 'ALL') {
            $region = 'ALL';
        }

        if ($game === 'retail') {
            return $this->snapshotRetail($region);
        }

        $empty = [
            'game' => $game,
            'ironforge_key' => self::ironforgeKey($game),
            'supported' => true,
            'has_live_counts' => self::hasLiveCounts($game),
            'source' => 'ironforge.pro',
            'methodology' => 'Active characters from Warcraft Logs raid uploads and PvP leaderboards (same methodology as Ironforge.pro). Not a live “players online” count — alts count separately; non-logging players are missing.',
            'week' => null,
            'as_of' => null,
            'as_of_ts' => null,
            'region' => $region,
            'notice' => null,
            'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
            'groups' => [],
            'realms' => [],
        ];

        $key = self::ironforgeKey($game);
        if ($key === null) {
            $empty['notice'] = 'No population feed for this client yet.';
            return $empty;
        }

        $raw = $this->fetchIronforgeServers($key);
        if ($raw === null) {
            if ($game === 'forever') {
                $empty['notice'] = 'Forever is listed, but Ironforge’s Forever population API is currently returning errors (HTTP 500). MoP / Anniversary still have live feeds.';
            } elseif ($game === 'classic') {
                $empty['notice'] = 'Classic Era’s Ironforge feed is returning errors right now (HTTP 500). MoP / Anniversary still work; Retail uses Blizzard PvP ladders.';
            } else {
                $empty['notice'] = 'Could not reach Ironforge.pro right now. Try again in a minute.';
            }
            return $empty;
        }

        return $this->normalizeIronforge($game, $key, $region, $raw);
    }

    /**
     * Retail population ≈ unique characters on current-season Blizzard PvP
     * ladders (Ironforge’s PvP half). Raid half would need a WCL API key.
     *
     * @return array<string,mixed>
     */
    private function snapshotRetail(string $region): array
    {
        $empty = [
            'game' => 'retail',
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => 'blizzard-pvp',
            'methodology' => 'Unique characters on Blizzard’s current Retail PvP season leaderboards (2v2, 3v3, RBG, Solo Shuffle, Blitz) — the same PvP half Ironforge uses. Raid-logging half needs a Warcraft Logs API key (not configured). Not live “online” counts; ladder-active alts count separately.',
            'week' => null,
            'as_of' => null,
            'as_of_ts' => null,
            'region' => $region,
            'notice' => null,
            'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
            'groups' => [],
            'realms' => [],
        ];

        if ($this->blizzard === null) {
            $empty['notice'] = 'Blizzard API client is not configured, so Retail PvP ladders cannot be read.';
            $empty['has_live_counts'] = false;
            return $empty;
        }

        $cacheFile = $this->cacheDir . '/retail-pvp-' . strtolower($region) . '.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->ttl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['realms'])) {
                return $cached;
            }
        }

        $regions = $region === 'ALL' ? ['US', 'EU'] : [$region];
        $bySlug = []; // slug => [name, region, alliance, horde, characters]
        $seasonId = null;
        $asOfTs = time();

        foreach ($regions as $reg) {
            $regLower = strtolower($reg);
            $locale = $reg === 'EU' ? 'en_GB' : 'en_US';

            $seasonIndex = $this->blizzard->getPvpSeasonIndex($regLower, $locale);
            $seasons = is_array($seasonIndex['seasons'] ?? null) ? $seasonIndex['seasons'] : [];
            $currentSeasonId = 0;
            foreach ($seasons as $s) {
                $id = (int) ($s['id'] ?? 0);
                if ($id > $currentSeasonId) {
                    $currentSeasonId = $id;
                }
            }
            // Prefer "current" pointer when present
            if (isset($seasonIndex['current_season']['id'])) {
                $currentSeasonId = (int) $seasonIndex['current_season']['id'];
            }
            if ($currentSeasonId <= 0) {
                continue;
            }
            $seasonId = $currentSeasonId;

            $realmNames = [];
            $realmIndex = $this->blizzard->getRealmIndex('retail', $regLower, $locale);
            foreach (is_array($realmIndex['realms'] ?? null) ? $realmIndex['realms'] : [] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $slug = strtolower((string) ($r['slug'] ?? ''));
                if ($slug === '') {
                    continue;
                }
                $realmNames[$slug] = (string) ($r['name']['en_US'] ?? $r['name'] ?? $slug);
            }

            $lbIndex = $this->blizzard->getPvpLeaderboardIndex($regLower, $currentSeasonId, $locale);
            $available = [];
            foreach (is_array($lbIndex['leaderboards'] ?? null) ? $lbIndex['leaderboards'] : [] as $lb) {
                $name = strtolower((string) ($lb['name'] ?? ''));
                if ($name !== '') {
                    $available[$name] = true;
                }
            }

            $brackets = self::RETAIL_PVP_BRACKETS;
            if ($available !== []) {
                $brackets = array_values(array_filter($brackets, static fn (string $b): bool => isset($available[$b])));
                if ($brackets === []) {
                    // Fall back to whatever the index listed
                    $brackets = array_keys($available);
                }
            }

            $seenChars = []; // "name|slug" => faction

            foreach ($brackets as $bracket) {
                $board = $this->blizzard->getPvpLeaderboard($regLower, $currentSeasonId, $bracket, $locale);
                $entries = is_array($board['entries'] ?? null) ? $board['entries'] : [];
                foreach ($entries as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $char = is_array($entry['character'] ?? null) ? $entry['character'] : [];
                    $name = trim((string) ($char['name'] ?? ''));
                    $slug = strtolower((string) ($char['realm']['slug'] ?? ''));
                    if ($name === '' || $slug === '') {
                        continue;
                    }
                    $faction = strtoupper((string) ($entry['faction']['type'] ?? $char['faction']['type'] ?? ''));
                    $key = $name . '|' . $slug;
                    if (isset($seenChars[$key])) {
                        continue;
                    }
                    $seenChars[$key] = $faction;

                    if (!isset($bySlug[$slug])) {
                        $bySlug[$slug] = [
                            'slug' => $slug,
                            'name' => $realmNames[$slug] ?? ucwords(str_replace('-', ' ', $slug)),
                            'region' => $reg,
                            'alliance' => 0,
                            'horde' => 0,
                            'total' => 0,
                        ];
                    }
                    if ($faction === 'ALLIANCE') {
                        $bySlug[$slug]['alliance']++;
                    } elseif ($faction === 'HORDE') {
                        $bySlug[$slug]['horde']++;
                    }
                    $bySlug[$slug]['total']++;
                }
            }
        }

        if ($bySlug === []) {
            $empty['notice'] = 'Could not load Retail PvP leaderboards from Blizzard right now.';
            $empty['has_live_counts'] = false;
            return $empty;
        }

        $realms = array_values($bySlug);
        usort($realms, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['name'], (string) $b['name']));

        $totals = ['total' => 0, 'alliance' => 0, 'horde' => 0];
        $byRegion = [];
        foreach ($realms as &$r) {
            $r['balance'] = $r['total'] > 0 ? round($r['alliance'] / $r['total'], 4) : 0.5;
            $r['connected'] = [];
            $totals['total'] += (int) $r['total'];
            $totals['alliance'] += (int) $r['alliance'];
            $totals['horde'] += (int) $r['horde'];
            $regKey = strtoupper((string) ($r['region'] ?? 'ALL'));
            if (!isset($byRegion[$regKey])) {
                $byRegion[$regKey] = [
                    'name' => $regKey,
                    'region' => $regKey,
                    'alliance' => 0,
                    'horde' => 0,
                    'total' => 0,
                    'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
                    'servers' => [],
                    'realms' => [],
                ];
            }
            $byRegion[$regKey]['alliance'] += (int) $r['alliance'];
            $byRegion[$regKey]['horde'] += (int) $r['horde'];
            $byRegion[$regKey]['total'] += (int) $r['total'];
            $byRegion[$regKey]['totals']['alliance'] += (int) $r['alliance'];
            $byRegion[$regKey]['totals']['horde'] += (int) $r['horde'];
            $byRegion[$regKey]['totals']['total'] += (int) $r['total'];
            $byRegion[$regKey]['servers'][] = $r;
            $byRegion[$regKey]['realms'][] = $r;
        }
        unset($r);
        ksort($byRegion);

        $out = [
            'game' => 'retail',
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => 'blizzard-pvp',
            'methodology' => 'Unique characters on Blizzard’s current Retail PvP season leaderboards (2v2, 3v3, RBG, Solo Shuffle, Blitz) — the same PvP half Ironforge uses for Classic. Raid-logging (Warcraft Logs) half is not included yet — needs a WCL API key. Not live “online” counts; ladder-active alts count separately.',
            'week' => $seasonId,
            'as_of' => gmdate('c', $asOfTs),
            'as_of_ts' => $asOfTs,
            'region' => $region,
            'notice' => 'This is a PvP-ladder sample, not “how many people play Retail.” Ironforge does not publish Modern totals; WCL raid logs would widen the sample but still would not equal live online players.',
            'totals' => $totals,
            'groups' => array_values($byRegion),
            'realms' => $realms,
        ];

        @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_SLASHES));
        return $out;
    }

    /**
     * Ironforge `/api/servers/{key}` shape:
     *   { week, date, values: [ cluster | realm, … ] }
     * Clusters (MoP/Era): { name, locale, total, alliance, horde, servers:[{name,values:{Alliance,Horde,total}}] }
     * Flat realms (Anniversary): { name, locale, total, alliance, horde }
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    private function normalizeIronforge(string $game, string $key, string $region, array $raw): array
    {
        $week = isset($raw['week']) ? (int) $raw['week'] : null;
        $asOfTs = null;
        $asOf = null;
        if (isset($raw['date'])) {
            $ms = (int) $raw['date'];
            // Ironforge dates are epoch-ms.
            $asOfTs = $ms > 10_000_000_000 ? (int) floor($ms / 1000) : $ms;
            $asOf = gmdate('c', $asOfTs);
        }

        $values = is_array($raw['values'] ?? null) ? $raw['values'] : [];
        $groups = [];
        $flat = [];
        $totals = ['total' => 0, 'alliance' => 0, 'horde' => 0];

        foreach ($values as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $locale = strtoupper((string) ($entry['locale'] ?? ''));
            $regionHint = $locale !== '' ? $locale : 'ALL';
            if ($region !== 'ALL' && $locale !== '' && $locale !== $region) {
                continue;
            }

            $serversIn = is_array($entry['servers'] ?? null) ? $entry['servers'] : null;
            $isCluster = !empty($entry['is_cluster']) || $serversIn !== null;

            if ($isCluster && $serversIn !== null) {
                $gRealms = [];
                foreach ($serversIn as $srv) {
                    if (!is_array($srv)) {
                        continue;
                    }
                    $row = $this->normalizeIronforgeServer($srv, $regionHint);
                    $gRealms[] = $row;
                    $flat[] = $row;
                }
                usort($gRealms, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['name'], (string) $b['name']));

                $gAlliance = (int) ($entry['alliance'] ?? 0);
                $gHorde = (int) ($entry['horde'] ?? 0);
                $gTotal = (int) ($entry['total'] ?? ($gAlliance + $gHorde));
                if ($gTotal === 0 && $gRealms !== []) {
                    foreach ($gRealms as $r) {
                        $gAlliance += $r['alliance'];
                        $gHorde += $r['horde'];
                        $gTotal += $r['total'];
                    }
                }
                $gTotals = ['total' => $gTotal, 'alliance' => $gAlliance, 'horde' => $gHorde];
                $groups[] = [
                    'name' => (string) ($entry['name'] ?? $regionHint),
                    'region' => $regionHint,
                    'locale' => $locale,
                    'realm_type' => (string) ($entry['realmType'] ?? ''),
                    'language' => (string) ($entry['language'] ?? ''),
                    'alliance' => $gAlliance,
                    'horde' => $gHorde,
                    'total' => $gTotal,
                    'totals' => $gTotals,
                    'servers' => $gRealms,
                    'realms' => $gRealms,
                ];
                $totals['total'] += $gTotal;
                $totals['alliance'] += $gAlliance;
                $totals['horde'] += $gHorde;
                continue;
            }

            // Flat realm row (Anniversary).
            $row = [
                'name' => (string) ($entry['name'] ?? 'Unknown'),
                'slug' => strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) ($entry['name'] ?? 'unknown')) ?: 'unknown'),
                'region' => $regionHint,
                'alliance' => (int) ($entry['alliance'] ?? 0),
                'horde' => (int) ($entry['horde'] ?? 0),
                'total' => (int) ($entry['total'] ?? 0),
                'balance' => 0.5,
                'connected' => [],
                'realm_type' => (string) ($entry['realmType'] ?? ''),
                'language' => (string) ($entry['language'] ?? ''),
            ];
            if ($row['total'] <= 0) {
                $row['total'] = $row['alliance'] + $row['horde'];
            }
            $row['balance'] = $row['total'] > 0 ? round($row['alliance'] / $row['total'], 4) : 0.5;
            $flat[] = $row;
        }

        // Anniversary-style: fold flat realms into locale groups for the UI.
        if ($groups === [] && $flat !== []) {
            $byLocale = [];
            foreach ($flat as $row) {
                $loc = strtoupper((string) ($row['region'] ?? 'ALL'));
                if (!isset($byLocale[$loc])) {
                    $byLocale[$loc] = [
                        'name' => $loc,
                        'region' => $loc,
                        'locale' => $loc,
                        'alliance' => 0,
                        'horde' => 0,
                        'total' => 0,
                        'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
                        'servers' => [],
                        'realms' => [],
                    ];
                }
                $byLocale[$loc]['servers'][] = $row;
                $byLocale[$loc]['realms'][] = $row;
                $byLocale[$loc]['alliance'] += $row['alliance'];
                $byLocale[$loc]['horde'] += $row['horde'];
                $byLocale[$loc]['total'] += $row['total'];
                $byLocale[$loc]['totals']['alliance'] += $row['alliance'];
                $byLocale[$loc]['totals']['horde'] += $row['horde'];
                $byLocale[$loc]['totals']['total'] += $row['total'];
                $totals['alliance'] += $row['alliance'];
                $totals['horde'] += $row['horde'];
                $totals['total'] += $row['total'];
            }
            ksort($byLocale);
            $groups = array_values($byLocale);
        }

        usort($flat, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['name'], (string) $b['name']));

        $notice = null;
        if ($groups === [] && $flat === []) {
            $notice = 'Ironforge returned no realms for this filter.';
        }

        return [
            'game' => $game,
            'ironforge_key' => $key,
            'supported' => true,
            'has_live_counts' => true,
            'source' => 'ironforge.pro',
            'methodology' => 'Active characters from Warcraft Logs raid uploads and PvP leaderboards (same methodology as Ironforge.pro). Not a live “players online” count — alts count separately; non-logging players are missing.',
            'week' => $week,
            'as_of' => $asOf,
            'as_of_ts' => $asOfTs,
            'region' => $region,
            'notice' => $notice,
            'totals' => $totals,
            'groups' => $groups,
            'realms' => $flat,
        ];
    }

    /**
     * @param array<string,mixed> $server
     * @return array{name:string,slug:string,region:string,alliance:int,horde:int,total:int,balance:float,connected:list<string>}
     */
    private function normalizeIronforgeServer(array $server, string $regionHint): array
    {
        $vals = is_array($server['values'] ?? null) ? $server['values'] : $server;
        $alliance = (int) ($vals['Alliance'] ?? $vals['alliance'] ?? 0);
        $horde = (int) ($vals['Horde'] ?? $vals['horde'] ?? 0);
        $total = (int) ($vals['total'] ?? ($alliance + $horde));
        $name = (string) ($server['name'] ?? 'Unknown');
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?: $name);

        return [
            'name' => $name,
            'slug' => $slug,
            'region' => strtoupper($regionHint),
            'alliance' => $alliance,
            'horde' => $horde,
            'total' => $total,
            'balance' => $total > 0 ? round($alliance / $total, 4) : 0.5,
            'connected' => [],
        ];
    }

    /** @return array<string,mixed>|null */
    private function fetchIronforgeServers(string $key): ?array
    {
        $cacheFile = $this->cacheDir . '/ifp-' . $key . '.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->ttl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $url = 'https://ironforge.pro/api/servers/' . rawurlencode($key);
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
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
        if (!is_array($json)) {
            return null;
        }
        @file_put_contents($cacheFile, json_encode($json, JSON_UNESCAPED_SLASHES));
        return $json;
    }
}
