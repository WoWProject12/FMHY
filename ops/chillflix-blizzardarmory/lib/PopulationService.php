<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/BlizzardClient.php';
require_once __DIR__ . '/WarcraftLogsClient.php';
require_once __DIR__ . '/helpers.php';

/**
 * Realm population snapshots.
 *
 * Classic (Era / MoP / Anniversary / Forever): Ironforge.pro public API —
 * WCL raid uploads + PvP leaderboards (same methodology as ironforge.pro).
 *
 * Retail: Ironforge does not publish Modern. We rebuild the same methodology:
 * Blizzard current-season PvP ladders + Warcraft Logs current-tier raid rankings
 * (V1 api_key). Still a sample of logging / ladder-active characters — not live
 * online counts and not the full player base.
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
     * Retail population ≈ unique characters from:
     *   1) Blizzard current-season PvP ladders (Ironforge PvP half)
     *   2) Warcraft Logs current-tier raid rankings (Ironforge raid half)
     *
     * @return array<string,mixed>
     */
    private function snapshotRetail(string $region): array
    {
        $hasWcl = $this->wcl !== null && $this->wcl->hasKey();
        $empty = [
            'game' => 'retail',
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => $hasWcl ? 'blizzard-pvp+wcl' : 'blizzard-pvp',
            'methodology' => $hasWcl
                ? 'Unique characters from Blizzard Retail PvP ladders + Warcraft Logs current-tier raid rankings (same Ironforge-style methodology). Still a sample of ladder/logging actives — not live “online” and not the full player base; alts count separately.'
                : 'Unique characters on Blizzard’s current Retail PvP season leaderboards (2v2, 3v3, RBG, Solo Shuffle, Blitz). Raid-logging half needs a Warcraft Logs API key.',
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

        if ($this->blizzard === null && !$hasWcl) {
            $empty['notice'] = 'Neither Blizzard nor Warcraft Logs credentials are configured for Retail population.';
            $empty['has_live_counts'] = false;
            return $empty;
        }

        $cacheFile = $this->cacheDir . '/retail-merged-' . strtolower($region) . '.json';
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $this->ttl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['realms'])) {
                return $cached;
            }
        }

        $regions = $region === 'ALL' ? ['US', 'EU'] : [$region];
        $bySlug = []; // slug|region => row
        $seenChars = []; // name|slug|region => faction
        $seasonId = null;
        $asOfTs = time();
        $pvpCount = 0;
        $wclCount = 0;
        $wclZone = null;
        $realmNames = []; // region => slug => name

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
        if ($this->blizzard !== null) {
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
                if (isset($seasonIndex['current_season']['id'])) {
                    $currentSeasonId = (int) $seasonIndex['current_season']['id'];
                }
                if ($currentSeasonId <= 0) {
                    continue;
                }
                $seasonId = $currentSeasonId;

                $realmNames[$reg] = $realmNames[$reg] ?? [];
                $realmIndex = $this->blizzard->getRealmIndex('retail', $regLower, $locale);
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
                        $brackets = array_keys($available);
                    }
                }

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
            // Max V1 window: all bosses × dps/hps × N/H/M × ≤20 pages (cached ~6h).
            $wclSnap = $this->wcl->retailRaidActives($regions, 20, 0);
            $wclZone = $wclSnap['zone_name'] ?? null;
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

        if ($bySlug === []) {
            $empty['notice'] = 'Could not load Retail population from Blizzard PvP'
                . ($hasWcl ? ' or Warcraft Logs' : '')
                . ' right now.';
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

        $notice = 'Still a sample of ladder + raid-logging actives — not total Retail players and not live online counts.';
        if ($wclCount > 0 && $wclZone) {
            $pages = (int) ($wclCoverage['pages_fetched'] ?? 0);
            $encs = (int) ($wclCoverage['encounters'] ?? 0);
            $notice = 'Merged Blizzard PvP ladders with the full WCL V1 ranking window for '
                . $wclZone
                . ' ('
                . $encs
                . ' bosses × dps/hps × N/H/M, '
                . number_format($pages)
                . ' pages; +'
                . number_format($wclCount)
                . ' new raid chars). V1 cannot list every logged report — only ranked parses. '
                . $notice;
        } elseif (!$hasWcl) {
            $notice = 'PvP-ladder sample only — configure a Warcraft Logs API key for the raid half. ' . $notice;
        }

        $out = [
            'game' => 'retail',
            'ironforge_key' => null,
            'supported' => true,
            'has_live_counts' => true,
            'source' => $source,
            'methodology' => $source === 'blizzard-pvp+wcl'
                ? 'Unique characters from Blizzard Retail PvP ladders + max Warcraft Logs V1 current-tier rankings (all bosses, dps/hps, N/H/M, ≤20 pages each). Still ranked/logging actives only — not live online and not every WCL upload.'
                : $empty['methodology'],
            'week' => $seasonId,
            'as_of' => gmdate('c', $asOfTs),
            'as_of_ts' => $asOfTs,
            'region' => $region,
            'notice' => $notice,
            'totals' => $totals,
            'groups' => array_values($byRegion),
            'realms' => $realms,
            'parts' => [
                'pvp' => $pvpCount,
                'wcl' => $wclCount,
                'wcl_zone' => $wclZone,
                'wcl_coverage' => $wclCoverage,
            ],
        ];

        @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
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
