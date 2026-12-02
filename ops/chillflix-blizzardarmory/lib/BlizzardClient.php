<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/helpers.php';

/**
 * Battle.net OAuth client-credentials + WoW profile API (Forever / Retail / Classic…).
 *
 * Forever (realmless):
 *   GET /profile/wow/character/{firstname-surname}
 *   Namespace: profile-forever-{region}
 *
 * Retail / Classic (realm + name):
 *   GET /profile/wow/character/{realmSlug}/{characterName}
 *   Namespace: profile-{region} | profile-classic1x-{region} | …
 */
final class BlizzardClient
{
    private string $clientId;
    private string $clientSecret;
    private string $cacheDir;
    private int $cacheTtl;
    private ?string $accessToken = null;

    public function __construct(array $config)
    {
        $this->clientId = (string) ($config['blizzard_client_id'] ?? '');
        $this->clientSecret = (string) ($config['blizzard_client_secret'] ?? '');
        $this->cacheDir = (string) ($config['cache_dir'] ?? sys_get_temp_dir());
        $this->cacheTtl = (int) ($config['cache_ttl_seconds'] ?? 300);
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    public function hasCredentials(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function getCharacter(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '');
    }

    public function getEquipment(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/equipment');
    }

    public function getSpecializations(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/specializations');
    }

    public function getMedia(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/character-media');
    }

    public function getPvpSummary(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/pvp-summary');
    }

    public function getStatistics(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/statistics');
    }

    public function getProfessions(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/professions');
    }

    public function getReputations(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/reputations');
    }

    public function getCollectionsPets(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        $pets = $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/collections/pets');
        if ($pets !== null) {
            return $pets;
        }
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/collections');
    }

    public function getCollectionsMounts(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/collections/mounts');
    }

    public function getCollectionsToys(string $game, string $region, string $nameOrSlug, string $locale, string $realm = ''): ?array
    {
        return $this->profileGet($game, $region, $nameOrSlug, $locale, $realm, '/collections/toys');
    }

    /**
     * Fetch all secondary character profile resources in one parallel round-trip.
     *
     * @return array{
     *   equipment:array,specializations:array,media:array,pvp:array,statistics:array,
     *   professions:array,reputations:array,pets:array,mounts:array,toys:array
     * }
     */
    public function getCharacterExtras(
        string $game,
        string $region,
        string $nameOrSlug,
        string $locale,
        string $realm = ''
    ): array {
        $bundle = $this->getCharacterBundle($game, $region, $nameOrSlug, $locale, $realm);
        unset($bundle['profile']);
        return $bundle;
    }

    /**
     * Profile + extras in a single parallel Battle.net round-trip (faster cold loads).
     *
     * @return array{
     *   profile:?array,equipment:array,specializations:array,media:array,pvp:array,statistics:array,
     *   professions:array,reputations:array,pets:array,mounts:array,toys:array
     * }
     */
    public function getCharacterBundle(
        string $game,
        string $region,
        string $nameOrSlug,
        string $locale,
        string $realm = ''
    ): array {
        $region = ba_region($region);
        $game = ArmoryGames::normalize($game);
        $base = ArmoryGames::characterPath($game, $region, $nameOrSlug, $realm);
        $ns = ArmoryGames::profileNamespace($game, $region);
        $ttl = max($this->cacheTtl, 600);

        $requests = [
            'profile' => ['region' => $region, 'path' => $base, 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'equipment' => ['region' => $region, 'path' => $base . '/equipment', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'specializations' => ['region' => $region, 'path' => $base . '/specializations', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'media' => ['region' => $region, 'path' => $base . '/character-media', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'appearance' => ['region' => $region, 'path' => $base . '/appearance', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'pvp' => ['region' => $region, 'path' => $base . '/pvp-summary', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'statistics' => ['region' => $region, 'path' => $base . '/statistics', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'professions' => ['region' => $region, 'path' => $base . '/professions', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'reputations' => ['region' => $region, 'path' => $base . '/reputations', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'pets' => ['region' => $region, 'path' => $base . '/collections/pets', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'mounts' => ['region' => $region, 'path' => $base . '/collections/mounts', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
            'toys' => ['region' => $region, 'path' => $base . '/collections/toys', 'namespace' => $ns, 'locale' => $locale, 'ttl' => $ttl],
        ];

        $out = $this->getMany($requests);
        if (($out['pets'] ?? null) === null) {
            $fallback = $this->get($region, $base . '/collections', $ns, $locale, $ttl);
            $out['pets'] = $fallback;
        }

        $profile = is_array($out['profile'] ?? null) ? $out['profile'] : null;
        if ($profile !== null && empty($profile['id'])) {
            $profile = null;
        }

        return [
            'profile' => $profile,
            'equipment' => is_array($out['equipment'] ?? null) ? $out['equipment'] : [],
            'specializations' => is_array($out['specializations'] ?? null) ? $out['specializations'] : [],
            'media' => is_array($out['media'] ?? null) ? $out['media'] : [],
            'appearance' => is_array($out['appearance'] ?? null) ? $out['appearance'] : [],
            'pvp' => is_array($out['pvp'] ?? null) ? $out['pvp'] : [],
            'statistics' => is_array($out['statistics'] ?? null) ? $out['statistics'] : [],
            'professions' => is_array($out['professions'] ?? null) ? $out['professions'] : [],
            'reputations' => is_array($out['reputations'] ?? null) ? $out['reputations'] : [],
            'pets' => is_array($out['pets'] ?? null) ? $out['pets'] : [],
            'mounts' => is_array($out['mounts'] ?? null) ? $out['mounts'] : [],
            'toys' => is_array($out['toys'] ?? null) ? $out['toys'] : [],
        ];
    }

    /**
     * Prefetch static item / media documents so later getItem / getItemMedia hit disk cache.
     *
     * @param list<int> $itemIds
     */
    public function prefetchItems(string $game, string $region, array $itemIds, string $locale): void
    {
        $region = ba_region($region);
        $game = ArmoryGames::normalize($game);
        $ns = ArmoryGames::staticNamespace($game, $region);
        $ttl = max($this->cacheTtl, 86400);
        $requests = [];
        foreach ($itemIds as $itemId) {
            $itemId = (int) $itemId;
            if ($itemId <= 0) {
                continue;
            }
            $requests['item_' . $itemId] = [
                'region' => $region,
                'path' => "/data/wow/item/{$itemId}",
                'namespace' => $ns,
                'locale' => $locale,
                'ttl' => $ttl,
            ];
            $requests['media_' . $itemId] = [
                'region' => $region,
                'path' => "/data/wow/media/item/{$itemId}",
                'namespace' => $ns,
                'locale' => $locale,
                'ttl' => $ttl,
            ];
        }
        if ($requests !== []) {
            $this->getMany($requests);
        }
    }

    /**
     * Parallel Blizzard GETs. Keys are preserved; missing/failed entries are null.
     *
     * @param array<string, array{region:string,path:string,namespace:string,locale:string,ttl?:int,timeout?:int}> $requests
     * @return array<string, ?array>
     */
    public function getMany(array $requests): array
    {
        $results = [];
        $pending = [];

        foreach ($requests as $key => $req) {
            if (!is_array($req)) {
                $results[$key] = null;
                continue;
            }
            $region = ba_region((string) ($req['region'] ?? 'eu'));
            $path = (string) ($req['path'] ?? '');
            $namespace = (string) ($req['namespace'] ?? '');
            $locale = (string) ($req['locale'] ?? 'en_US');
            $ttl = isset($req['ttl']) ? (int) $req['ttl'] : null;
            $timeout = isset($req['timeout']) ? max(4, min(90, (int) $req['timeout'])) : 10;
            if ($path === '' || $namespace === '') {
                $results[$key] = null;
                continue;
            }

            $cacheKey = $this->cacheKey($region, $path, $namespace, $locale);
            $lookup = $this->cacheLookup($cacheKey);
            if ($lookup['hit']) {
                $results[$key] = is_array($lookup['data']) ? $lookup['data'] : null;
                continue;
            }

            $token = $this->token($region);
            if ($token === null) {
                $results[$key] = null;
                continue;
            }

            $host = $this->apiHost($region);
            $qs = http_build_query([
                'namespace' => $namespace,
                'locale' => $locale,
            ]);
            $pending[$key] = [
                'url' => "https://{$host}{$path}?{$qs}",
                'token' => $token,
                'cache_key' => $cacheKey,
                'ttl' => $ttl,
                'timeout' => $timeout,
            ];
        }

        if ($pending === []) {
            return $results;
        }

        if (!function_exists('curl_multi_init')) {
            foreach ($pending as $key => $job) {
                $raw = $this->http('GET', $job['url'], [
                    'Authorization: Bearer ' . $job['token'],
                    'Accept: application/json',
                ], null, (int) $job['timeout']);
                $results[$key] = $this->storeHttpJson($job['cache_key'], $raw, $job['ttl']);
            }
            return $results;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($pending as $key => $job) {
            $ch = curl_init($job['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $job['token'],
                    'Accept: application/json',
                ],
                CURLOPT_TIMEOUT => (int) $job['timeout'],
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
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
            $raw = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($code < 200 || $code >= 300 || !is_string($raw) || $raw === '') {
                $this->cacheSet($pending[$key]['cache_key'], null, 60);
                $results[$key] = null;
                continue;
            }
            $results[$key] = $this->storeHttpJson($pending[$key]['cache_key'], $raw, $pending[$key]['ttl']);
        }
        curl_multi_close($mh);

        return $results;
    }

    public function getToy(string $game, string $region, int $toyId, string $locale): ?array
    {
        if ($toyId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/toy/{$toyId}", $ns, $locale);
    }

    public function getItemMedia(string $game, string $region, int $itemId, string $locale): ?array
    {
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/media/item/{$itemId}", $ns, $locale);
    }

    public function getItem(string $game, string $region, int $itemId, string $locale): ?array
    {
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/item/{$itemId}", $ns, $locale);
    }

    public function getConnectedRealmIndex(string $game, string $region, string $locale): ?array
    {
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get($region, '/data/wow/connected-realm/index', $ns, $locale, 86400, 20);
    }

    public function getRealmIndex(string $game, string $region, string $locale): ?array
    {
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get($region, '/data/wow/realm/index', $ns, $locale, 86400, 30);
    }

    public function getPvpSeasonIndex(string $region, string $locale, string $game = 'retail'): ?array
    {
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get($region, '/data/wow/pvp-season/index', $ns, $locale, 3600, 20);
    }

    public function getPvpLeaderboardIndex(string $region, int $seasonId, string $locale, string $game = 'retail'): ?array
    {
        if ($seasonId <= 0) {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get(
            $region,
            '/data/wow/pvp-season/' . $seasonId . '/pvp-leaderboard/index',
            $ns,
            $locale,
            1800,
            20
        );
    }

    public function getPvpLeaderboard(string $region, int $seasonId, string $bracket, string $locale, string $game = 'retail'): ?array
    {
        if ($seasonId <= 0 || $bracket === '') {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get(
            $region,
            '/data/wow/pvp-season/' . $seasonId . '/pvp-leaderboard/' . rawurlencode($bracket),
            $ns,
            $locale,
            1800,
            45
        );
    }

    public function getConnectedRealm(string $game, string $region, int $connectedRealmId, string $locale): ?array
    {
        if ($connectedRealmId <= 0) {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get(
            $region,
            '/data/wow/connected-realm/' . $connectedRealmId,
            $ns,
            $locale,
            86400,
            20
        );
    }

    public function getAuctionHousesIndex(string $game, string $region, int $connectedRealmId, string $locale): ?array
    {
        if ($connectedRealmId <= 0) {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get(
            $region,
            '/data/wow/connected-realm/' . $connectedRealmId . '/auctions/index',
            $ns,
            $locale,
            3600,
            20
        );
    }

    public function getAuctions(
        string $game,
        string $region,
        int $connectedRealmId,
        string $locale,
        ?int $auctionHouseId = null
    ): ?array {
        if ($connectedRealmId <= 0) {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        $path = '/data/wow/connected-realm/' . $connectedRealmId . '/auctions';
        if ($auctionHouseId !== null && $auctionHouseId > 0) {
            $path .= '/' . $auctionHouseId;
        }
        // AH payloads are large; cache ~15m (Blizzard refreshes about hourly).
        return $this->get($region, $path, $ns, $locale, 900, 45);
    }

    public function getCommodities(string $game, string $region, string $locale): ?array
    {
        if (!ArmoryGames::hasCommodities($game)) {
            return null;
        }
        $ns = ArmoryGames::dynamicNamespace($game, $region);
        return $this->get($region, '/data/wow/auctions/commodities', $ns, $locale, 900, 60);
    }

    public function getMount(string $game, string $region, int $mountId, string $locale): ?array
    {
        if ($mountId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/mount/{$mountId}", $ns, $locale);
    }

    public function getPetMedia(string $game, string $region, int $speciesId, string $locale): ?array
    {
        if ($speciesId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/media/pet/{$speciesId}", $ns, $locale);
    }

    public function getProfessionMedia(string $game, string $region, int $professionId, string $locale): ?array
    {
        if ($professionId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/media/profession/{$professionId}", $ns, $locale);
    }

    public function getTalentTree(string $game, string $region, int $treeId, int $specId, string $locale): ?array
    {
        if ($treeId <= 0 || $specId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get(
            $region,
            "/data/wow/talent-tree/{$treeId}/playable-specialization/{$specId}",
            $ns,
            $locale
        );
    }

    public function getSpellMedia(string $game, string $region, int $spellId, string $locale): ?array
    {
        if ($spellId <= 0) {
            return null;
        }
        $ns = ArmoryGames::staticNamespace($game, $region);
        return $this->get($region, "/data/wow/media/spell/{$spellId}", $ns, $locale);
    }

    /** @deprecated Use getCharacter('forever', …) */
    public function getForeverCharacter(string $region, string $slug, string $locale): ?array
    {
        return $this->getCharacter('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverEquipment(string $region, string $slug, string $locale): ?array
    {
        return $this->getEquipment('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverSpecializations(string $region, string $slug, string $locale): ?array
    {
        return $this->getSpecializations('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverMedia(string $region, string $slug, string $locale): ?array
    {
        return $this->getMedia('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverPvpSummary(string $region, string $slug, string $locale): ?array
    {
        return $this->getPvpSummary('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverStatistics(string $region, string $slug, string $locale): ?array
    {
        return $this->getStatistics('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverProfessions(string $region, string $slug, string $locale): ?array
    {
        return $this->getProfessions('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverReputations(string $region, string $slug, string $locale): ?array
    {
        return $this->getReputations('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverCollectionsPets(string $region, string $slug, string $locale): ?array
    {
        return $this->getCollectionsPets('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverCollectionsMounts(string $region, string $slug, string $locale): ?array
    {
        return $this->getCollectionsMounts('forever', $region, $slug, $locale);
    }

    /** @deprecated */
    public function getForeverCollectionsToys(string $region, string $slug, string $locale): ?array
    {
        return $this->getCollectionsToys('forever', $region, $slug, $locale);
    }

    private function profileGet(
        string $game,
        string $region,
        string $nameOrSlug,
        string $locale,
        string $realm,
        string $suffix
    ): ?array {
        $region = ba_region($region);
        $game = ArmoryGames::normalize($game);
        $path = ArmoryGames::characterPath($game, $region, $nameOrSlug, $realm) . $suffix;
        $ns = ArmoryGames::profileNamespace($game, $region);
        return $this->get($region, $path, $ns, $locale);
    }

    private function get(
        string $region,
        string $path,
        string $namespace,
        string $locale,
        ?int $ttl = null,
        int $timeout = 10
    ): ?array {
        $token = $this->token($region);
        if ($token === null) {
            return null;
        }

        $cacheKey = $this->cacheKey($region, $path, $namespace, $locale);
        $lookup = $this->cacheLookup($cacheKey);
        if ($lookup['hit']) {
            return is_array($lookup['data']) ? $lookup['data'] : null;
        }

        $host = $this->apiHost($region);
        $qs = http_build_query([
            'namespace' => $namespace,
            'locale' => $locale,
        ]);
        $url = "https://{$host}{$path}?{$qs}";

        $raw = $this->http('GET', $url, [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ], null, $timeout);
        return $this->storeHttpJson($cacheKey, $raw, $ttl);
    }

    private function cacheKey(string $region, string $path, string $namespace, string $locale): string
    {
        return 'get_' . md5($region . $path . $namespace . $locale);
    }

    private function storeHttpJson(string $cacheKey, ?string $raw, ?int $ttl = null): ?array
    {
        if ($raw === null || $raw === '') {
            // Brief negative cache so missing pets/toys/media don't re-hit every request.
            $this->cacheSet($cacheKey, null, 60);
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->cacheSet($cacheKey, null, 60);
            return null;
        }
        $this->cacheSet($cacheKey, $data, $ttl);
        return $data;
    }

    private function token(string $region): ?string
    {
        if (!$this->hasCredentials()) {
            return null;
        }
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $cacheKey = 'token_' . $region;
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached) && isset($cached['access_token'])) {
            $this->accessToken = (string) $cached['access_token'];
            return $this->accessToken;
        }

        $oauthHost = $this->oauthHost($region);
        $url = "https://{$oauthHost}/oauth/token";
        $auth = base64_encode($this->clientId . ':' . $this->clientSecret);
        $raw = $this->http('POST', $url, [
            'Authorization: Basic ' . $auth,
            'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');

        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['access_token'])) {
            return null;
        }
        $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        $this->cacheSet($cacheKey, $data, $ttl);
        $this->accessToken = (string) $data['access_token'];
        return $this->accessToken;
    }

    private function apiHost(string $region): string
    {
        return match (strtolower($region)) {
            'kr' => 'kr.api.blizzard.com',
            'tw' => 'tw.api.blizzard.com',
            'us' => 'us.api.blizzard.com',
            default => 'eu.api.blizzard.com',
        };
    }

    private function oauthHost(string $region): string
    {
        return 'oauth.battle.net';
    }

    private function http(
        string $method,
        string $url,
        array $headers,
        ?string $body = null,
        int $timeout = 10
    ): ?string {
        $timeout = max(4, min(90, $timeout));
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $out = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($out === false || $code < 200 || $code >= 300) {
                return null;
            }
            return (string) $out;
        }

        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ];
        if ($body !== null) {
            $opts['http']['content'] = $body;
        }
        $out = @file_get_contents($url, false, stream_context_create($opts));
        if ($out === false) {
            return null;
        }
        return $out;
    }

    /** @return array{hit:bool,data:mixed} */
    private function cacheLookup(string $key): array
    {
        $file = $this->cacheDir . '/' . $key . '.json';
        if (!is_file($file)) {
            return ['hit' => false, 'data' => null];
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return ['hit' => false, 'data' => null];
        }
        $wrap = json_decode($raw, true);
        if (!is_array($wrap) || !array_key_exists('data', $wrap) || !isset($wrap['expires'])) {
            return ['hit' => false, 'data' => null];
        }
        if ((int) $wrap['expires'] < time()) {
            @unlink($file);
            return ['hit' => false, 'data' => null];
        }
        return ['hit' => true, 'data' => $wrap['data']];
    }

    private function cacheGet(string $key): mixed
    {
        $lookup = $this->cacheLookup($key);
        return $lookup['hit'] ? $lookup['data'] : null;
    }

    private function cacheSet(string $key, mixed $data, ?int $ttl = null): void
    {
        $ttl ??= $this->cacheTtl;
        $file = $this->cacheDir . '/' . $key . '.json';
        @file_put_contents($file, json_encode([
            'expires' => time() + max(1, $ttl),
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE));
    }
}
