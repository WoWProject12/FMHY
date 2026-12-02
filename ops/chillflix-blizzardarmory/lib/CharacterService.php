<?php
declare(strict_types=1);

require_once __DIR__ . '/BlizzardClient.php';
require_once __DIR__ . '/IconService.php';
require_once __DIR__ . '/DisplayIdService.php';
require_once __DIR__ . '/ModelOptions.php';
require_once __DIR__ . '/helpers.php';

final class CharacterService
{
    private BlizzardClient $client;
    private IconService $icons;
    private DisplayIdService $displays;
    private string $mockDir;

    public function __construct(
        BlizzardClient $client,
        ?IconService $icons = null,
        ?DisplayIdService $displays = null
    ) {
        $this->client = $client;
        $this->icons = $icons ?? new IconService();
        $this->displays = $displays ?? new DisplayIdService();
        $this->mockDir = dirname(__DIR__) . '/data/mock';
    }

    /**
     * @return array{character: array, source: string, error: ?string}
     */
    public function load(
        string $region,
        string $slug,
        string $locale,
        string $game = 'forever',
        string $realm = ''
    ): array {
        $region = ba_region($region);
        $game = ArmoryGames::normalize($game);
        $gameMeta = ArmoryGames::get($game) ?? ArmoryGames::get('forever');
        $requiresRealm = ArmoryGames::requiresRealm($game);

        if ($requiresRealm) {
            $realm = ba_realm_slug($realm);
            $slug = ba_character_name($slug);
            if ($realm === '' || $slug === '') {
                return [
                    'character' => [],
                    'source' => 'none',
                    'error' => 'Realm and character name are required for ' . ($gameMeta['label'] ?? $game) . '.',
                ];
            }
        } else {
            $slug = ba_character_slug($slug);
            $realm = '';
        }

        if ($this->client->hasCredentials()) {
            $cached = $this->readCharacterCache($game, $region, $slug, $locale, $realm);
            if ($cached !== null) {
                // Only re-hit Wowhead when the cached paperdoll is missing display IDs.
                if ($this->needsModelDisplayRefresh($cached['character'])) {
                    $cached['character'] = $this->refreshModelDisplays($cached['character']);
                    $this->writeCharacterCache($game, $region, $slug, $locale, $realm, $cached);
                }
                return $cached;
            }

            $live = $this->loadLive($game, $region, $slug, $locale, $realm);
            if ($live !== null) {
                $result = ['character' => $this->withIcons($live), 'source' => 'blizzard', 'error' => null];
                $this->writeCharacterCache($game, $region, $slug, $locale, $realm, $result);
                return $result;
            }
            if ($game === 'forever') {
                $mock = $this->loadMock($region, $slug);
                if ($mock !== null) {
                    $mock['game'] = 'forever';
                    return [
                        'character' => $this->withIcons($mock),
                        'source' => 'mock',
                        'error' => 'Live Forever API returned no character; showing sample data.',
                    ];
                }
            }
            $hint = $requiresRealm
                ? 'Character not found. Check region, realm slug, and character name.'
                : 'Character not found on Forever profile API. Characters appear from level 10 after logging out of the game.';
            return [
                'character' => [],
                'source' => 'none',
                'error' => $hint,
            ];
        }

        if ($game === 'forever') {
            $mock = $this->loadMock($region, $slug);
            if ($mock !== null) {
                $mock['game'] = 'forever';
                return [
                    'character' => $this->withIcons($mock),
                    'source' => 'mock',
                    'error' => null,
                ];
            }

            $demo = $this->loadMock('eu', 'endora-ftw');
            if ($demo !== null) {
                $demo['name'] = ba_display_name_from_slug($slug);
                $demo['slug'] = $slug;
                $demo['region'] = strtoupper($region);
                $demo['game'] = 'forever';
                return [
                    'character' => $this->withIcons($demo),
                    'source' => 'mock',
                    'error' => 'No Battle.net API credentials configured — showing sample Forever gear. Add BLIZZARD_CLIENT_ID / BLIZZARD_CLIENT_SECRET for live data.',
                ];
            }
        }

        return [
            'character' => [],
            'source' => 'none',
            'error' => 'No Battle.net API credentials configured for ' . ($gameMeta['label'] ?? $game) . '.',
        ];
    }

    private function withIcons(array $character): array
    {
        $game = ArmoryGames::normalize((string) ($character['game'] ?? 'forever'));
        if (!empty($character['equipment']) && is_array($character['equipment'])) {
            $character['equipment'] = $this->icons->enrichItems($character['equipment']);
            $character['equipment'] = $this->enrichEquipmentDisplays($character['equipment'], $game);
            $hasTransmog = false;
            foreach ($character['equipment'] as $eq) {
                if (!empty($eq['has_transmog'])) {
                    $hasTransmog = true;
                    break;
                }
            }
            $character['has_transmog'] = $hasTransmog;
        } else {
            $character['has_transmog'] = false;
        }

        // Resolve local media fallbacks to absolute app URLs
        if (!empty($character['media_local']) && is_array($character['media_local'])) {
            foreach ($character['media_local'] as $k => $path) {
                if (is_string($path) && str_starts_with($path, '/assets/')) {
                    $character['media_local'][$k] = ba_url($path);
                }
            }
        }
        $render = (string) ($character['render'] ?? '');
        if ($render !== '' && str_starts_with($render, '/assets/')) {
            $character['render'] = ba_url($render);
        }

        foreach (['pets', 'mounts', 'toys'] as $collectionKey) {
            if (empty($character[$collectionKey]) || !is_array($character[$collectionKey])) {
                continue;
            }
            foreach ($character[$collectionKey] as $i => $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (['icon', 'image'] as $field) {
                    $val = (string) ($row[$field] ?? '');
                    if ($val === '') {
                        continue;
                    }
                    if (str_starts_with($val, '/assets/')) {
                        $character[$collectionKey][$i][$field] = ba_url($val);
                    } else {
                        $character[$collectionKey][$i][$field] = ba_cached_media_url($val);
                    }
                }
            }
        }
        if (!empty($character['equipment']) && is_array($character['equipment'])) {
            foreach ($character['equipment'] as $i => $eq) {
                if (!is_array($eq)) {
                    continue;
                }
                foreach (['icon_url', 'icon'] as $field) {
                    $val = (string) ($eq[$field] ?? '');
                    if ($val !== '' && str_starts_with($val, 'http')) {
                        $character['equipment'][$i][$field] = ba_cached_media_url($val);
                    }
                }
            }
        }
        foreach (['portrait', 'render'] as $field) {
            $val = (string) ($character[$field] ?? '');
            if ($val !== '' && str_starts_with($val, 'http')) {
                $character[$field] = ba_cached_media_url($val);
            }
        }
        if (!empty($character['media']) && is_array($character['media'])) {
            foreach ($character['media'] as $k => $val) {
                if (is_string($val) && str_starts_with($val, 'http')) {
                    $character['media'][$k] = ba_cached_media_url($val);
                }
            }
        }
        // Talent trees, professions, reputations, and any nested media still on CDN.
        foreach (['specializations', 'professions', 'reputations', 'stats', 'stats_overview'] as $treeKey) {
            if (!empty($character[$treeKey]) && is_array($character[$treeKey])) {
                $character[$treeKey] = ba_rewrite_cached_media_tree($character[$treeKey]);
            }
        }

        $character['model_transmog'] = ModelOptions::fromCharacter($character, 'transmog');
        $character['model_real'] = ModelOptions::fromCharacter($character, 'real');
        // Default paperdoll appearance: transmog when present, otherwise real gear.
        $character['model'] = !empty($character['has_transmog'])
            ? $character['model_transmog']
            : $character['model_real'];
        $character['appearance_mode'] = !empty($character['has_transmog']) ? 'transmog' : 'real';
        // Optional WebGL; Blizzard CDN renders are the reliable 1:1 portrait
        $character['preview_3d'] = array_key_exists('preview_3d', $character)
            ? (bool) $character['preview_3d']
            : true;
        return $character;
    }

    /**
     * @param array<string,mixed> $character
     */
    private function needsModelDisplayRefresh(array $character): bool
    {
        $equipment = $character['equipment'] ?? null;
        if (!is_array($equipment) || $equipment === []) {
            return false;
        }
        foreach ($equipment as $eq) {
            if (!is_array($eq)) {
                continue;
            }
            $itemId = (int) ($eq['id'] ?? 0);
            if ($itemId <= 0) {
                continue;
            }
            if ((int) ($eq['display_id_real'] ?? 0) <= 0 && (int) ($eq['display_id'] ?? 0) <= 0) {
                return true;
            }
        }
        // Model payloads missing while gear exists → rebuild once.
        if (empty($character['model']) || empty($character['model_real'])) {
            return true;
        }
        return false;
    }

    private function refreshModelDisplays(array $character): array
    {
        $game = ArmoryGames::normalize((string) ($character['game'] ?? 'forever'));
        if (empty($character['equipment']) || !is_array($character['equipment'])) {
            return $character;
        }
        $character['equipment'] = $this->enrichEquipmentDisplays($character['equipment'], $game);
        $hasTransmog = false;
        foreach ($character['equipment'] as $eq) {
            if (is_array($eq) && !empty($eq['has_transmog'])) {
                $hasTransmog = true;
                break;
            }
        }
        $character['has_transmog'] = $hasTransmog;
        $character['model_transmog'] = ModelOptions::fromCharacter($character, 'transmog');
        $character['model_real'] = ModelOptions::fromCharacter($character, 'real');
        $character['model'] = $hasTransmog ? $character['model_transmog'] : $character['model_real'];
        $character['appearance_mode'] = $hasTransmog ? 'transmog' : 'real';
        return $character;
    }

