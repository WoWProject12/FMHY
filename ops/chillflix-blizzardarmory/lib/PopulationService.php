<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/BlizzardClient.php';
require_once __DIR__ . '/WarcraftLogsClient.php';
require_once __DIR__ . '/helpers.php';

/**
 * Realm population snapshots — collected directly (not via Ironforge).
 *
 * Methodology (same idea as ironforge.pro):
 *   1) Blizzard current-season PvP ladders (when the game exposes them)
 *   2) Warcraft Logs current-tier raid rankings (V1 api_key; host varies)
 *
 * Still a sample of ladder / logging-active characters — not live online
 * counts and not the full player base.
 *
 * Forever has no public Blizzard PvP or WCL ladders, so Pop stays unavailable.
 */
final class PopulationService
{
    private string $cacheDir;
    private int $ttl = 3600;
    private ?BlizzardClient $blizzard;
    private ?WarcraftLogsClient $wcl;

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

    public function __construct(
        ?string $cacheDir = null,
        ?BlizzardClient $blizzard = null,
        ?WarcraftLogsClient $wcl = null
    ) {
        $this->blizzard = $blizzard;
        $this->wcl = $wcl;
        $this->cacheDir = $cacheDir !== null && $cacheDir !== ''
            ? rtrim($cacheDir, '/') . '/population'
            : (function_exists('ba_config')
                ? rtrim((string) ((ba_config()['cache_dir'] ?? '') ?: sys_get_temp_dir()), '/') . '/population'
                : sys_get_temp_dir() . '/population');
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }

