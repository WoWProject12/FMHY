<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/helpers.php';

/**
 * Realm population snapshots using Ironforge.pro’s public methodology:
 * active characters from Warcraft Logs raid uploads + PvP leaderboards.
 *
 * All armory clients are selectable. Era / MoP / Anniversary have live IFP
 * feeds. Forever’s IFP endpoint currently 500s; Retail is not published by
 * Ironforge or Blizzard as live player counts.
 */
final class PopulationService
{
    private string $cacheDir;
    private int $ttl = 3600;

    public function __construct(?string $cacheDir = null)
    {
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

    /** Games with a working Ironforge servers feed today. */
    public static function hasLiveCounts(string $game): bool
    {
        return in_array(ArmoryGames::normalize($game), ['classic', 'mop', 'anniversary'], true);
    }

    /** Ironforge timeframe key for our armory game id. */
    public static function ironforgeKey(string $game): ?string
    {
        return match (ArmoryGames::normalize($game)) {
            'classic' => 'era',
            'mop' => 'classic', // Ironforge calls MoP “classic”
            'anniversary' => 'anniversary',
            'forever' => 'forever', // endpoint exists but currently 500s upstream
            default => null, // retail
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
            $empty['notice'] = 'Retail has no public Ironforge (or Blizzard) population feed. Blizzard does not publish live player counts for Modern realms.';
            return $empty;
        }

        $raw = $this->fetchIronforgeServers($key);
        if ($raw === null) {
            if ($game === 'forever') {
                $empty['notice'] = 'Forever is listed, but Ironforge’s Forever population API is currently returning errors (HTTP 500). Era / MoP / Anniversary still have live feeds.';
            } else {
                $empty['notice'] = 'Could not load population snapshot from Ironforge right now.';
            }
            return $empty;
        }

        $asOfTs = isset($raw['date']) ? (int) floor(((int) $raw['date']) / 1000) : null;
        $groupsIn = is_array($raw['values'] ?? null) ? $raw['values'] : [];
        $groups = [];
        $realms = [];
        $totA = 0;
        $totH = 0;
        $tot = 0;

        foreach ($groupsIn as $row) {
            if (!is_array($row)) {
                continue;
            }
            $locale = strtoupper((string) ($row['locale'] ?? ''));
            if ($region !== 'ALL' && $locale !== '' && $locale !== $region) {
                continue;
            }
            $alliance = (int) ($row['alliance'] ?? 0);
            $horde = (int) ($row['horde'] ?? 0);
            $total = (int) ($row['total'] ?? ($alliance + $horde));
            $servers = [];
            $nested = is_array($row['servers'] ?? null) ? $row['servers'] : [];

            if ($nested === []) {
                // Anniversary (and some feeds) return flat realm rows with no nested servers[].
                $realm = [
                    'name' => (string) ($row['name'] ?? 'Unknown'),
                    'alliance' => $alliance,
                    'horde' => $horde,
                    'total' => $total,
                    'alliance_pct' => $total > 0 ? round(100 * $alliance / $total, 1) : 0.0,
                    'horde_pct' => $total > 0 ? round(100 * $horde / $total, 1) : 0.0,
                    'group' => (string) ($row['name'] ?? ''),
                    'locale' => $locale,
                    'realm_type' => (string) ($row['realmType'] ?? ''),
                    'language' => (string) ($row['language'] ?? ''),
                ];
                $servers[] = $realm;
                $realms[] = $realm;
            } else {
                foreach ($nested as $srv) {
                    if (!is_array($srv)) {
                        continue;
                    }
                    $vals = is_array($srv['values'] ?? null) ? $srv['values'] : [];
                    $a = (int) ($vals['Alliance'] ?? $vals['alliance'] ?? 0);
                    $h = (int) ($vals['Horde'] ?? $vals['horde'] ?? 0);
                    $t = (int) ($vals['total'] ?? ($a + $h));
                    $realm = [
                        'name' => (string) ($srv['name'] ?? 'Unknown'),
                        'alliance' => $a,
                        'horde' => $h,
                        'total' => $t,
                        'alliance_pct' => $t > 0 ? round(100 * $a / $t, 1) : 0.0,
                        'horde_pct' => $t > 0 ? round(100 * $h / $t, 1) : 0.0,
                        'group' => (string) ($row['name'] ?? ''),
                        'locale' => $locale,
                        'realm_type' => (string) ($row['realmType'] ?? ''),
                        'language' => (string) ($row['language'] ?? ''),
                    ];
                    $servers[] = $realm;
                    $realms[] = $realm;
                }
            }

            usort($servers, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
            $groups[] = [
                'name' => (string) ($row['name'] ?? 'Group'),
                'locale' => $locale,
                'realm_type' => (string) ($row['realmType'] ?? ''),
                'language' => (string) ($row['language'] ?? ''),
                'is_cluster' => !empty($row['is_cluster']),
                'guid' => (int) ($row['guid'] ?? 0),
                'alliance' => $alliance,
                'horde' => $horde,
                'total' => $total,
                'alliance_pct' => $total > 0 ? round(100 * $alliance / $total, 1) : 0.0,
                'horde_pct' => $total > 0 ? round(100 * $horde / $total, 1) : 0.0,
                'servers' => $servers,
            ];
            $totA += $alliance;
            $totH += $horde;
            $tot += $total;
        }

        usort($groups, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        usort($realms, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'game' => $game,
            'ironforge_key' => $key,
            'supported' => true,
            'has_live_counts' => self::hasLiveCounts($game),
            'source' => 'ironforge.pro',
            'methodology' => $empty['methodology'],
            'week' => isset($raw['week']) ? (int) $raw['week'] : null,
            'as_of' => $asOfTs ? gmdate('Y-m-d', $asOfTs) : null,
            'as_of_ts' => $asOfTs,
            'region' => $region,
            'notice' => null,
            'totals' => [
                'total' => $tot,
                'alliance' => $totA,
                'horde' => $totH,
            ],
            'groups' => $groups,
            'realms' => $realms,
        ];
    }

    /** @return array<string,mixed>|null */
    private function fetchIronforgeServers(string $key): ?array
    {
        $cacheFile = $this->cacheDir . '/ifp_' . $key . '.json';
        if (is_file($cacheFile)) {
            $wrap = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($wrap) && isset($wrap['expires'], $wrap['data']) && (int) $wrap['expires'] > time() && is_array($wrap['data'])) {
                return $wrap['data'];
            }
        }

        // Trailing-slash quirks: era wants slash; classic/anniversary want none.
        $candidates = match ($key) {
            'era' => ['servers/era/', 'servers/era'],
            default => ['servers/' . $key, 'servers/' . $key . '/'],
        };

        $data = null;
        foreach ($candidates as $path) {
            $data = $this->httpJson('https://ironforge.pro/api/' . $path);
            if (is_array($data) && isset($data['values'])) {
                break;
            }
            $data = null;
        }
        if ($data === null) {
            return null;
        }

        @file_put_contents($cacheFile, json_encode([
            'expires' => time() + $this->ttl,
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE));
        return $data;
    }

    /** @return array<string,mixed>|null */
    private function httpJson(string $url): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json, text/plain, */*',
                'User-Agent: HiddenArmoryPopulation/1.0',
                'Referer: https://ironforge.pro/population/',
                'Origin: https://ironforge.pro',
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code < 200 || $code >= 300) {
            return null;
        }
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : null;
    }
}
