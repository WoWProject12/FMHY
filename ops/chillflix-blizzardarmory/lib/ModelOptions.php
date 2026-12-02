<?php
declare(strict_types=1);

/**
 * Build ZamModelViewer / wow-model-viewer character options
 * from race/gender + equipped item display IDs.
 */
final class ModelOptions
{
    /** Paperdoll slot / inventory_type → model-viewer slot id */
    private const SLOT_MAP = [
        'HEAD' => 1,
        'SHOULDER' => 3,
        'SHIRT' => 4,
        'CHEST' => 5,
        'ROBE' => 20,
        'WAIST' => 6,
        'LEGS' => 7,
        'FEET' => 8,
        'WRIST' => 9,
        'HANDS' => 10,
        'BACK' => 16, // WH.Wow.Item.INVENTORY_TYPE_BACK (15 is ranged)
        'CLOAK' => 16,
        'MAIN_HAND' => 21,
        'OFF_HAND' => 22,
        'ONE_HAND' => 13,
        'WEAPON' => 13,
        'TWOHWEAPON' => 17,
        'TWO_HAND' => 17,
        'SHIELD' => 14,
        'HOLDABLE' => 23,
        'RANGED' => 15,
        'RANGEDRIGHT' => 26,
        'RANGED_RIGHT' => 26,
        'THROWN' => 25,
        'TABARD' => 19,
    ];

    /** Race name → wow race id (classic + retail / allied races) */
    private const RACES = [
        'human' => 1,
        'orc' => 2,
        'dwarf' => 3,
        'night elf' => 4,
        'nightelf' => 4,
        'undead' => 5,
        'forsaken' => 5,
        'tauren' => 6,
        'gnome' => 7,
        'troll' => 8,
        'goblin' => 9,
        'blood elf' => 10,
        'bloodelf' => 10,
        'draenei' => 11,
        'worgen' => 22,
        'pandaren' => 24,
        'alliance pandaren' => 25,
        'horde pandaren' => 26,
        'nightborne' => 27,
        'highmountain tauren' => 28,
        'void elf' => 29,
        'lightforged draenei' => 30,
        'zandalari troll' => 31,
        'kul tiran' => 32,
        'dark iron dwarf' => 34,
        'vulpera' => 35,
        'maghar orc' => 36,
        "mag'har orc" => 36,
        'mechagnome' => 37,
        'megagon' => 37, // slang / mishear for Mechagnome
        'dracthyr' => 52,
        'earthen' => 84,
        'earthen dwarf' => 84,
    ];

    /**
     * Zam / wow.zamimg ChrModelId for races where id ≠ race*2-1+gender.
     * Key: "{raceId}_{gender}" → ChrModelId used under meta/character/{id}.json
     *
     * @var array<string,int>
     */
    private const CHR_MODEL_IDS = [
        // Dracthyr dragon / unaltered visuals (Alliance 52, Horde 70, unaltered 75/76)
        '52_0' => 89,
        '52_1' => 128, // no female dragon meta — visage/unaltered female
        '70_0' => 89,
        '70_1' => 128,
        '75_0' => 127,
        '75_1' => 128,
        '76_0' => 127,
        '76_1' => 128,
        // Earthen
        '84_0' => 195,
        '84_1' => 196,
        // Pandaren faction race ids share the base Pandaren ChrModelIds
        '25_0' => 47,
        '25_1' => 48,
        '26_0' => 47,
        '26_1' => 48,
    ];