    /**
     * Resolve real + transmog model display IDs for every equipped item.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function enrichEquipmentDisplays(array $items, string $game): array
    {
        $ids = [];
        foreach ($items as $item) {
            $itemId = (int) ($item['id'] ?? 0);
            $mogId = (int) ($item['transmog_item_id'] ?? 0);
            if ($itemId > 0) {
                $ids[$itemId] = true;
            }
            if ($mogId > 0) {
                $ids[$mogId] = true;
            }
        }
        $resolved = $ids !== []
            ? $this->displays->prefetch(array_keys($ids), $game)
            : [];

        foreach ($items as &$item) {
            $itemId = (int) ($item['id'] ?? 0);
            $mogId = (int) ($item['transmog_item_id'] ?? 0);
            $real = array_key_exists($itemId, $resolved)
                ? $resolved[$itemId]
                : $this->displays->displayId($itemId, $game);
            $mog = null;
            if ($mogId > 0) {
                $mog = array_key_exists($mogId, $resolved)
                    ? $resolved[$mogId]
                    : $this->displays->displayId($mogId, $game);
            }
            // Hidden transmog (display 0 / unresolved) must fall back to real gear.
            if ($mog === null && !empty($item['display_id'])) {
                $existing = (int) $item['display_id'];
                if ($existing > 0) {
                    $mog = $existing;
                }
            }
            $item['display_id_real'] = $real ?? 0;
            $item['display_id_mog'] = ($mog !== null && $mog > 0) ? $mog : ($real ?? 0);
            // Active display defaults to transmog appearance when available.
            $item['display_id'] = $item['display_id_mog'] > 0
                ? $item['display_id_mog']
                : $item['display_id_real'];
            $item['has_transmog'] = $mogId > 0
                && $item['display_id_mog'] > 0
                && $item['display_id_mog'] !== $item['display_id_real'];
        }
        unset($item);
        return $items;
    }

    private function loadLive(
        string $game,
        string $region,
        string $slug,
        string $locale,
        string $realm = ''
    ): ?array {
        // Profile + equipment/media/collections in one parallel Battle.net round-trip.
        $bundle = $this->client->getCharacterBundle($game, $region, $slug, $locale, $realm);
        $profile = $bundle['profile'];
        if ($profile === null || empty($profile['id'])) {
            return null;
        }

        $equipment = $bundle['equipment'];
        $specs = $bundle['specializations'];
        $media = $bundle['media'];
        $appearance = $bundle['appearance'] ?? [];
        $pvp = $bundle['pvp'];
        $statistics = $bundle['statistics'];
        $professions = $bundle['professions'];
        $reputations = $bundle['reputations'];
        $collections = $bundle['pets'];
        $mountsRaw = $bundle['mounts'];
        $toysRaw = $bundle['toys'];

        // Warm item + media docs in parallel before normalize walks gear one-by-one.
        $itemIds = [];
        foreach ($equipment['equipped_items'] ?? [] as $eq) {
            if (!is_array($eq)) {
                continue;
            }
            $itemId = (int) ($eq['item']['id'] ?? 0);
            if ($itemId > 0) {
                $itemIds[$itemId] = true;
            }
            $mogId = (int) ($eq['transmog']['item']['id'] ?? 0);
            if ($mogId > 0) {
                $itemIds[$mogId] = true;
            }
        }
        // Wowhead display IDs first (often the slow cold piece), then Blizzard item docs.
        if ($itemIds !== []) {
            $ids = array_keys($itemIds);
            $this->displays->prefetch($ids, $game);
            $this->client->prefetchItems($game, $region, $ids, $locale);
        }

        $character = $this->normalize(
            $game,
            $region,
            $slug,
            $locale,
            $realm,
            $profile,
            $equipment,
            $specs,
            $media,
            $pvp,
            $statistics,
            $professions,
            $reputations,
            $collections,
            $mountsRaw,
            $toysRaw,
            is_array($appearance) ? $appearance : []
        );

        // Forever collections/reputation endpoints are still sparse — keep Endora demo
        // pets/reps/mounts from mock so Collections + Reputation tabs match the reference dump.
        if ($game === 'forever') {
            $mock = $this->loadMock($region, $slug);
            if ($mock !== null) {
                if (($character['pets'] ?? []) === [] && !empty($mock['pets'])) {
                    $character['pets'] = $mock['pets'];
                    $character['pets_collected'] = (int) ($mock['pets_collected'] ?? count($mock['pets']));
                }
                if (($character['mounts'] ?? []) === [] && !empty($mock['mounts'])) {
                    $character['mounts'] = $mock['mounts'];
                    $character['mounts_collected'] = (int) ($mock['mounts_collected'] ?? count($mock['mounts']));
                }
                if (!empty($mock['reputations'])) {
                    $character['reputations'] = $this->mergeReputations(
                        is_array($character['reputations'] ?? null) ? $character['reputations'] : [],
                        $mock['reputations']
                    );
                }
            }
        }

        return $character;
    }

    /**
     * Forever profile API often returns only progressed factions. Merge those
     * values onto the fuller mock/default panel so the Reputation tab matches
     * the in-game list instead of a tiny subset.
     *
     * @param list<array{name?:string,factions?:list<array<string,mixed>>}> $primary
     * @param list<array{name?:string,factions?:list<array<string,mixed>>}> $fallback
     * @return list<array{name:string,factions:list<array<string,mixed>>}>
     */
    private function mergeReputations(array $primary, array $fallback): array
    {
        $primaryCount = 0;
        $byName = [];
        foreach ($primary as $cat) {
            foreach ($cat['factions'] ?? [] as $fac) {
                if (!is_array($fac)) {
                    continue;
                }
                $name = (string) ($fac['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $byName[$name] = $fac;
                $primaryCount++;
            }
        }

        $fallbackCount = 0;
        foreach ($fallback as $cat) {
            $fallbackCount += count($cat['factions'] ?? []);
        }

        if ($fallbackCount === 0) {
            return $primary;
        }
        if ($primaryCount === 0 || $fallbackCount > $primaryCount) {
            $merged = [];
            foreach ($fallback as $cat) {
                $factions = [];
                foreach ($cat['factions'] ?? [] as $fac) {
                    if (!is_array($fac)) {
                        continue;
                    }
                    $name = (string) ($fac['name'] ?? '');
                    if ($name !== '' && isset($byName[$name])) {
                        $factions[] = $byName[$name];
                    } else {
                        $factions[] = $fac;
                    }
                }
                if ($factions !== []) {
                    $merged[] = [
                        'name' => (string) ($cat['name'] ?? 'Factions'),
                        'factions' => $factions,
                    ];
                }
            }
            return $merged;
        }

        return $primary;
    }

    private function loadMock(string $region, string $slug): ?array
    {
        $path = $this->mockDir . '/' . strtolower($region) . '-' . $slug . '.json';
        if (!is_file($path)) {
            // Also try slug-only demo
            $path = $this->mockDir . '/' . $slug . '.json';
        }
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Short-lived assembled profile cache — repeat views / appearance toggles skip Blizzard rebuild.
     *
     * @return array{character:array,source:string,error:?string}|null
     */
    private function readCharacterCache(
        string $game,
        string $region,
        string $slug,
        string $locale,
        string $realm
    ): ?array {
        $file = $this->characterCacheFile($game, $region, $slug, $locale, $realm);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $wrap = json_decode($raw, true);
        if (!is_array($wrap) || (int) ($wrap['expires'] ?? 0) < time()) {
            @unlink($file);
            return null;
        }
        $payload = $wrap['data'] ?? null;
        if (!is_array($payload) || empty($payload['character']) || !is_array($payload['character'])) {
            return null;
        }
        return [
            'character' => $payload['character'],
            'source' => (string) ($payload['source'] ?? 'blizzard'),
            'error' => isset($payload['error']) ? (is_string($payload['error']) ? $payload['error'] : null) : null,
        ];
    }

    /**
     * @param array{character:array,source:string,error:?string} $result
     */
    private function writeCharacterCache(
        string $game,
        string $region,
        string $slug,
        string $locale,
        string $realm,
        array $result
    ): void {
        $dir = dirname(__DIR__) . '/var/cache/characters';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $ttl = 900;
        $cfg = ba_config();
        if (isset($cfg['character_cache_ttl_seconds'])) {
            $ttl = max(30, (int) $cfg['character_cache_ttl_seconds']);
        }
        $file = $this->characterCacheFile($game, $region, $slug, $locale, $realm);
        @file_put_contents($file, json_encode([
            'expires' => time() + $ttl,
            'data' => $result,
        ], JSON_UNESCAPED_UNICODE));
    }

    private function characterCacheFile(
        string $game,
        string $region,
        string $slug,
        string $locale,
        string $realm
    ): string {
        $dir = dirname(__DIR__) . '/var/cache/characters';
        $key = md5(strtolower($game . '|' . $region . '|' . $realm . '|' . $slug . '|' . $locale));
        return $dir . '/' . $key . '.json';
    }

    /** @param mixed $stats */
    private function mapItemStats(mixed $stats): array
    {
        if (!is_array($stats)) {
            return [];
        }
        $out = [];
        foreach ($stats as $st) {
            if (!is_array($st)) {
                continue;
            }
            $display = (string) ($st['display']['display_string'] ?? $st['display_string'] ?? '');
            $name = (string) ($st['type']['name'] ?? $st['name'] ?? '');
            $value = $st['value'] ?? null;
            if ($display === '' && $name !== '' && $value !== null && $value !== '') {
                $num = is_numeric($value) ? (0 + $value) : 0;
                $display = ($num >= 0 ? '+' : '') . $num . ' ' . $name;
            }
            if ($display === '') {
                continue;
            }
            $out[] = [
                'type' => (string) ($st['type']['type'] ?? $st['type']['name'] ?? $name),
                'name' => $name,
                'value' => is_numeric($value) ? (0 + $value) : 0,
                'display' => $display,
                'negated' => !empty($st['is_negated']),
                'equip_bonus' => !empty($st['is_equip_bonus']),
            ];
        }
        return $out;
    }

    /** @param mixed $set */
    private function mapItemSet(mixed $set): ?array
    {
        if (!is_array($set)) {
            return null;
        }
        $name = (string) ($set['item_set']['name'] ?? $set['name'] ?? '');
        $display = (string) ($set['display_string'] ?? '');
        if ($name === '' && $display === '') {
            return null;
        }
        $items = [];
        $equipped = 0;
        foreach ($set['items'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $isEquipped = !empty($row['is_equipped']);
            if ($isEquipped) {
                $equipped++;
            }
            $items[] = [
                'name' => (string) ($row['item']['name'] ?? $row['name'] ?? ''),
                'equipped' => $isEquipped,
            ];
        }
        $effects = [];
        foreach ($set['effects'] ?? [] as $fx) {
            if (!is_array($fx)) {
                continue;
            }
            $text = (string) ($fx['display_string'] ?? '');
            if ($text === '') {
                continue;
            }
            $need = (int) ($fx['required_count'] ?? 0);
            $effects[] = [
                'text' => $text,
                'required' => $need,
                'active' => $need > 0 ? $equipped >= $need : false,
            ];
        }
        if ($display === '' && $name !== '') {
            $total = count($items);
            $display = $total > 0
                ? ($name . ' (' . $equipped . '/' . $total . ')')
                : $name;
        }
        return [
            'name' => $name !== '' ? $name : $display,
            'display' => $display,
            'equipped' => $equipped,
            'items' => $items,
            'effects' => $effects,
        ];
    }

    /** @param mixed $spells */
    private function mapItemSpells(mixed $spells): array
    {
        if (!is_array($spells)) {
            return [];
        }
        $out = [];
        foreach ($spells as $sp) {
            if (!is_array($sp)) {
                continue;
            }
            $desc = trim((string) ($sp['description'] ?? $sp['spell']['description'] ?? ''));
            $name = (string) ($sp['spell']['name'] ?? $sp['name'] ?? '');
            $trigger = strtoupper((string) ($sp['trigger'] ?? $sp['trigger_type'] ?? ''));
            if ($trigger === '' && preg_match('/^(Use|Equip|Chance on hit)\s*:/i', $desc, $m)) {
                $trigger = match (strtolower($m[1])) {
                    'use' => 'ON_USE',
                    'chance on hit' => 'ON_PROC',
                    default => 'ON_EQUIP',
                };
            }
            if ($trigger === '') {
                $trigger = 'ON_EQUIP';
            }
            // Descriptions from Battle.net often already include "Equip:" / "Use:".
            $desc = preg_replace('/^(Use|Equip|Chance on hit)\s*:\s*/i', '', $desc) ?? $desc;
            if ($desc === '' && $name === '') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'description' => $desc !== '' ? $desc : $name,
                'trigger' => $trigger,
            ];
        }
        return $out;
    }

    /** @param mixed $weapon */
    private function mapWeapon(mixed $weapon): ?array
    {
        if (!is_array($weapon)) {
            return null;
        }
        $dmg = $weapon['damage'] ?? [];
        if (!is_array($dmg)) {
            $dmg = [];
        }
        $min = (int) ($dmg['min_value'] ?? $dmg['min'] ?? $weapon['damage_min'] ?? 0);
        $max = (int) ($dmg['max_value'] ?? $dmg['max'] ?? $weapon['damage_max'] ?? 0);
        $speedRaw = $weapon['attack_speed']['value'] ?? $weapon['speed'] ?? 0;
        if (is_array($speedRaw)) {
            $speedRaw = $speedRaw['value'] ?? 0;
        }
        $speed = (float) $speedRaw;
        // Battle.net sends attack speed in milliseconds for retail + Forever.
        if ($speed >= 100) {
            $speed /= 1000;
        }
        $dpsRaw = $weapon['dps']['value'] ?? $weapon['dps'] ?? 0;
        if (is_array($dpsRaw)) {
            $dpsRaw = $dpsRaw['value'] ?? 0;
        }
        $dps = (float) $dpsRaw;
        $damageDisplay = (string) ($dmg['display_string'] ?? $weapon['damage_display'] ?? '');
        if ($damageDisplay === '' && ($min > 0 || $max > 0)) {
            $damageDisplay = $min . ' - ' . $max . ' Damage';
        }
        if ($damageDisplay === '' && $speed <= 0 && $dps <= 0) {
            return null;
        }
        return [
            'damage_display' => $damageDisplay,
            'damage_min' => $min,
            'damage_max' => $max,
            'speed' => $speed,
            'dps' => $dps,
        ];
    }

    /** @param array<string,mixed> $eq */
    private function mapDurability(array $eq): string
    {
        if (!empty($eq['durability']['display_string'])) {
            return (string) $eq['durability']['display_string'];
        }
        $cur = $eq['durability']['value'] ?? $eq['durability'] ?? null;
        $max = $eq['durability']['max'] ?? null;
        if (is_numeric($cur) && is_numeric($max) && (int) $max > 0) {
            return ((int) $cur) . ' / ' . ((int) $max);
        }
        return is_string($cur) ? $cur : '';
    }

    private function formatSellPrice(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        if (is_string($raw) && !is_numeric($raw)) {
            return $raw;
        }
        $copper = (int) $raw;
        if ($copper <= 0) {
            return '';
        }
        $g = intdiv($copper, 10000);
        $s = intdiv($copper % 10000, 100);
        $c = $copper % 100;
        $parts = [];
        if ($g > 0) {
            $parts[] = $g . 'g';
        }
        if ($s > 0 || $g > 0) {
            $parts[] = $s . 's';
        }
        $parts[] = $c . 'c';
        return implode(' ', $parts);
    }

    /**
     * Merge static item API fields into an equipment row for richer tooltips.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function enrichItemFromApi(
        array $row,
        string $game,
        string $region,
        int $itemId,
        string $locale
    ): array {
        $api = $this->client->getItem($game, $region, $itemId, $locale);
        if (!is_array($api)) {
            return $row;
        }

        if (($row['stats'] ?? []) === []) {
            $row['stats'] = $this->mapItemStats($api['stats'] ?? []);
        }
        if (($row['spells'] ?? []) === []) {
            $row['spells'] = $this->mapItemSpells($api['spells'] ?? []);
        }
        if ((int) ($row['armor'] ?? 0) <= 0) {
            $row['armor'] = (int) ($api['armor']['value'] ?? $api['armor'] ?? 0);
        }
        if (($row['weapon'] ?? null) === null) {
            $row['weapon'] = $this->mapWeapon($api['weapon'] ?? null);
        }
        if (($row['subclass'] ?? '') === '') {
            $row['subclass'] = (string) ($api['item_subclass']['name'] ?? '');
        }
        if (($row['binding'] ?? '') === '') {
            $row['binding'] = (string) ($api['binding']['name'] ?? $api['binding']['type'] ?? '');
        }
        if (($row['inventory_type'] ?? '') === '') {
            $row['inventory_type'] = (string) ($api['inventory_type']['type'] ?? '');
        }
        if ((int) ($row['required_level'] ?? 0) <= 0) {
            $row['required_level'] = (int) ($api['required_level'] ?? 0);
        }
        if ((int) ($row['level'] ?? 0) <= 0) {
            $row['level'] = (int) ($api['level'] ?? 0);
        }
        if (($row['sell_price'] ?? '') === '' && isset($api['sell_price'])) {
            $row['sell_price'] = $this->formatSellPrice($api['sell_price']);
        }
        if (($row['durability'] ?? '') === '') {
            $row['durability'] = $this->mapDurability($api);
        }
        // Preview / description lines when present on preview_item
        $preview = $api['preview_item'] ?? null;
        if (is_array($preview)) {
            if (($row['stats'] ?? []) === []) {
                $row['stats'] = $this->mapItemStats($preview['stats'] ?? []);
            }
            if (($row['spells'] ?? []) === []) {
                $row['spells'] = $this->mapItemSpells($preview['spells'] ?? []);
            }
            if ((int) ($row['armor'] ?? 0) <= 0) {
                $row['armor'] = (int) ($preview['armor']['value'] ?? 0);
            }
            if (($row['weapon'] ?? null) === null) {
                $row['weapon'] = $this->mapWeapon($preview['weapon'] ?? null);
            }
            if (($row['binding'] ?? '') === '') {
                $row['binding'] = (string) ($preview['binding']['name'] ?? $preview['binding']['type'] ?? '');
            }
        }

        return $row;
    }

    private function normalize(
        string $game,
        string $region,
        string $slug,
        string $locale,
        string $realm,
        array $profile,
        array $equipment,
        array $specs,
        array $media,
        array $pvp,
        array $statistics = [],
        array $professions = [],
        array $reputations = [],
        array $collections = [],
        array $mountsRaw = [],
        array $toysRaw = [],
        array $appearance = []
    ): array {
        $game = ArmoryGames::normalize($game);
        if ($locale === '') {
            $locale = ba_locale_for_region($region);
        }
        $className = (string) ($profile['character_class']['name'] ?? 'Unknown');
        $raceName = (string) ($profile['race']['name'] ?? '');
        $raceId = (int) ($profile['race']['id'] ?? 0);
        $gender = (string) ($profile['gender']['name'] ?? '');
        $genderType = strtolower((string) ($profile['gender']['type'] ?? ''));
        $genderId = $genderType === 'female' || str_contains(strtolower($gender), 'female') ? 1 : 0;
        if (isset($profile['gender']['id'])) {
            $genderId = (int) $profile['gender']['id'] > 0 ? 1 : 0;
        }
        $faction = (string) ($profile['faction']['name'] ?? '');
        $activeSpec = (string) ($profile['active_spec']['name'] ?? '');
        $level = (int) ($profile['level'] ?? 0);
        $ilvl = (int) ($profile['average_item_level'] ?? 0);
        $eqIlvl = (int) ($profile['equipped_item_level'] ?? $ilvl);
        $lastLogin = 0;
        if (isset($profile['last_login_timestamp'])) {
            $lastLogin = (int) floor(((int) $profile['last_login_timestamp']) / 1000);
        }

        $portrait = null;
        $render = null;
        $mediaMap = [];
        foreach ($media['assets'] ?? [] as $asset) {
            $key = (string) ($asset['key'] ?? '');
            $val = (string) ($asset['value'] ?? '');
            if ($key === '') {
                continue;
            }
            $mediaMap[$key] = $val;
            if ($key === 'avatar' || $key === 'inset') {
                $portrait ??= $val;
            }
            if ($key === 'main' || $key === 'main-raw') {
                $render = $val;
            }
        }
        $normalizedMedia = [
            'main_raw' => $mediaMap['main-raw'] ?? $mediaMap['main'] ?? null,
            'main_sd_raw' => $mediaMap['main-sd-raw'] ?? $mediaMap['main-raw'] ?? $mediaMap['main'] ?? null,
            'avatar' => $mediaMap['avatar'] ?? $portrait,
            'background' => null,
            'shadow' => 'https://render.worldofwarcraft.com/profile-foreground/foreground-shadow.png',
        ];
        // Race CDN arts 403 for Dracthyr/allied races — use class art (or local) fallback.
        $normalizedMedia['background'] = ba_armory_background_url(
            (string) ($profile['race']['name'] ?? ''),
            (string) ($profile['character_class']['name'] ?? ''),
            (int) ($profile['race']['id'] ?? 0)
        );

        $items = [];
        foreach ($equipment['equipped_items'] ?? [] as $eq) {
            if (!is_array($eq)) {
                continue;
            }
            $slotType = (string) ($eq['slot']['type'] ?? '');
            $quality = (string) ($eq['quality']['type'] ?? 'COMMON');
            $stats = $this->mapItemStats($eq['stats'] ?? []);
            $sockets = [];
            foreach ($eq['sockets'] ?? [] as $sock) {
                if (!is_array($sock)) {
                    continue;
                }
                $sockets[] = [
                    'type' => (string) ($sock['socket_type']['name'] ?? ''),
                    'item' => (string) ($sock['item']['name'] ?? ''),
                    'display' => (string) ($sock['display_string'] ?? ''),
                ];
            }
            $enchants = [];
            foreach ($eq['enchantments'] ?? [] as $en) {
                if (!is_array($en)) {
                    continue;
                }
                $text = (string) ($en['display_string'] ?? '');
                if ($text !== '') {
                    $enchants[] = $text;
                }
            }

            $itemId = (int) ($eq['item']['id'] ?? 0);
            $iconUrl = null;
            // Prefer Blizzard CDN icon from item media when available
            if ($itemId > 0) {
                $itemMedia = $this->client->getItemMedia($game, $region, $itemId, $locale);
                foreach ($itemMedia['assets'] ?? [] as $asset) {
                    if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                        $iconUrl = (string) $asset['value'];
                        break;
                    }
                }
            }

            // Transmog appearance item (visual) vs real equipped item.
            $transmogItemId = (int) ($eq['transmog']['item']['id'] ?? 0);
            $transmogName = (string) ($eq['transmog']['item']['name'] ?? '');

            $nameDescription = '';
            $nameDescriptionColor = null;
            if (!empty($eq['name_description']['display_string'])) {
                $nameDescription = trim((string) $eq['name_description']['display_string']);
                $c = $eq['name_description']['color'] ?? null;
                if (is_array($c) && isset($c['r'], $c['g'], $c['b'])) {
                    $nameDescriptionColor = [
                        'r' => (int) $c['r'],
                        'g' => (int) $c['g'],
                        'b' => (int) $c['b'],
                        'a' => isset($c['a']) ? (float) $c['a'] : 1.0,
                    ];
                }
            }

            $row = [
                'slot' => $slotType,
                'slot_label' => ba_slot_label($slotType),
                'id' => $itemId,
                'name' => (string) ($eq['name'] ?? 'Unknown'),
                'name_description' => $nameDescription !== '' ? $nameDescription : null,
                'name_description_color' => $nameDescriptionColor,
                'quality' => $quality,
                'quality_class' => ba_quality_class($quality),
                'level' => (int) ($eq['level']['value'] ?? $eq['level'] ?? 0),
                'required_level' => (int) ($eq['requirements']['level']['value'] ?? $eq['required_level'] ?? 0),
                'binding' => (string) ($eq['binding']['name'] ?? $eq['binding']['type'] ?? ''),
                'subclass' => (string) ($eq['item_subclass']['name'] ?? ''),
                'inventory_type' => (string) ($eq['inventory_type']['type'] ?? $slotType),
                'armor' => (int) ($eq['armor']['value'] ?? $eq['armor'] ?? 0),
                'weapon' => $this->mapWeapon($eq['weapon'] ?? null),
                'durability' => $this->mapDurability($eq),
                'sell_price' => $this->formatSellPrice($eq['sell_price']['value'] ?? $eq['sell_price'] ?? null),
                'icon' => null,
                'icon_url' => $iconUrl,
                'stats' => $stats,
                'sockets' => $sockets,
                'enchants' => $enchants,
                'transmog' => $transmogName,
                'transmog_item_id' => $transmogItemId,
                'set' => $this->mapItemSet($eq['set'] ?? null),
                // Never use media.id — that is the item/media resource id, not a model display id.
                'equip' => '',
                'use' => '',
                'description' => '',
                'spells' => $this->mapItemSpells($eq['spells'] ?? []),
            ];

            // Fill missing tip fields from the static item endpoint (esp. Retail).
            $needsEnrich = $stats === []
                || ($row['spells'] === [])
                || ((int) $row['armor'] <= 0 && $row['weapon'] === null)
                || $row['subclass'] === ''
                || $row['binding'] === ''
                || $row['durability'] === '';
            if ($itemId > 0 && $needsEnrich) {
                $row = $this->enrichItemFromApi($row, $game, $region, $itemId, $locale);
            }

            $items[] = $row;
        }

        // Order slots like paperdoll
        $order = array_flip(ba_slot_order());
        usort($items, static function ($a, $b) use ($order) {
            $ia = $order[$a['slot']] ?? 99;
            $ib = $order[$b['slot']] ?? 99;
            return $ia <=> $ib;
        });

        // Forever nests trees under specialization_groups[].specializations[]
        // (retail-style payloads sometimes use a top-level specializations array).
        $specRows = [];
        if (!empty($specs['specialization_groups']) && is_array($specs['specialization_groups'])) {
            foreach ($specs['specialization_groups'] as $group) {
                if (!is_array($group)) {
                    continue;
                }
                foreach ($group['specializations'] ?? [] as $spec) {
                    if (is_array($spec)) {
                        $specRows[] = $spec;
                    }
                }
            }
        } elseif (!empty($specs['specializations']) && is_array($specs['specializations'])) {
            foreach ($specs['specializations'] as $spec) {
                if (is_array($spec)) {
                    $specRows[] = $spec;
                }
            }
        }

        $talentTrees = [];
        foreach ($specRows as $spec) {
            $specName = (string) (
                $spec['specialization']['name']
                ?? $spec['specialization_name']
                ?? 'Unknown'
            );
            $specId = (int) ($spec['specialization']['id'] ?? 0);
            $talents = [];
            $points = 0;
            $selectedNodes = [];

            // Forever / classic: talents[] with talent_rank + spell_tooltip
            foreach ($spec['talents'] ?? [] as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $rank = max(0, (int) ($t['talent_rank'] ?? $t['rank'] ?? 1));
                $points += $rank;
                $talents[] = [
                    'id' => (int) ($t['talent']['id'] ?? 0),
                    'name' => (string) ($t['spell_tooltip']['spell']['name'] ?? $t['talent']['name'] ?? ''),
                    'rank' => $rank,
                    'description' => (string) ($t['spell_tooltip']['description'] ?? ''),
                    'icon' => '',
                    'group' => 'tree',
                ];
            }

            // Retail: active loadout selected_*_talents (entry id == talent-tree node id)
            $activeLoadout = null;
            foreach ($spec['loadouts'] ?? [] as $loadout) {
                if (!is_array($loadout)) {
                    continue;
                }
                if (!empty($loadout['is_active']) || $activeLoadout === null) {
                    $activeLoadout = $loadout;
                    if (!empty($loadout['is_active'])) {
                        break;
                    }
                }
            }
            $classTreeId = 0;
            if (is_array($activeLoadout)) {
                $classTreeId = (int) (
                    $activeLoadout['selected_class_talent_tree']['id']
                    ?? 0
                );
                // Tree id is often only in the href: .../talent-tree/774?...
                if ($classTreeId <= 0) {
                    $href = (string) ($activeLoadout['selected_class_talent_tree']['key']['href'] ?? '');
                    if (preg_match('#/talent-tree/(\d+)#', $href, $m)) {
                        $classTreeId = (int) $m[1];
                    }
                }
                $groups = [
                    'class' => $activeLoadout['selected_class_talents'] ?? [],
                    'spec' => $activeLoadout['selected_spec_talents'] ?? [],
                    'hero' => $activeLoadout['selected_hero_talents'] ?? [],
                ];
                foreach ($groups as $groupName => $rows) {
                    if (!is_array($rows)) {
                        continue;
                    }
                    foreach ($rows as $t) {
                        if (!is_array($t)) {
                            continue;
                        }
                        $tip = $t['tooltip'] ?? [];
                        $rank = max(1, (int) ($t['rank'] ?? $tip['default_points'] ?? 1));
                        $nodeId = (int) ($t['id'] ?? 0);
                        $points += $rank;
                        if ($nodeId > 0) {
                            $selectedNodes[$nodeId] = $rank;
                        }
                        $talents[] = [
                            'id' => $nodeId,
                            'name' => (string) (
                                $tip['spell_tooltip']['spell']['name']
                                ?? $tip['talent']['name']
                                ?? $t['talent']['name']
                                ?? ''
                            ),
                            'rank' => $rank,
                            'description' => (string) ($tip['spell_tooltip']['description'] ?? ''),
                            'icon' => '',
                            'group' => $groupName,
                        ];
                    }
                }
            }

            $layout = null;
            if ($game === 'retail' && $classTreeId > 0 && $specId > 0) {
                $layout = $this->buildRetailTalentLayout(
                    $game,
                    $region,
                    $locale,
                    $classTreeId,
                    $specId,
                    $selectedNodes,
                    $activeLoadout
                );
            }

            $spent = (int) ($spec['spent_points'] ?? $points);
            $talentTrees[] = [
                'name' => $specName,
                'spec_id' => $specId,
                'tree_id' => $classTreeId,
                'talents' => $talents,
                'points' => $spent,
                'active' => false,
                'loadout_code' => (string) ($activeLoadout['talent_loadout_code'] ?? ''),
                'selected_nodes' => $selectedNodes,
                'layout' => $layout,
            ];
        }

        // Prefer explicit active_specialization from retail payloads.
        if ($activeSpec === '' && !empty($specs['active_specialization']['name'])) {
            $activeSpec = (string) $specs['active_specialization']['name'];
        }
        // Forever profile often omits active_spec; prefer most points spent.
        if ($activeSpec === '' && $talentTrees !== []) {
            $best = 0;
            $bestName = (string) ($talentTrees[0]['name'] ?? '');
            foreach ($talentTrees as $tree) {
                $p = (int) ($tree['points'] ?? 0);
                if ($p > $best) {
                    $best = $p;
                    $bestName = (string) ($tree['name'] ?? '');
                }
            }
            $activeSpec = $bestName;
        }
        foreach ($talentTrees as &$tree) {
            $tree['active'] = strcasecmp((string) ($tree['name'] ?? ''), $activeSpec) === 0;
        }
        unset($tree);

        $brackets = [];
        foreach ($pvp['brackets'] ?? [] as $br) {
            if (!is_array($br)) {
                continue;
            }
            $brackets[] = [
                'type' => (string) ($br['type'] ?? $br['bracket']['type'] ?? ''),
                'rating' => (int) ($br['rating'] ?? 0),
                'season_won' => (int) ($br['season_match_statistics']['won'] ?? $br['season_statistics']['won'] ?? 0),
                'season_lost' => (int) ($br['season_match_statistics']['lost'] ?? $br['season_statistics']['lost'] ?? 0),
            ];
        }
        // Retail pvp-summary uses battleground map rows instead of arena brackets.
        if ($brackets === []) {
            foreach ($pvp['pvp_map_statistics'] ?? [] as $map) {
                if (!is_array($map)) {
                    continue;
                }
                $stats = $map['match_statistics'] ?? [];
                $brackets[] = [
                    'type' => (string) ($map['world_map']['name'] ?? 'Battleground'),
                    'rating' => 0,
                    'season_won' => (int) ($stats['won'] ?? 0),
                    'season_lost' => (int) ($stats['lost'] ?? 0),
                    'played' => (int) ($stats['played'] ?? 0),
                    'kind' => 'map',
                ];
            }
        }

        $honorableKills = (int) ($pvp['honorable_kills'] ?? 0);
        $honorLevel = (int) ($pvp['honor_level'] ?? 0);
        $rank = (int) ($pvp['rank'] ?? $pvp['pvp_rank'] ?? 0);
        // Retail exposes honor_level; classic/Forever keep numeric rank.
        if ($rank <= 0 && $honorLevel > 0) {
            $rank = $honorLevel;
        }

        [$statGroups, $statsOverview] = $this->normalizeStatistics($statistics);
        $renderHost = ArmoryGames::renderPrefix($game, $region);
        $professionRows = $this->normalizeProfessions($professions, $region, $renderHost, $game, $locale);
        $pets = $this->normalizePets($collections, $region, $renderHost, $game, $locale);
        $mounts = $this->normalizeMounts($mountsRaw, $region, $renderHost, $game, $locale);
        $toys = $this->normalizeToys($toysRaw, $region, $game, $locale);

        $realmLabel = 'Forever';
        if (ArmoryGames::requiresRealm($game)) {
            $realmLabel = (string) ($profile['realm']['name'] ?? $realm);
            if ($realmLabel === '') {
                $realmLabel = $realm;
            }
        } elseif (!empty($profile['surname'])) {
            $realmLabel = 'Forever';
        }

        $displayName = (string) ($profile['name'] ?? '');
        if ($displayName === '') {
            $displayName = ArmoryGames::requiresRealm($game)
                ? ucfirst($slug)
                : ba_display_name_from_slug($slug);
        } elseif (!empty($profile['surname']) && $game === 'forever') {
            $displayName .= ' ' . (string) $profile['surname'];
        }

        return [
            'id' => (int) ($profile['id'] ?? 0),
            'name' => $displayName,
            'slug' => $slug,
            'game' => $game,
            'game_label' => (string) ((ArmoryGames::get($game)['label'] ?? $game)),
            'region' => strtoupper($region),
            'realm' => $realmLabel,
            'realm_slug' => $realm,
            'level' => $level,
            'class' => $className,
            'class_color' => ba_class_color($className),
            'race' => $raceName,
            'race_id' => $raceId,
            'gender' => $gender,
            'gender_id' => $genderId,
            'faction' => $faction,
            'active_spec' => $activeSpec,
            'item_level' => $eqIlvl,
            'average_item_level' => $ilvl,
            'last_login' => $lastLogin,
            'portrait' => $portrait,
            'render' => $render,
            'media' => $normalizedMedia,
            'achievement_points' => (int) ($profile['achievement_points'] ?? 0),
            'equipment' => $items,
            'specializations' => $talentTrees,
            'pvp' => [
                'honorable_kills' => $honorableKills,
                'honor_level' => $honorLevel,
                'rank' => $rank,
                'rank_label' => $honorLevel > 0 ? 'Honor Level' : 'Rank',
                'brackets' => $brackets,
            ],
            'guild' => isset($profile['guild']['name']) ? (string) $profile['guild']['name'] : null,
            'pets' => $pets,
            'pets_collected' => count($pets),
            'mounts' => $mounts,
            'mounts_collected' => count($mounts),
            'toys' => $toys,
            'toys_collected' => count($toys),
            'stats' => $statGroups,
            'stats_overview' => $statsOverview,
            'professions' => $professionRows,
            'reputations' => $this->normalizeReputations($reputations),
            // Retail allied races (Mechagnome, Dracthyr, Earthen…) need full option/choice IDs.
            'viewer_customizations' => $this->normalizeViewerCustomizations($appearance),
            'preview_3d' => true,
        ];
    }

    /**
     * @return list<array{optionId:int,choiceId:int}>
     */
    private function normalizeViewerCustomizations(array $appearance): array
    {
        $rows = $appearance['customizations'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $optionId = (int) ($row['option']['id'] ?? $row['option_id'] ?? 0);
            $choiceId = (int) ($row['choice']['id'] ?? $row['choice_id'] ?? 0);
            if ($optionId <= 0 || $choiceId <= 0) {
                continue;
            }
            $out[] = [
                'optionId' => $optionId,
                'choiceId' => $choiceId,
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function normalizePets(
        array $collections,
        string $region,
        string $renderHost = '',
        string $game = 'forever',
        string $locale = 'en_US'
    ): array {
        if ($renderHost === '') {
            $renderHost = 'forever-' . $region;
        }
        $rows = [];
        $list = $collections['pets'] ?? $collections['collected_pets'] ?? null;
        if ($list === null && array_is_list($collections)) {
            $list = $collections;
        }
        if (!is_array($list)) {
            return [];
        }
        // Retail journals are 1k–2k pets — only warm media for the first visible page.
        $liveMediaBudget = 12;
        foreach ($list as $pet) {
            if (!is_array($pet)) {
                continue;
            }
            $creature = $pet['creature'] ?? $pet['species'] ?? [];
            if (!is_array($creature)) {
                $creature = [];
            }
            $name = (string) ($pet['name'] ?? $creature['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $id = (int) ($pet['id'] ?? $creature['id'] ?? 0);
            $speciesId = (int) ($creature['id'] ?? $pet['species']['id'] ?? 0);
            $icon = (string) ($pet['icon'] ?? $pet['icon_url'] ?? '');
            $image = (string) ($pet['image'] ?? $pet['display'] ?? '');
            if ($icon === '' && !empty($pet['media']['assets'][0]['value'])) {
                $icon = (string) $pet['media']['assets'][0]['value'];
            }
            if ($image === '' && !empty($pet['creature_display']['id'])) {
                $image = 'https://render.worldofwarcraft.com/' . $renderHost
                    . '/npcs/zoom/creature-display-' . (int) $pet['creature_display']['id'] . '.jpg';
            }
            // Only hit pet media for rows still missing both image + icon (keeps large journals fast).
            if ($icon === '' && $image === '' && $speciesId > 0 && $liveMediaBudget > 0) {
                $liveMediaBudget -= 1;
                $media = $this->client->getPetMedia($game, $region, $speciesId, $locale);
                foreach ($media['assets'] ?? [] as $asset) {
                    $key = (string) ($asset['key'] ?? '');
                    $val = (string) ($asset['value'] ?? '');
                    if ($val === '') {
                        continue;
                    }
                    if ($key === 'icon') {
                        $icon = $val;
                    } elseif ($key === 'display' || $key === 'main') {
                        $image = $val;
                    }
                }
            }
            if ($icon === '' && $image !== '') {
                $icon = $image;
            }
            if ($image === '' && $icon !== '') {
                $image = $icon;
            }
            $quality = strtoupper((string) ($pet['quality']['type'] ?? $pet['quality'] ?? 'UNCOMMON'));
            if (!in_array($quality, ['POOR', 'COMMON', 'UNCOMMON', 'RARE', 'EPIC', 'LEGENDARY', 'ARTIFACT', 'HEIRLOOM'], true)) {
                $quality = 'UNCOMMON';
            }
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'icon' => $icon !== '' ? $icon : null,
                'image' => $image !== '' ? $image : null,
                'level' => (int) ($pet['level'] ?? 1),
                'quality' => $quality,
            ];
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function normalizeMounts(
        array $mountsRaw,
        string $region,
        string $renderHost = '',
        string $game = 'forever',
        string $locale = 'en_US'
    ): array {
        if ($renderHost === '') {
            $renderHost = 'forever-' . $region;
        }
        $displayMap = $this->mountCreatureDisplayMap();
        $rows = [];
        $needLive = [];
        $list = $mountsRaw['mounts'] ?? $mountsRaw['collected_mounts'] ?? null;
        if ($list === null && array_is_list($mountsRaw)) {
            $list = $mountsRaw;
        }
        if (!is_array($list)) {
            return [];
        }
        foreach ($list as $mount) {
            if (!is_array($mount)) {
                continue;
            }
            $mountInfo = $mount['mount'] ?? $mount;
            $name = (string) ($mountInfo['name'] ?? $mount['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $id = (int) ($mountInfo['id'] ?? $mount['id'] ?? 0);
            $icon = (string) ($mount['icon'] ?? $mount['icon_url'] ?? '');
            $image = (string) ($mount['image'] ?? $mount['display'] ?? '');
            $creatureDisplayId = (int) (
                $mount['creature_displays'][0]['id']
                ?? $mount['creature_display']['id']
                ?? $displayMap[(string) $id]
                ?? 0
            );
            // Disk cache only here — never fan out hundreds of live mount GETs on first paint.
            if ($creatureDisplayId <= 0 && $id > 0) {
                $creatureDisplayId = $this->readMountCreatureDisplayCache($game, $id);
                if ($creatureDisplayId <= 0) {
                    $needLive[] = $id;
                }
            }
            if ($image === '' && $creatureDisplayId > 0) {
                $image = 'https://render.worldofwarcraft.com/' . $renderHost
                    . '/npcs/zoom/creature-display-' . $creatureDisplayId . '.jpg';
            }
            if ($icon === '' && !empty($mount['media']['assets'][0]['value'])) {
                $icon = (string) $mount['media']['assets'][0]['value'];
            }
            if ($icon === '' && $image !== '') {
                $icon = $image;
            }
            $quality = strtoupper((string) ($mount['quality']['type'] ?? $mount['quality'] ?? 'COMMON'));
            if (!in_array($quality, ['POOR', 'COMMON', 'UNCOMMON', 'RARE', 'EPIC', 'LEGENDARY', 'ARTIFACT', 'HEIRLOOM'], true)) {
                $quality = 'COMMON';
            }
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'icon' => $icon !== '' ? $icon : null,
                'image' => $image !== '' ? $image : null,
                'quality' => $quality,
                '_need_display' => $creatureDisplayId <= 0 && $id > 0,
            ];
        }

        // Warm a small parallel batch so the first Mounts page has art; rest learn over time.
        if ($needLive !== []) {
            $resolved = $this->prefetchMountCreatureDisplays($game, $region, array_values(array_unique($needLive)), $locale, 40);
            if ($resolved !== []) {
                foreach ($rows as &$row) {
                    if (empty($row['_need_display'])) {
                        unset($row['_need_display']);
                        continue;
                    }
                    $mid = (int) ($row['id'] ?? 0);
                    $cd = (int) ($resolved[$mid] ?? 0);
                    unset($row['_need_display']);
                    if ($cd <= 0) {
                        continue;
                    }
                    $img = 'https://render.worldofwarcraft.com/' . $renderHost
                        . '/npcs/zoom/creature-display-' . $cd . '.jpg';
                    if (($row['image'] ?? null) === null || $row['image'] === '') {
                        $row['image'] = $img;
                    }
                    if (($row['icon'] ?? null) === null || $row['icon'] === '') {
                        $row['icon'] = $img;
                    }
                }
                unset($row);
            } else {
                foreach ($rows as &$row) {
                    unset($row['_need_display']);
                }
                unset($row);
            }
        } else {
            foreach ($rows as &$row) {
                unset($row['_need_display']);
            }
            unset($row);
        }

        return $rows;
    }

    private function readMountCreatureDisplayCache(string $game, int $mountId): int
    {
        $file = dirname(__DIR__) . '/var/cache/mounts/'
            . ArmoryGames::normalize($game) . '-' . $mountId . '.json';
        if (!is_file($file)) {
            return 0;
        }
        $cached = json_decode((string) file_get_contents($file), true);
        if (!is_array($cached) || (int) ($cached['expires'] ?? 0) <= time()) {
            return 0;
        }
        return (int) ($cached['creature_display_id'] ?? 0);
    }

    /**
     * @param list<int> $mountIds
     * @return array<int,int> mountId => creature_display_id
     */
    private function prefetchMountCreatureDisplays(
        string $game,
        string $region,
        array $mountIds,
        string $locale,
        int $limit = 40
    ): array {
        $game = ArmoryGames::normalize($game);
        $region = ba_region($region);
        $limit = max(0, min(80, $limit));
        $pending = [];
        $out = [];
        foreach ($mountIds as $mountId) {
            $mountId = (int) $mountId;
            if ($mountId <= 0) {
                continue;
            }
            $cached = $this->readMountCreatureDisplayCache($game, $mountId);
            if ($cached > 0) {
                $out[$mountId] = $cached;
                continue;
            }
            if (count($pending) >= $limit) {
                continue;
            }
            $pending[$mountId] = true;
        }
        if ($pending === []) {
            return $out;
        }

        $ns = ArmoryGames::staticNamespace($game, $region);
        $requests = [];
        foreach (array_keys($pending) as $mountId) {
            $requests['mount_' . $mountId] = [
                'region' => $region,
                'path' => '/data/wow/mount/' . $mountId,
                'namespace' => $ns,
                'locale' => $locale,
                'ttl' => 86400 * 30,
            ];
        }
        $fetched = $this->client->getMany($requests);
        $cacheDir = dirname(__DIR__) . '/var/cache/mounts';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        foreach (array_keys($pending) as $mountId) {
            $data = $fetched['mount_' . $mountId] ?? null;
            $id = is_array($data)
                ? (int) ($data['creature_displays'][0]['id'] ?? $data['creature_display']['id'] ?? 0)
                : 0;
            @file_put_contents($cacheDir . '/' . $game . '-' . $mountId . '.json', json_encode([
                'creature_display_id' => $id,
                'expires' => time() + 86400 * 30,
            ]));
            if ($id > 0) {
                $out[$mountId] = $id;
            }
        }
        return $out;
    }

    /**
     * Official Toy Box / Armory Toys: collected list with item icons + source.
     * Caps live media lookups so large boxes (600+) stay page-load friendly;
     * icons warm into var/cache/toys across requests.
     *
     * @return list<array<string,mixed>>
     */
    private function normalizeToys(
        array $toysRaw,
        string $region,
        string $game = 'forever',
        string $locale = 'en_US'
    ): array {
        $rows = [];
        $list = $toysRaw['toys'] ?? $toysRaw['collected_toys'] ?? null;
        if ($list === null && array_is_list($toysRaw)) {
            $list = $toysRaw;
        }
        if (!is_array($list)) {
            return [];
        }

        // First page of Show more is 10 — only warm that many toy tips live.
        // Do NOT touch disk/API for the rest on first paint (retail boxes are 600+).
        $liveBudget = 12;
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $toyInfo = $entry['toy'] ?? $entry;
            if (!is_array($toyInfo)) {
                continue;
            }
            $name = (string) ($toyInfo['name'] ?? $entry['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $id = (int) ($toyInfo['id'] ?? $entry['id'] ?? 0);
            $favorite = !empty($entry['is_favorite']) || !empty($toyInfo['is_favorite']);
            $icon = (string) ($entry['icon'] ?? $entry['icon_url'] ?? '');
            $itemId = (int) ($entry['item']['id'] ?? $entry['item_id'] ?? 0);
            $source = trim((string) ($entry['source']['name'] ?? $entry['source_name'] ?? ''));
            $sourceDetail = trim((string) ($entry['source_description'] ?? ''));
            $quality = strtoupper((string) ($entry['quality']['type'] ?? $entry['quality'] ?? ''));

            $binding = '';
            $spells = [];
            if ($id > 0 && $liveBudget > 0) {
                $meta = $this->resolveToyMeta($game, $region, $id, $locale, true);
                if ($meta !== null) {
                    if (($meta['fetched'] ?? false) === true) {
                        $liveBudget -= 1;
                    } else {
                        $liveBudget -= 1; // cache hit still counts toward first-page warm set
                    }
                    if ($icon === '' && ($meta['icon'] ?? '') !== '') {
                        $icon = (string) $meta['icon'];
                    }
                    if ($itemId <= 0) {
                        $itemId = (int) ($meta['item_id'] ?? 0);
                    }
                    if ($source === '' && ($meta['source'] ?? '') !== '') {
                        $source = trim((string) $meta['source']);
                    }
                    if ($sourceDetail === '' && ($meta['source_description'] ?? '') !== '') {
                        $sourceDetail = trim((string) $meta['source_description']);
                    }
                    if ($quality === '' && ($meta['quality'] ?? '') !== '') {
                        $quality = strtoupper((string) $meta['quality']);
                    }
                    $binding = trim((string) ($meta['binding'] ?? ''));
                    $spells = is_array($meta['spells'] ?? null) ? $meta['spells'] : [];
                } else {
                    $liveBudget -= 1;
                }
            }

            if (!in_array($quality, ['POOR', 'COMMON', 'UNCOMMON', 'RARE', 'EPIC', 'LEGENDARY', 'ARTIFACT', 'HEIRLOOM'], true)) {
                $quality = 'COMMON';
            }

            $rows[] = [
                'id' => $id,
                'item_id' => $itemId,
                'name' => $name,
                'icon' => $icon !== '' ? $icon : null,
                'image' => $icon !== '' ? $icon : null,
                'source' => $source !== '' ? $source : null,
                'source_description' => $sourceDetail !== '' ? $sourceDetail : null,
                'favorite' => $favorite,
                'quality' => $quality,
                'quality_class' => ba_quality_class($quality),
                'binding' => $binding !== '' ? $binding : null,
                'spells' => $spells,
                'slot_label' => 'Toy',
            ];
        }

        // Favorites first (official Toy Box), then A–Z.
        usort($rows, static function (array $a, array $b): int {
            $fa = !empty($a['favorite']) ? 0 : 1;
            $fb = !empty($b['favorite']) ? 0 : 1;
            if ($fa !== $fb) {
                return $fa <=> $fb;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $rows;
    }

    /**
     * @return array{
     *   item_id:int,icon:string,source:string,source_description:string,quality:string,
     *   binding:string,spells:list<array<string,mixed>>,fetched?:bool
     * }|null
     */
    private function resolveToyMeta(
        string $game,
        string $region,
        int $toyId,
        string $locale,
        bool $allowLive
    ): ?array {
        if ($toyId <= 0) {
            return null;
        }
        $cacheDir = dirname(__DIR__) . '/var/cache/toys';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $file = $cacheDir . '/' . ArmoryGames::normalize($game) . '-' . $toyId . '.json';
        $fromCache = static function (array $cached, bool $fetched): array {
            return [
                'item_id' => (int) ($cached['item_id'] ?? 0),
                'icon' => (string) ($cached['icon'] ?? ''),
                'source' => (string) ($cached['source'] ?? ''),
                'source_description' => (string) ($cached['source_description'] ?? ''),
                'quality' => (string) ($cached['quality'] ?? ''),
                'binding' => (string) ($cached['binding'] ?? ''),
                'spells' => is_array($cached['spells'] ?? null) ? $cached['spells'] : [],
                'fetched' => $fetched,
            ];
        };

        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            $hasTip = is_array($cached)
                && (
                    (string) ($cached['binding'] ?? '') !== ''
                    || (is_array($cached['spells'] ?? null) && ($cached['spells'] ?? []) !== [])
                );
            if (
                is_array($cached)
                && (int) ($cached['expires'] ?? 0) > time()
                && (string) ($cached['icon'] ?? '') !== ''
                && (string) ($cached['quality'] ?? '') !== ''
                && $hasTip
            ) {
                return $fromCache($cached, false);
            }
            // Cache hit without tip text — still usable when live is denied.
            if (
                !$allowLive
                && is_array($cached)
                && (int) ($cached['expires'] ?? 0) > time()
                && (string) ($cached['icon'] ?? '') !== ''
            ) {
                return $fromCache($cached, false);
            }
        }
        if (!$allowLive) {
            return null;
        }

        $data = $this->client->getToy($game, $region, $toyId, $locale);
        if (!is_array($data)) {
            $empty = [
                'item_id' => 0,
                'icon' => '',
                'source' => '',
                'source_description' => '',
                'quality' => '',
                'binding' => '',
                'spells' => [],
                'expires' => time() + 3600,
            ];
            @file_put_contents($file, json_encode($empty));
            return $fromCache($empty, true);
        }

        $itemId = (int) ($data['item']['id'] ?? $data['media']['id'] ?? 0);
        $source = (string) ($data['source']['name'] ?? '');
        $sourceDetail = (string) ($data['source_description'] ?? '');
        $icon = '';
        $quality = '';
        $binding = '';
        $spells = [];
        if ($itemId > 0) {
            $media = $this->client->getItemMedia($game, $region, $itemId, $locale);
            foreach ($media['assets'] ?? [] as $asset) {
                if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                    $icon = (string) $asset['value'];
                    break;
                }
            }
            $item = $this->client->getItem($game, $region, $itemId, $locale);
            $preview = is_array($item['preview_item'] ?? null) ? $item['preview_item'] : [];
            $quality = strtoupper((string) (
                $item['quality']['type']
                ?? $preview['quality']['type']
                ?? ''
            ));
            $binding = (string) ($preview['binding']['name'] ?? $item['binding']['name'] ?? '');
            $spells = $this->mapItemSpells($preview['spells'] ?? $item['spells'] ?? []);
        }

        $payload = [
            'item_id' => $itemId,
            'icon' => $icon,
            'source' => $source,
            'source_description' => $sourceDetail,
            'quality' => $quality,
            'binding' => $binding,
            'spells' => $spells,
            'expires' => time() + 86400 * 30,
        ];
        @file_put_contents($file, json_encode($payload));
        return $fromCache($payload, true);
    }

    /** @return array<string,int> */
    private function mountCreatureDisplayMap(): array
    {
        static $map = null;
        if (is_array($map)) {
            return $map;
        }
        $file = dirname(__DIR__) . '/data/mounts/creature-displays.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $map = [];
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $id = (int) $v;
                if ($id > 0) {
                    $map[(string) ((int) $k)] = $id;
                }
            }
        }
        return $map;
    }

    /**
     * Build retail class/spec/hero talent panels with icon nodes + edges.
     *
     * @param array<int,int> $selectedNodes nodeId => rank
     * @param array<string,mixed>|null $activeLoadout
     * @return array<string,mixed>|null
     */
    private function buildRetailTalentLayout(
        string $game,
        string $region,
        string $locale,
        int $treeId,
        int $specId,
        array $selectedNodes,
        ?array $activeLoadout
    ): ?array {
        $base = $this->retailTalentTreeBase($game, $region, $locale, $treeId, $specId);
        if ($base === null) {
            return null;
        }

        $applySelection = static function (array $panel) use ($selectedNodes): array {
            $nodes = [];
            $selectedIds = [];
            foreach ($panel['nodes'] ?? [] as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = (int) ($node['id'] ?? 0);
                $rank = (int) ($selectedNodes[$id] ?? 0);
                // Choice cells may carry multiple node ids.
                if ($rank <= 0 && !empty($node['ids']) && is_array($node['ids'])) {
                    foreach ($node['ids'] as $altId) {
                        $altRank = (int) ($selectedNodes[(int) $altId] ?? 0);
                        if ($altRank > 0) {
                            $id = (int) $altId;
                            $rank = $altRank;
                            break;
                        }
                    }
                }
                $node['id'] = $id;
                $node['rank'] = $rank;
                $node['selected'] = $rank > 0;
                if ($rank > 0) {
                    $selectedIds[$id] = true;
                }
                $nodes[] = $node;
            }
            $edges = [];
            foreach ($panel['edges'] ?? [] as $edge) {
                if (!is_array($edge)) {
                    continue;
                }
                $from = (int) ($edge['from'] ?? 0);
                $to = (int) ($edge['to'] ?? 0);
                $edge['active'] = isset($selectedIds[$from]) && isset($selectedIds[$to]);
                $edges[] = $edge;
            }
            $panel['nodes'] = $nodes;
            $panel['edges'] = $edges;
            return $panel;
        };

        $preferredHero = strtolower(trim((string) ($activeLoadout['selected_hero_talent_tree']['name'] ?? '')));
        $heroName = (string) ($base['hero_name'] ?? '');
        $heroPanel = null;
        $fallbackSelected = null;
        $fallbackSelectedName = '';
        foreach ($base['heroes'] ?? [] as $hero) {
            if (!is_array($hero)) {
                continue;
            }
            $panel = $applySelection(is_array($hero['panel'] ?? null) ? $hero['panel'] : ['nodes' => [], 'edges' => []]);
            $name = (string) ($hero['name'] ?? '');
            if ($heroPanel === null) {
                $heroPanel = $panel;
                $heroName = $name !== '' ? $name : $heroName;
            }
            if ($preferredHero !== '' && strtolower($name) === $preferredHero) {
                $heroPanel = $panel;
                $heroName = $name;
                break;
            }
            if ($fallbackSelected === null) {
                foreach ($panel['nodes'] as $n) {
                    if (!empty($n['selected'])) {
                        $fallbackSelected = $panel;
                        $fallbackSelectedName = $name;
                        break;
                    }
                }
            }
        }
        if ($preferredHero === '' && $fallbackSelected !== null) {
            $heroPanel = $fallbackSelected;
            $heroName = $fallbackSelectedName !== '' ? $fallbackSelectedName : $heroName;
        } elseif ($preferredHero === '' && $fallbackSelected === null) {
            // No hero loadout for this spec — don't render a random empty hero tree.
            $heroPanel = null;
            $heroName = '';
        }

        return [
            'class_name' => (string) ($activeLoadout['selected_class_talent_tree']['name'] ?? $base['class_name'] ?? 'Class'),
            'spec_name' => (string) ($base['spec_name'] ?? 'Specialization'),
            'hero_name' => $heroName,
            'class' => $applySelection(is_array($base['class'] ?? null) ? $base['class'] : ['nodes' => [], 'edges' => []]),
            'spec' => $applySelection(is_array($base['spec'] ?? null) ? $base['spec'] : ['nodes' => [], 'edges' => []]),
            'hero' => $heroPanel,
        ];
    }

    /**
     * Cached static retail talent tree (icons + edges). Selection is applied later.
     *
     * @return array<string,mixed>|null
     */
    private function retailTalentTreeBase(
        string $game,
        string $region,
        string $locale,
        int $treeId,
        int $specId
    ): ?array {
        $cacheDir = dirname(__DIR__) . '/var/cache/talents';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $file = $cacheDir . '/' . ArmoryGames::normalize($game) . "-{$treeId}-{$specId}.json";
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && (int) ($cached['expires'] ?? 0) > time() && !empty($cached['tree'])) {
                return $cached['tree'];
            }
        }

        $raw = $this->client->getTalentTree($game, $region, $treeId, $specId, $locale);
        if (!is_array($raw)) {
            return null;
        }

        $mapPanel = function (array $nodes) use ($game, $region, $locale): array {
            return $this->mapRetailTalentPanel($nodes, $game, $region, $locale);
        };

        // Blizzard's talent-tree payload often repeats hero nodes inside
        // spec_talent_nodes (e.g. Templar + Herald mixed into Ret). Collect
        // hero ids first and strip them from class/spec so Ret doesn't look
        // like Prot+Ret mashed together.
        $heroNodeIds = [];
        $heroes = [];
        foreach ($raw['hero_talent_trees'] ?? [] as $hero) {
            if (!is_array($hero)) {
                continue;
            }
            $heroNodes = is_array($hero['hero_talent_nodes'] ?? null) ? $hero['hero_talent_nodes'] : [];
            foreach ($heroNodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = (int) ($node['id'] ?? 0);
                if ($id > 0) {
                    $heroNodeIds[$id] = true;
                }
            }
            $heroes[] = [
                'name' => (string) ($hero['name'] ?? 'Hero'),
                'panel' => $mapPanel($heroNodes),
            ];
        }

        $withoutHeroNodes = static function (array $nodes) use ($heroNodeIds): array {
            if ($heroNodeIds === []) {
                return $nodes;
            }
            $out = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = (int) ($node['id'] ?? 0);
                if ($id > 0 && isset($heroNodeIds[$id])) {
                    continue;
                }
                $out[] = $node;
            }
            return $out;
        };

        $classNodes = is_array($raw['class_talent_nodes'] ?? null) ? $raw['class_talent_nodes'] : [];
        $specNodes = is_array($raw['spec_talent_nodes'] ?? null) ? $raw['spec_talent_nodes'] : [];

        $tree = [
            'class_name' => (string) ($raw['playable_class']['name'] ?? 'Class'),
            'spec_name' => (string) ($raw['playable_specialization']['name'] ?? $raw['name'] ?? 'Specialization'),
            'hero_name' => (string) ($heroes[0]['name'] ?? ''),
            'class' => $mapPanel($withoutHeroNodes($classNodes)),
            'spec' => $mapPanel($withoutHeroNodes($specNodes)),
            'heroes' => $heroes,
        ];

        @file_put_contents($file, json_encode([
            'expires' => time() + 86400 * 14,
            'tree' => $tree,
        ]));
        return $tree;
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @return array{nodes:list<array<string,mixed>>,edges:list<array<string,mixed>>}
     */
    private function mapRetailTalentPanel(array $nodes, string $game, string $region, string $locale): array
    {
        $parsed = [];
        $minX = PHP_INT_MAX;
        $maxX = 0;
        $minY = PHP_INT_MAX;
        $maxY = 0;
        $byId = [];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = (int) ($node['id'] ?? 0);
            $x = (int) ($node['raw_position_x'] ?? 0);
            $y = (int) ($node['raw_position_y'] ?? 0);
            $row = max(1, (int) ($node['display_row'] ?? 1));
            $col = max(1, (int) ($node['display_col'] ?? 1));
            if ($x <= 0 && $y <= 0) {
                $x = $col * 600;
                $y = $row * 600;
            }
            $type = strtoupper((string) ($node['node_type']['type'] ?? 'PASSIVE'));
            $name = '';
            $desc = '';
            $maxRank = 1;
            $spellId = 0;
            $choices = [];
            foreach ($node['ranks'] ?? [] as $rankRow) {
                if (!is_array($rankRow)) {
                    continue;
                }
                $maxRank = max($maxRank, (int) ($rankRow['rank'] ?? 1));
                if (!empty($rankRow['choice_of_tooltips']) && is_array($rankRow['choice_of_tooltips'])) {
                    foreach ($rankRow['choice_of_tooltips'] as $choice) {
                        if (!is_array($choice)) {
                            continue;
                        }
                        $cSpell = (int) ($choice['spell_tooltip']['spell']['id'] ?? 0);
                        $choices[] = [
                            'name' => (string) ($choice['talent']['name'] ?? $choice['spell_tooltip']['spell']['name'] ?? ''),
                            'description' => (string) ($choice['spell_tooltip']['description'] ?? ''),
                            'spell_id' => $cSpell,
                            'icon' => $this->spellIconUrl($game, $region, $cSpell, $locale),
                        ];
                    }
                    if ($name === '' && $choices !== []) {
                        $name = (string) ($choices[0]['name'] ?? '');
                        $desc = (string) ($choices[0]['description'] ?? '');
                        $spellId = (int) ($choices[0]['spell_id'] ?? 0);
                    }
                } elseif (!empty($rankRow['tooltip'])) {
                    $tip = $rankRow['tooltip'];
                    if ($name === '') {
                        $name = (string) ($tip['talent']['name'] ?? $tip['spell_tooltip']['spell']['name'] ?? '');
                        $desc = (string) ($tip['spell_tooltip']['description'] ?? '');
                        $spellId = (int) ($tip['spell_tooltip']['spell']['id'] ?? 0);
                    }
                }
            }
            if ($name === '' && $choices === []) {
                continue;
            }
            $minX = min($minX, $x);
            $maxX = max($maxX, $x);
            $minY = min($minY, $y);
            $maxY = max($maxY, $y);
            $shape = match ($type) {
                'ACTIVE' => 'square',
                'CHOICE' => 'choice',
                default => 'circle',
            };
            $rowData = [
                'id' => $id,
                'ids' => [$id],
                'x' => $x,
                'y' => $y,
                'row' => $row,
                'col' => $col,
                'name' => $name,
                'description' => $desc,
                'max_rank' => $maxRank,
                'rank' => 0,
                'selected' => false,
                'choice' => $type === 'CHOICE' || $choices !== [],
                'choices' => $choices,
                'type' => $type,
                'shape' => $shape,
                'spell_id' => $spellId,
                'icon' => $this->spellIconUrl($game, $region, $spellId, $locale),
                'unlocks' => array_values(array_filter(array_map('intval', $node['unlocks'] ?? []))),
            ];
            $parsed[] = $rowData;
            $byId[$id] = $rowData;
        }

        if ($parsed === []) {
            return ['nodes' => [], 'edges' => []];
        }

        $spanX = max(1, $maxX - $minX);
        $spanY = max(1, $maxY - $minY);
        $pad = 8.0; // keep nodes away from stage edges

        // Collapse same-cell nodes into one choice-looking node (in-game choice hex).
        $groups = [];
        foreach ($parsed as $node) {
            $groups[$node['row'] . ':' . $node['col']][] = $node;
        }

        $outNodes = [];
        $posById = [];
        foreach ($groups as $group) {
            $primary = $group[0];
            $ids = [];
            $icons = [];
            $names = [];
            $allChoices = $primary['choices'];
            foreach ($group as $part) {
                $ids[] = (int) $part['id'];
                if ($part['name'] !== '') {
                    $names[] = (string) $part['name'];
                }
                if (!empty($part['icon'])) {
                    $icons[] = (string) $part['icon'];
                }
                foreach ($part['choices'] as $ch) {
                    $allChoices[] = $ch;
                    if (!empty($ch['icon'])) {
                        $icons[] = (string) $ch['icon'];
                    }
                }
            }
            $names = array_values(array_unique($names));
            $icons = array_values(array_unique(array_filter($icons)));
            $isChoice = count($group) > 1 || $primary['shape'] === 'choice' || $allChoices !== [];
            $left = $pad + (($primary['x'] - $minX) / $spanX) * (100 - 2 * $pad);
            $top = $pad + (($primary['y'] - $minY) / $spanY) * (100 - 2 * $pad);
            $nodeOut = [
                'id' => (int) $primary['id'],
                'ids' => $ids,
                'left' => round($left, 2),
                'top' => round($top, 2),
                'name' => count($names) > 1 ? implode(' / ', $names) : (string) ($names[0] ?? $primary['name']),
                'description' => (string) $primary['description'],
                'max_rank' => (int) $primary['max_rank'],
                'rank' => 0,
                'selected' => false,
                'choice' => $isChoice,
                'choices' => $allChoices,
                'type' => (string) $primary['type'],
                'shape' => $isChoice ? 'choice' : (string) $primary['shape'],
                'icon' => $icons[0] ?? ($primary['icon'] ?: null),
                'icons' => array_slice($icons, 0, 2),
            ];
            $outNodes[] = $nodeOut;
            foreach ($ids as $nid) {
                $posById[(int) $nid] = [
                    'left' => $nodeOut['left'],
                    'top' => $nodeOut['top'],
                    'display_id' => (int) $nodeOut['id'],
                ];
            }
        }

        $edges = [];
        $seen = [];
        foreach ($parsed as $node) {
            $from = (int) $node['id'];
            if (!isset($posById[$from])) {
                continue;
            }
            foreach ($node['unlocks'] as $to) {
                $to = (int) $to;
                if (!isset($posById[$to])) {
                    continue;
                }
                $a = (int) $posById[$from]['display_id'];
                $b = (int) $posById[$to]['display_id'];
                if ($a === $b) {
                    continue;
                }
                $key = $a . '>' . $b;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $edges[] = [
                    'from' => $a,
                    'to' => $b,
                    'x1' => $posById[$from]['left'],
                    'y1' => $posById[$from]['top'],
                    'x2' => $posById[$to]['left'],
                    'y2' => $posById[$to]['top'],
                    'active' => false,
                ];
            }
        }

        return ['nodes' => $outNodes, 'edges' => $edges];
    }

    private function spellIconUrl(string $game, string $region, int $spellId, string $locale): ?string
    {
        if ($spellId <= 0) {
            return null;
        }
        $cacheDir = dirname(__DIR__) . '/var/cache/spells';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $file = $cacheDir . '/' . ArmoryGames::normalize($game) . '-' . $spellId . '.json';
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && (int) ($cached['expires'] ?? 0) > time()) {
                $icon = (string) ($cached['icon'] ?? '');
                return $icon !== '' ? $icon : null;
            }
        }
        $media = $this->client->getSpellMedia($game, $region, $spellId, $locale);
        $icon = null;
        foreach ($media['assets'] ?? [] as $asset) {
            if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                $icon = (string) $asset['value'];
                break;
            }
        }
        @file_put_contents($file, json_encode([
            'icon' => $icon,
            'expires' => time() + 86400 * 30,
        ]));
        return $icon;
    }


    /** @return list<array<string,mixed>> */
    private function normalizeReputations(array $reputations): array
    {
        $cats = [];
        $groups = $reputations['reputations'] ?? $reputations['factions'] ?? $reputations;
        if (!is_array($groups)) {
            return [];
        }

        // Flat list of factions → bucket under "Factions"
        $isFlat = isset($groups[0]) && is_array($groups[0]) && isset($groups[0]['faction']);
        if ($isFlat) {
            $factions = [];
            foreach ($groups as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = (string) ($row['faction']['name'] ?? $row['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $standing = (string) ($row['standing']['name'] ?? $row['standing'] ?? '');
                $value = (int) ($row['standing']['value'] ?? $row['value'] ?? 0);
                $max = (int) ($row['standing']['max'] ?? $row['max'] ?? 3000);
                $factions[] = [
                    'name' => $name,
                    'standing' => $standing,
                    'value' => $value,
                    'max' => max(1, $max),
                ];
            }
            return $factions === [] ? [] : [['name' => 'Factions', 'factions' => $factions]];
        }

        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            // Already normalized mock shape
            if (isset($group['factions']) && is_array($group['factions'])) {
                $cats[] = [
                    'name' => (string) ($group['name'] ?? 'Factions'),
                    'factions' => $group['factions'],
                ];
                continue;
            }
            $name = (string) ($group['name'] ?? $group['header'] ?? '');
            $factions = [];
            foreach ($group['reputations'] ?? $group['entries'] ?? [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $fname = (string) ($row['faction']['name'] ?? $row['name'] ?? '');
                if ($fname === '') {
                    continue;
                }
                $factions[] = [
                    'name' => $fname,
                    'standing' => (string) ($row['standing']['name'] ?? $row['standing'] ?? ''),
                    'value' => (int) ($row['standing']['value'] ?? $row['value'] ?? 0),
                    'max' => max(1, (int) ($row['standing']['max'] ?? $row['max'] ?? 3000)),
                ];
            }
            if ($factions !== []) {
                $cats[] = ['name' => $name !== '' ? $name : 'Factions', 'factions' => $factions];
            }
        }
        return $cats;
    }

    /**
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>}
     */
    private function normalizeStatistics(array $statistics): array
    {
        $groups = [];
        $byEnum = [];

        $mapStat = static function (string $enum, mixed $rawValue, ?array $details = null): array {
            $name = ucwords(strtolower(str_replace(['_', '-'], ' ', $enum)));
            $name = match (strtoupper($enum)) {
                'CRITICALSTRIKE' => 'Critical Strike',
                'ATTACKPOWER' => 'Attack Power',
                'ATTACKSPEED' => 'Attack Speed',
                'ATTACKDPS' => 'DPS',
                'SPELLPOWER' => 'Spell Power',
                'MANAREGEN' => 'Mana Regen',
                'MOVEMENTSPEED' => 'Movement Speed',
                'ITEMLEVEL' => 'Item Level',
                'BONUSARMOR' => 'Bonus Armor',
                default => $name,
            };
            $value = $rawValue;
            if (is_array($rawValue)) {
                $value = $rawValue;
            } elseif (is_float($rawValue) || is_int($rawValue)) {
                $value = ['type' => 'WHOLE', 'value' => $rawValue];
            }
            return [
                'enum' => strtoupper($enum),
                'name' => $name,
                'value' => $value,
                'details' => $details,
            ];
        };

        // Forever API shape varies; support both nested groups and flat keys.
        if (!empty($statistics['groups']) && is_array($statistics['groups'])) {
            foreach ($statistics['groups'] as $group) {
                $rows = [];
                foreach ($group['stats'] ?? [] as $stat) {
                    $enum = (string) ($stat['enum'] ?? $stat['type']['type'] ?? $stat['type'] ?? '');
                    if ($enum === '') {
                        continue;
                    }
                    $row = $mapStat($enum, $stat['value'] ?? null, $stat['details'] ?? null);
                    $rows[] = $row;
                    $byEnum[$row['enum']] = $row;
                }
                if ($rows !== []) {
                    $groups[] = [
                        'name' => (string) ($group['name'] ?? 'Stats'),
                        'stats' => $rows,
                    ];
                }
            }
        } else {
            $attrKeys = [
                'health', 'power', 'strength', 'agility', 'intellect', 'stamina', 'spirit',
                'armor', 'dodge', 'parry', 'block', 'crit', 'haste', 'mastery', 'versatility',
                'spell_power', 'attack_power', 'main_hand_dps', 'main_hand_damage_min', 'main_hand_damage_max',
            ];
            $rows = [];
            foreach ($attrKeys as $key) {
                if (!array_key_exists($key, $statistics)) {
                    continue;
                }
                $val = $statistics[$key];
                if (is_array($val) && isset($val['effective'])) {
                    $enum = strtoupper(str_replace('_', '', $key));
                    if ($key === 'crit') {
                        $enum = 'CRITICALSTRIKE';
                    }
                    if ($key === 'power') {
                        $enum = 'MANA';
                    }
                    $row = $mapStat($enum, ['type' => 'WHOLE', 'value' => $val['effective']]);
                    $rows[] = $row;
                    $byEnum[$row['enum']] = $row;
                } elseif (is_numeric($val)) {
                    $enum = strtoupper(str_replace('_', '', $key));
                    $row = $mapStat($enum, ['type' => 'WHOLE', 'value' => $val]);
                    $rows[] = $row;
                    $byEnum[$row['enum']] = $row;
                }
            }
            if ($rows !== []) {
                $groups[] = ['name' => 'Attributes', 'stats' => $rows];
            }
        }

        $overviewOrder = ['HEALTH', 'MANA', 'STRENGTH', 'INTELLECT', 'AGILITY', 'STAMINA', 'CRITICALSTRIKE', 'SPIRIT'];
        $overview = [];
        foreach ($overviewOrder as $enum) {
            if (isset($byEnum[$enum])) {
                $overview[] = $byEnum[$enum];
            }
        }
        if ($overview === [] && $groups !== []) {
            foreach ($groups as $group) {
                foreach ($group['stats'] as $stat) {
                    $overview[] = $stat;
                    if (count($overview) >= 8) {
                        break 2;
                    }
                }
            }
        }

        return [$groups, $overview];
    }

    /** @return list<array<string,mixed>> */
    private function normalizeProfessions(
        array $professions,
        string $region,
        string $renderHost = '',
        string $game = 'forever',
        string $locale = 'en_US'
    ): array {
        if ($renderHost === '') {
            $renderHost = 'forever-' . $region;
        }
        $rows = [];
        $add = function (array $prof, bool $primary) use (&$rows, $renderHost, $game, $region, $locale): void {
            // Retail lists expansion tiers newest-first; Forever usually has one tier.
            // Prefer the newest tier that still has room to rank, else the newest with points.
            $bestTier = null;
            $newestWithPoints = null;
            foreach ($prof['tiers'] ?? [] as $tier) {
                if (!is_array($tier)) {
                    continue;
                }
                $pts = (int) ($tier['skill_points'] ?? $tier['skillPoints'] ?? 0);
                $maxPts = (int) ($tier['max_skill_points'] ?? $tier['maxSkillPoints'] ?? 0);
                if ($newestWithPoints === null && $pts > 0) {
                    $newestWithPoints = $tier;
                }
                if ($pts > 0 && $maxPts > 0 && $pts < $maxPts) {
                    $bestTier = $tier;
                    break;
                }
            }
            if ($bestTier === null) {
                $bestTier = $newestWithPoints;
            }
            if ($bestTier === null && isset($prof['tiers'][0]) && is_array($prof['tiers'][0])) {
                $bestTier = $prof['tiers'][0];
            }
            $skill = (int) ($bestTier['skill_points'] ?? $bestTier['skillPoints'] ?? $prof['skill_points'] ?? $prof['rank'] ?? 0);
            $max = (int) ($bestTier['max_skill_points'] ?? $bestTier['maxSkillPoints'] ?? $prof['max_skill_points'] ?? $prof['max_rank'] ?? 75);
            $tierName = (string) ($bestTier['tier']['name'] ?? $bestTier['name'] ?? '');
            $icon = null;
            if (!empty($prof['icon']['url'])) {
                $icon = (string) $prof['icon']['url'];
            } elseif (!empty($prof['media']['assets'][0]['value'])) {
                $icon = (string) $prof['media']['assets'][0]['value'];
            }
            $id = (int) ($prof['profession']['id'] ?? $prof['id'] ?? 0);
            $name = (string) ($prof['profession']['name'] ?? $prof['name'] ?? 'Profession');
            if ($icon === null && $id > 0) {
                $media = $this->client->getProfessionMedia($game, $region, $id, $locale);
                foreach ($media['assets'] ?? [] as $asset) {
                    if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                        $icon = (string) $asset['value'];
                        break;
                    }
                }
            }
            if ($icon === null && $id > 0) {
                // Numeric icon file fallbacks (work on Forever + retail render CDNs).
                $fallback = [
                    164 => 136241, 165 => 133611, 171 => 136240, 182 => 136246, 185 => 133971,
                    186 => 136248, 197 => 136249, 202 => 136243, 333 => 136244, 356 => 136245,
                    393 => 134366, 755 => 134071, 773 => 237171,
                ];
                if (isset($fallback[$id])) {
                    $icon = 'https://render.worldofwarcraft.com/' . $renderHost . '/icons/56/' . $fallback[$id] . '.jpg';
                }
            }
            $allTiers = [];
            foreach ($prof['tiers'] ?? [] as $tier) {
                if (!is_array($tier)) {
                    continue;
                }
                $allTiers[] = [
                    'name' => (string) ($tier['tier']['name'] ?? $tier['name'] ?? ''),
                    'skill' => (int) ($tier['skill_points'] ?? $tier['skillPoints'] ?? 0),
                    'max' => max(1, (int) ($tier['max_skill_points'] ?? $tier['maxSkillPoints'] ?? 1)),
                ];
            }
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'tier' => $tierName,
                'icon' => $icon,
                'skill' => $skill,
                'max' => max(1, $max),
                'primary' => $primary,
                'tiers' => $allTiers,
            ];
        };

        foreach ($professions['primaries'] ?? [] as $prof) {
            if (is_array($prof)) {
                $add($prof, true);
            }
        }
        foreach ($professions['secondaries'] ?? [] as $prof) {
            if (is_array($prof)) {
                $add($prof, false);
            }
        }
        // Alternate API shape: primary / secondary arrays with nested profession
        foreach ($professions['primary'] ?? [] as $prof) {
            if (is_array($prof)) {
                $add($prof, true);
            }
        }
        foreach ($professions['secondary'] ?? [] as $prof) {
            if (is_array($prof)) {
                $add($prof, false);
            }
        }

        return $rows;
    }
}