        if ($this->wcl === null && function_exists('ba_config')) {
            $key = (string) (ba_config()['warcraftlogs_api_key'] ?? '');
            if ($key !== '') {
                $base = (string) (ba_config()['cache_dir'] ?? $this->cacheDir);
                $this->wcl = new WarcraftLogsClient($key, $base);
            }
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

    /** Games that expose Blizzard PvP season ladders. */
    public static function hasBlizzardPvp(string $game): bool
    {
        return in_array(ArmoryGames::normalize($game), ['retail', 'mop', 'anniversary'], true);
    }

    /** @deprecated kept for API compatibility; Pop no longer reads Ironforge. */
    public static function ironforgeKey(string $game): ?string
    {
        return match (ArmoryGames::normalize($game)) {
            'classic' => 'era',
            'mop' => 'classic',
            'anniversary' => 'anniversary',
            'forever' => 'forever',
            default => null,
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

        if ($game === 'forever') {
            return [
                'game' => 'forever',
                'ironforge_key' => null,
                'supported' => true,
                'has_live_counts' => false,
                'source' => 'none',
                'methodology' => 'Active characters estimated from recent competitive and raid activity.',
                'week' => null,
                'as_of' => null,
                'as_of_ts' => null,
                'region' => $region,
                'notice' => 'Forever has no public population ladders to collect from.',
                'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
                'groups' => [],
                'realms' => [],
            ];
        }

        if (self::hasLiveCounts($game)) {
            return $this->snapshotDirect($game, $region);
        }

        return [
            'game' => $game,
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => false,
            'source' => 'none',
            'methodology' => 'Active characters estimated from recent competitive and raid activity.',
            'week' => null,
            'as_of' => null,
            'as_of_ts' => null,
            'region' => $region,
            'notice' => 'No population data for this filter right now.',
            'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
            'groups' => [],
            'realms' => [],
        ];
    }

    /**
     * Direct population ≈ unique characters from:
     *   1) Blizzard current-season PvP ladders (when available for the game)
     *   2) Warcraft Logs current-tier raid rankings (host varies by game)
     *
     * @return array<string,mixed>
     */
    private function snapshotDirect(string $game, string $region): array
    {
        $hasWcl = $this->wcl !== null && $this->wcl->hasKey();
        $hasPvp = self::hasBlizzardPvp($game) && $this->blizzard !== null;
        $empty = [
            'game' => $game,
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => $hasPvp && $hasWcl ? 'blizzard-pvp+wcl' : ($hasWcl ? 'wcl' : 'blizzard-pvp'),
            'methodology' => 'Active characters estimated from recent competitive and raid activity.',
            'week' => null,
            'as_of' => null,
            'as_of_ts' => null,
            'region' => $region,
            'notice' => null,
            'totals' => ['total' => 0, 'alliance' => 0, 'horde' => 0],
            'groups' => [],
            'realms' => [],
            'parts' => ['pvp' => 0, 'wcl' => 0, 'wcl_zone' => null],
        ];

        if (!$hasPvp && !$hasWcl) {
            $empty['notice'] = 'Population is temporarily unavailable.';
            $empty['has_live_counts'] = false;
            return $empty;
        }

        $cacheFile = $this->cacheDir . '/direct-' . $game . '-' . strtolower($region) . '.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->ttl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['realms'])) {
                return $cached;
            }
        }

        $regions = $region === 'ALL' ? ['US', 'EU'] : [$region];
        $bySlug = [];
        $seenChars = [];
        $seasonId = null;
        $asOfTs = time();
        $pvpCount = 0;
        $wclCount = 0;
        $wclZone = null;
        $wclHost = null;
        $realmNames = [];

        $addChar = static function (
            array &$bySlug,
            array &$seenChars,
            array &$realmNames,
            string $name,
            string $slug,
            string $reg,
            string $faction,
            string $displayName = ''
        ): bool {
            $name = trim($name);
            $slug = strtolower(trim($slug));
            $reg = strtoupper($reg);
            if ($name === '' || $slug === '') {
                return false;
            }
            $key = strtolower($name) . '|' . $slug . '|' . $reg;
            if (isset($seenChars[$key])) {
                return false;
            }
            $seenChars[$key] = $faction;
            $bucket = $slug . '|' . $reg;
            if (!isset($bySlug[$bucket])) {
                $label = $displayName !== ''
                    ? $displayName
                    : ($realmNames[$reg][$slug] ?? ucwords(str_replace('-', ' ', $slug)));
                $bySlug[$bucket] = [
                    'slug' => $slug,
                    'name' => $label,
                    'region' => $reg,
                    'alliance' => 0,
                    'horde' => 0,
                    'total' => 0,
                ];
            }
            if ($faction === 'ALLIANCE') {
                $bySlug[$bucket]['alliance']++;
            } elseif ($faction === 'HORDE') {
                $bySlug[$bucket]['horde']++;
            }
            $bySlug[$bucket]['total']++;
            return true;
        };

        // ——— PvP half (Blizzard) ———
        if ($hasPvp) {
            foreach ($regions as $reg) {
                $regLower = strtolower($reg);
                $locale = $reg === 'EU' ? 'en_GB' : 'en_US';

                $seasonIndex = $this->blizzard->getPvpSeasonIndex($regLower, $locale, $game);
                $seasons = is_array($seasonIndex['seasons'] ?? null) ? $seasonIndex['seasons'] : [];
                $currentSeasonId = 0;
                foreach ($seasons as $s) {
                    $id = (int) ($s['id'] ?? 0);
                    if ($id > $currentSeasonId) {
                        $currentSeasonId = $id;
                    }
                }
                if (isset($seasonIndex['current_season']['id'])) {
                    $currentSeasonId = (int) $seasonIndex['current_season']['id'];
                }
                if ($currentSeasonId <= 0) {
                    continue;
                }
                $seasonId = $currentSeasonId;

                $realmNames[$reg] = $realmNames[$reg] ?? [];
                $realmIndex = $this->blizzard->getRealmIndex($game, $regLower, $locale);
                foreach (is_array($realmIndex['realms'] ?? null) ? $realmIndex['realms'] : [] as $r) {
                    if (!is_array($r)) {
                        continue;
                    }
                    $slug = strtolower((string) ($r['slug'] ?? ''));
                    if ($slug === '') {
                        continue;
                    }
                    $nameVal = $r['name']['en_US'] ?? $r['name'] ?? $slug;
                    if (is_array($nameVal)) {
                        $nameVal = $nameVal['en_US'] ?? $nameVal['en_GB'] ?? reset($nameVal) ?: $slug;
                    }
                    $realmNames[$reg][$slug] = (string) $nameVal;
                }

                $lbIndex = $this->blizzard->getPvpLeaderboardIndex($regLower, $currentSeasonId, $locale, $game);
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
                        $brackets = array_keys($available);
                    }
                }

                foreach ($brackets as $bracket) {
                    $board = $this->blizzard->getPvpLeaderboard($regLower, $currentSeasonId, $bracket, $locale, $game);
                    $entries = is_array($board['entries'] ?? null) ? $board['entries'] : [];
                    foreach ($entries as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $char = is_array($entry['character'] ?? null) ? $entry['character'] : [];
                        $name = trim((string) ($char['name'] ?? ''));
                        $slug = strtolower((string) ($char['realm']['slug'] ?? ''));
                        $faction = strtoupper((string) ($entry['faction']['type'] ?? $char['faction']['type'] ?? ''));
                        if ($addChar($bySlug, $seenChars, $realmNames, $name, $slug, $reg, $faction)) {
                            $pvpCount++;
                        }
                    }
                }
            }
        }

        // ——— Raid half (Warcraft Logs) ———
        if ($hasWcl) {
            // Retail keeps the full V1 window; classic hosts use overall boards + fewer pages.
            $wclPages = $game === 'retail' ? 20 : 10;
            $wclSnap = $this->wcl->raidActivesForGame($game, $regions, $wclPages, 0);
            $wclZone = $wclSnap['zone_name'] ?? null;
            $wclHost = $wclSnap['host'] ?? null;
            $wclCoverage = is_array($wclSnap['coverage'] ?? null) ? $wclSnap['coverage'] : [];
            foreach (is_array($wclSnap['characters'] ?? null) ? $wclSnap['characters'] : [] as $ch) {
                if (!is_array($ch)) {
                    continue;
                }
                $name = (string) ($ch['name'] ?? '');
                $slug = (string) ($ch['slug'] ?? '');
                $reg = (string) ($ch['region'] ?? '');
                $faction = (string) ($ch['faction'] ?? '');
                $server = (string) ($ch['server'] ?? '');
                if ($addChar($bySlug, $seenChars, $realmNames, $name, $slug, $reg, $faction, $server)) {
                    $wclCount++;
                }
            }
        } else {
            $wclCoverage = [];
        }

        // Classic Era WCL rankings omit faction — resolve via Blizzard character profiles.
        $factionResolved = 0;
        if ($this->blizzard !== null && $seenChars !== []) {
            $missing = 0;
            foreach ($seenChars as $fac) {
                if ($fac === '' || $fac === 'UNKNOWN') {
                    $missing++;
                }
            }
            $known = count($seenChars) - $missing;
            if ($missing > 0 && ($known / max(1, count($seenChars))) < 0.25) {
                $factionResolved = $this->enrichFactionsFromProfiles($game, $seenChars, $bySlug);
            }
        }

        if ($bySlug === []) {
            $empty['notice'] = 'Population is temporarily unavailable. Try again shortly.';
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

        $source = ($pvpCount > 0 && $wclCount > 0)
            ? 'blizzard-pvp+wcl'
            : ($wclCount > 0 ? 'wcl' : 'blizzard-pvp');

        $out = [
            'game' => $game,
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => $source,
            'methodology' => 'Active characters estimated from recent competitive and raid activity.',
            'week' => $seasonId,
            'as_of' => gmdate('c', $asOfTs),
            'as_of_ts' => $asOfTs,
            'region' => $region,
            'notice' => null,
            'totals' => $totals,
            'groups' => array_values($byRegion),
            'realms' => $realms,
            'parts' => [
                'pvp' => $pvpCount,
                'wcl' => $wclCount,
                'wcl_zone' => $wclZone,
                'wcl_host' => $wclHost,
                'wcl_coverage' => $wclCoverage,
                'faction_resolved' => $factionResolved,
            ],
        ];

        @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    /**
     * Fill missing Alliance/Horde using Blizzard character profiles (chunked + cached).
     * WCL Classic Era rankings often omit faction entirely.
     *
     * @param array<string,string> $seenChars name|slug|region => faction
     * @param array<string,array<string,mixed>> $bySlug
     */
    private function enrichFactionsFromProfiles(string $game, array &$seenChars, array &$bySlug): int
    {
        if ($this->blizzard === null) {
            return 0;
        }

        $mapFile = $this->cacheDir . '/faction-map-' . $game . '.json';
        $map = [];
        if (is_file($mapFile)) {
            $cached = json_decode((string) file_get_contents($mapFile), true);
            if (is_array($cached)) {
                $map = $cached;
            }
        }

        $resolved = 0;
        $pendingKeys = [];
        foreach ($seenChars as $key => $faction) {
            if ($faction !== '' && $faction !== 'UNKNOWN') {
                continue;
            }
            if (isset($map[$key]) && ($map[$key] === 'ALLIANCE' || $map[$key] === 'HORDE')) {
                $seenChars[$key] = $map[$key];
                $this->applyFactionToBucket($bySlug, $key, $map[$key]);
                $resolved++;
                continue;
            }
            $pendingKeys[] = $key;
        }

        if ($pendingKeys === []) {
            return $resolved;
        }

        // Chunked parallel profile lookups. ~90% hit rate; failures stay factionless.
        $chunkSize = 64;
        foreach (array_chunk($pendingKeys, $chunkSize) as $chunk) {
            $requests = [];
            $meta = [];
            foreach ($chunk as $key) {
                $parts = explode('|', $key);
                if (count($parts) !== 3) {
                    continue;
                }
                [$name, $slug, $reg] = $parts;
                $regLower = strtolower($reg);
                $locale = $regLower === 'eu' ? 'en_GB' : 'en_US';
                $path = ArmoryGames::characterPath($game, $regLower, $name, $slug);
                $ns = ArmoryGames::profileNamespace($game, $regLower);
                $requests[$key] = [
                    'region' => $regLower,
                    'path' => $path,
                    'namespace' => $ns,
                    'locale' => $locale,
                    'ttl' => 86400,
                    'timeout' => 12,
                ];
                $meta[$key] = true;
            }
            if ($requests === []) {
                continue;
            }
            $results = $this->blizzard->getMany($requests);
            foreach ($results as $key => $profile) {
                if (!is_array($profile)) {
                    $map[$key] = 'UNKNOWN';
                    continue;
                }
                $faction = strtoupper((string) ($profile['faction']['type'] ?? ''));
                if ($faction !== 'ALLIANCE' && $faction !== 'HORDE') {
                    $map[$key] = 'UNKNOWN';
                    continue;
                }
                $map[$key] = $faction;
                if (($seenChars[$key] ?? '') === '' || ($seenChars[$key] ?? '') === 'UNKNOWN') {
                    $seenChars[$key] = $faction;
                    $this->applyFactionToBucket($bySlug, $key, $faction);
                    $resolved++;
                }
            }
            unset($meta);
        }

        @file_put_contents($mapFile, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $resolved;
    }

    /** @param array<string,array<string,mixed>> $bySlug */
    private function applyFactionToBucket(array &$bySlug, string $key, string $faction): void
    {
        $parts = explode('|', $key);
        if (count($parts) !== 3) {
            return;
        }
        [, $slug, $reg] = $parts;
        $bucket = strtolower($slug) . '|' . strtoupper($reg);
        if (!isset($bySlug[$bucket])) {
            return;
        }
        if ($faction === 'ALLIANCE') {
            $bySlug[$bucket]['alliance'] = (int) $bySlug[$bucket]['alliance'] + 1;
        } elseif ($faction === 'HORDE') {
            $bySlug[$bucket]['horde'] = (int) $bySlug[$bucket]['horde'] + 1;
        }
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
        $standalone = [];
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
                    // Drop empty stubs Ironforge still lists inside clusters.
                    if ($row['total'] <= 0) {
                        continue;
                    }
                    $gRealms[] = $row;
                    $flat[] = $row;
                }
                // Skip empty clusters entirely so the UI doesn’t look like “all zeros”.
                if ($gRealms === []) {
                    continue;
                }
                usort($gRealms, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['name'], (string) $b['name']));

                $gAlliance = (int) ($entry['alliance'] ?? 0);
                $gHorde = (int) ($entry['horde'] ?? 0);
                $gTotal = (int) ($entry['total'] ?? ($gAlliance + $gHorde));
                // Prefer live sum of active realms over stale cluster rollups that include zeros.
                $sumA = 0;
                $sumH = 0;
                $sumT = 0;
                foreach ($gRealms as $r) {
                    $sumA += $r['alliance'];
                    $sumH += $r['horde'];
                    $sumT += $r['total'];
                }
                if ($sumT > 0) {
                    $gAlliance = $sumA;
                    $gHorde = $sumH;
                    $gTotal = $sumT;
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

            // Standalone realm row (Anniversary, or MoP/Era leftovers outside clusters).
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
            // Skip empty stubs Ironforge still lists.
            if ($row['total'] <= 0) {
                continue;
            }
            $row['balance'] = $row['total'] > 0 ? round($row['alliance'] / $row['total'], 4) : 0.5;
            $standalone[] = $row;
            $flat[] = $row;
        }

        // Fold standalone realms into locale groups (and into totals).
        if ($standalone !== []) {
            $byLocale = [];
            foreach ($standalone as $row) {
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
            if ($groups === []) {
                ksort($byLocale);
                $groups = array_values($byLocale);
            } else {
                foreach ($byLocale as $locGroup) {
                    $groups[] = $locGroup;
                }
            }
        }

        usort($flat, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['name'], (string) $b['name']));
        usort($groups, static fn (array $a, array $b): int => ((int) ($b['total'] ?? 0) <=> (int) ($a['total'] ?? 0)) ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        $notice = null;
        if ($groups === [] && $flat === []) {
            $notice = 'No population data for this filter right now.';
        }

        return [
            'game' => $game,
            'ironforge_key' => $key,
            'supported' => true,
            'has_live_counts' => true,
            'source' => 'population',
            'methodology' => 'Active characters estimated from recent competitive and raid activity.',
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
            if (is_array($cached) && isset($cached['values']) && is_array($cached['values'])) {
                return $cached;
            }
        }

        // Ironforge is inconsistent about trailing slashes:
        // era needs /era/ (bare /era returns 500); classic/anniversary/sod need no slash.
        $encoded = rawurlencode($key);
        $urls = [
            'https://ironforge.pro/api/servers/' . $encoded,
            'https://ironforge.pro/api/servers/' . $encoded . '/',
        ];
        if (in_array($key, ['era', 'forever'], true)) {
            $urls = array_reverse($urls);
        }

        foreach ($urls as $url) {
            $json = $this->httpGetJson($url);
            if (is_array($json) && isset($json['values']) && is_array($json['values'])) {
                @file_put_contents($cacheFile, json_encode($json, JSON_UNESCAPED_SLASHES));
                return $json;
            }
        }

        return null;
    }

    /** @return array<string,mixed>|null */
    private function httpGetJson(string $url): ?array
    {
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

        return is_array($json) ? $json : null;
    }
}