    /**
     * @param 'transmog'|'real' $appearance
     */
    public static function fromCharacter(array $character, string $appearance = 'transmog'): array
    {
        $raceName = strtolower((string) ($character['race'] ?? 'human'));
        $genderName = strtolower((string) ($character['gender'] ?? 'male'));
        $race = (int) ($character['race_id'] ?? 0);
        if ($race <= 0) {
            $race = self::RACES[$raceName] ?? 1;
        }
        if (array_key_exists('gender_id', $character) && $character['gender_id'] !== null && $character['gender_id'] !== '') {
            $gender = (int) $character['gender_id'] > 0 ? 1 : 0;
        } else {
            $gender = str_contains($genderName, 'female') ? 1 : 0;
        }
        $appearance = $appearance === 'real' ? 'real' : 'transmog';

        $items = [];
        /** @var array<int,int> slot → real display id (fallback when transmog lacks this race) */
        $itemFallbacks = [];
        foreach ($character['equipment'] ?? [] as $eq) {
            $slot = strtoupper((string) ($eq['slot'] ?? ''));
            $inv = strtoupper((string) ($eq['inventory_type'] ?? ''));
            $displayId = $appearance === 'real'
                ? (int) ($eq['display_id_real'] ?? $eq['display_id'] ?? 0)
                : (int) ($eq['display_id_mog'] ?? $eq['display_id'] ?? 0);
            $realId = (int) ($eq['display_id_real'] ?? $eq['display_id'] ?? 0);
            // Skip jewelry / trinkets — not rendered on body
            if (in_array($slot, ['NECK', 'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2'], true)) {
                continue;
            }
            if ($displayId <= 0) {
                continue;
            }
            // Prefer inventory_type (retail bows are MAIN_HAND slot + RANGED inv type).
            $mvSlot = self::SLOT_MAP[$inv] ?? self::SLOT_MAP[$slot] ?? null;
            if ($mvSlot === null) {
                continue;
            }
            $items[] = [$mvSlot, $displayId];
            if ($appearance === 'transmog' && $realId > 0 && $realId !== $displayId) {
                $itemFallbacks[$mvSlot] = $realId;
            }
        }

        // Resolve unsupported transmog meshes on the server so the browser can
        // start generateModels immediately (no armor-meta round-trip first).
        $items = self::resolveItemsForRace($items, $itemFallbacks, $race);

        $look = self::defaultAppearance($race, $gender);
        $chrModelId = self::chrModelId($race, $gender);
        // wow-model-viewer loads meta/character/{race*2-1+gender}.json — remap
        // race so that formula hits the real Zam ChrModelId for modern races.
        $viewerRace = self::viewerRaceForChrModel($chrModelId, $gender);

        $customizations = [];
        foreach ($character['viewer_customizations'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $optionId = (int) ($row['optionId'] ?? $row['option_id'] ?? 0);
            $choiceId = (int) ($row['choiceId'] ?? $row['choice_id'] ?? 0);
            if ($optionId <= 0 || $choiceId <= 0) {
                continue;
            }
            $customizations[] = [
                'optionId' => $optionId,
                'choiceId' => $choiceId,
            ];
        }

        $out = array_merge($look, [
            'race' => $viewerRace,
            'race_id' => $race,
            'gender' => $gender,
            'chr_model_id' => $chrModelId,
            'items' => $items,
            'armor_resolved' => true,
        ]);
        if ($customizations !== []) {
            $out['customizations'] = $customizations;
        }
        return $out;
    }

    /** Armor inventory slots that use meta/armor/{slot}/{display}.json */
    private const ARMOR_SLOTS = [
        1 => true, 3 => true, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true,
        9 => true, 10 => true, 16 => true, 19 => true, 20 => true,
    ];

    /**
     * Swap/drop armor displays that lack a mesh for this race (cached Zam meta).
     *
     * @param list<array{0:int,1:int}> $items
     * @param array<int,int> $fallbacks
     * @return list<array{0:int,1:int}>
     */
    private static function resolveItemsForRace(array $items, array $fallbacks, int $race): array
    {
        if ($race <= 0 || $items === []) {
            return $items;
        }
        $needed = [];
        foreach ($items as $pair) {
            $slot = (int) ($pair[0] ?? 0);
            $displayId = (int) ($pair[1] ?? 0);
            if ($slot <= 0 || $displayId <= 0 || !isset(self::ARMOR_SLOTS[$slot])) {
                continue;
            }
            $needed[$slot . ':' . $displayId] = [$slot, $displayId];
            $fb = (int) ($fallbacks[$slot] ?? 0);
            if ($fb > 0 && $fb !== $displayId) {
                $needed[$slot . ':' . $fb] = [$slot, $fb];
            }
        }
        $meta = self::fetchArmorRaceMeta(array_values($needed));
        $out = [];
        foreach ($items as $pair) {
            $slot = (int) ($pair[0] ?? 0);
            $displayId = (int) ($pair[1] ?? 0);
            if ($slot <= 0 || $displayId <= 0 || !isset(self::ARMOR_SLOTS[$slot])) {
                $out[] = [$slot, $displayId];
                continue;
            }
            $support = self::classifyArmorSupport($meta[$slot . ':' . $displayId] ?? null, $race, $slot);
            if ($support === 'yes' || $support === 'texture') {
                $out[] = [$slot, $displayId];
                continue;
            }
            $fb = (int) ($fallbacks[$slot] ?? 0);
            if ($fb > 0 && $fb !== $displayId) {
                $fbSupport = self::classifyArmorSupport($meta[$slot . ':' . $fb] ?? null, $race, $slot);
                if ($fbSupport === 'yes' || $fbSupport === 'texture') {
                    $out[] = [$slot, $fb];
                    continue;
                }
            }
            // Omit — leave geosets for race customizations (e.g. Mechagnome limbs).
        }
        return $out;
    }

    /**
     * @param list<array{0:int,1:int}> $pairs
     * @return array<string, array{has_models:bool,races:list<int>}>
     */
    private static function fetchArmorRaceMeta(array $pairs): array
    {
        $dir = dirname(__DIR__) . '/var/cache/armor-race';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $out = [];
        $miss = [];
        foreach ($pairs as $pair) {
            $slot = (int) $pair[0];
            $displayId = (int) $pair[1];
            $key = $slot . ':' . $displayId;
            $file = $dir . '/' . $slot . '-' . $displayId . '.json';
            if (is_file($file) && filemtime($file) > time() - 86400 * 14) {
                $cached = json_decode((string) file_get_contents($file), true);
                if (is_array($cached)) {
                    $out[$key] = [
                        'has_models' => !empty($cached['has_models']),
                        'races' => array_map('intval', $cached['races'] ?? []),
                    ];
                    continue;
                }
            }
            // Reuse /mv/ disk cache when the browser already warmed this meta.
            $rel = 'modelviewer/live/meta/armor/' . $slot . '/' . $displayId . '.json';
            $mvFile = dirname(__DIR__) . '/var/cache/mv/' . md5($rel) . '.bin';
            if (is_file($mvFile)) {
                $parsed = self::parseArmorRaceMeta((string) file_get_contents($mvFile));
                if ($parsed !== null) {
                    $out[$key] = $parsed;
                    @file_put_contents($file, json_encode($parsed));
                    continue;
                }
            }
            $miss[$key] = [$slot, $displayId, $file];
        }
        if ($miss === [] || !function_exists('curl_multi_init')) {
            return $out;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($miss as $key => [$slot, $displayId, $file]) {
            $url = 'https://wow.zamimg.com/modelviewer/live/meta/armor/' . $slot . '/' . $displayId . '.json';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Mozilla/5.0',
                    'Accept: application/json',
                    'Referer: https://www.wowhead.com/modelviewer',
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int) $ch] = [$key, $ch, $file];
        }
        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running);
        foreach ($handles as [$key, $ch, $file]) {
            $body = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $parsed = ($code >= 200 && $code < 300 && is_string($body))
                ? self::parseArmorRaceMeta($body)
                : null;
            if ($parsed === null) {
                $parsed = ['has_models' => false, 'races' => []];
            }
            $out[$key] = $parsed;
            @file_put_contents($file, json_encode($parsed));
        }
        curl_multi_close($mh);
        return $out;
    }

    /** @return array{has_models:bool,races:list<int>}|null */
    private static function parseArmorRaceMeta(string $body): ?array
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return null;
        }
        $mf = $json['ModelFiles'] ?? null;
        if (!is_array($mf) || $mf === []) {
            return ['has_models' => false, 'races' => []];
        }
        $races = [];
        foreach ($mf as $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $races[] = (int) ($row['Race'] ?? -1);
            }
        }
        return [
            'has_models' => true,
            'races' => array_values(array_unique($races)),
        ];
    }

    /**
     * @param array{has_models:bool,races:list<int>}|null $meta
     * @return 'yes'|'no'|'texture'|'unknown'
     */
    private static function classifyArmorSupport(?array $meta, int $race, int $slot): string
    {
        if ($meta === null) {
            return 'unknown';
        }
        if (empty($meta['has_models'])) {
            // Geoset-only boots/pants blank Mechagnome Leg Upgrade — treat as unsupported.
            if (($slot === 7 || $slot === 8) && $race === 37) {
                return 'no';
            }
            return 'texture';
        }
        $races = $meta['races'] ?? [];
        if (in_array($race, $races, true) || in_array(0, $races, true)) {
            return 'yes';
        }
        return 'no';
    }

    public static function chrModelId(int $race, int $gender): int
    {
        $gender = $gender > 0 ? 1 : 0;
        $key = $race . '_' . $gender;
        if (isset(self::CHR_MODEL_IDS[$key])) {
            return self::CHR_MODEL_IDS[$key];
        }
        return $race * 2 - 1 + $gender;
    }

    /** Invert Zam id = race*2-1+gender for the viewer race field. */
    public static function viewerRaceForChrModel(int $chrModelId, int $gender): int
    {
        $gender = $gender > 0 ? 1 : 0;
        $synthetic = (int) (($chrModelId + 1 - $gender) / 2);
        return $synthetic > 0 ? $synthetic : 1;
    }

    private static function defaultAppearance(int $race, int $gender): array
    {
        // Undead male defaults (Endora / official Forever armory)
        if ($race === 5 && $gender === 0) {
            return [
                'skin' => 2,
                'face' => 1,
                'hairStyle' => 2,
                'hairColor' => 1,
                'facialStyle' => 1,
            ];
        }
        // Undead female
        if ($race === 5 && $gender === 1) {
            return [
                'skin' => 2,
                'face' => 1,
                'hairStyle' => 4,
                'hairColor' => 1,
                'facialStyle' => 0,
            ];
        }
        return [
            'skin' => 0,
            'face' => 0,
            'hairStyle' => 0,
            'hairColor' => 0,
            'facialStyle' => 0,
        ];
    }
}
