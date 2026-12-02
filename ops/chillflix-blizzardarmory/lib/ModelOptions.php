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
        foreach ($character['equipment'] ?? [] as $eq) {
            $slot = strtoupper((string) ($eq['slot'] ?? ''));
            $inv = strtoupper((string) ($eq['inventory_type'] ?? ''));
            $displayId = $appearance === 'real'
                ? (int) ($eq['display_id_real'] ?? $eq['display_id'] ?? 0)
                : (int) ($eq['display_id_mog'] ?? $eq['display_id'] ?? 0);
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
        }

        $look = self::defaultAppearance($race, $gender);
        $chrModelId = self::chrModelId($race, $gender);
        // wow-model-viewer loads meta/character/{race*2-1+gender}.json — remap
        // race so that formula hits the real Zam ChrModelId for modern races.
        $viewerRace = self::viewerRaceForChrModel($chrModelId, $gender);

        $customizations = [];
        $hasLegUpgrade = false;
        foreach ($character['viewer_customizations'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $optionId = (int) ($row['optionId'] ?? $row['option_id'] ?? 0);
            $choiceId = (int) ($row['choiceId'] ?? $row['choice_id'] ?? 0);
            if ($optionId <= 0 || $choiceId <= 0) {
                continue;
            }
            if ($optionId === 367) {
                $hasLegUpgrade = true;
            }
            $customizations[] = [
                'optionId' => $optionId,
                'choiceId' => $choiceId,
            ];
        }

        // Mechagnome Leg Upgrade uses collection leg meshes. Pants/boots that lack a
        // race-37 ModelFiles entry still hide those geosets → invisible lower body.
        if ($race === 37 && $hasLegUpgrade) {
            $items = array_values(array_filter(
                $items,
                static fn(array $pair): bool => !in_array((int) ($pair[0] ?? 0), [7, 8], true)
            ));
        }

        $out = array_merge($look, [
            'race' => $viewerRace,
            'race_id' => $race,
            'gender' => $gender,
            'chr_model_id' => $chrModelId,
            'items' => $items,
        ]);
        if ($customizations !== []) {
            $out['customizations'] = $customizations;
        }
        return $out;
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
