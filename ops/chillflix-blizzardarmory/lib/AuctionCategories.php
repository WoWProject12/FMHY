<?php
declare(strict_types=1);

/**
 * Classic / TBC-style Auction House browse categories (expandable plates).
 */
final class AuctionCategories
{
    /**
     * @return list<array{id:string,label:string,class:string,subs:list<array{id:string,label:string,subclass:string}>}>
     */
    public static function tree(): array
    {
        return [
            self::cat('weapon', 'Weapon', 'Weapon', [
                ['One-Handed Axes', 'One-Handed Axe'],
                ['Two-Handed Axes', 'Two-Handed Axe'],
                ['Bows', 'Bow'],
                ['Guns', 'Gun'],
                ['One-Handed Maces', 'One-Handed Mace'],
                ['Two-Handed Maces', 'Two-Handed Mace'],
                ['Polearms', 'Polearm'],
                ['One-Handed Swords', 'One-Handed Sword'],
                ['Two-Handed Swords', 'Two-Handed Sword'],
                ['Staves', 'Staff'],
                ['Fist Weapons', 'Fist Weapon'],
                ['Miscellaneous', 'Miscellaneous'],
                ['Daggers', 'Dagger'],
                ['Thrown', 'Thrown'],
                ['Crossbows', 'Crossbow'],
                ['Wands', 'Wand'],
                ['Fishing Poles', 'Fishing Pole'],
            ]),
            self::cat('armor', 'Armor', 'Armor', [
                ['Miscellaneous', 'Miscellaneous'],
                ['Cloth', 'Cloth'],
                ['Leather', 'Leather'],
                ['Mail', 'Mail'],
                ['Plate', 'Plate'],
                ['Shields', 'Shield'],
                ['Librams', 'Libram'],
                ['Idols', 'Idol'],
                ['Totems', 'Totem'],
                ['Sigils', 'Sigil'],
            ]),
            self::cat('container', 'Container', 'Container', [
                ['Bag', 'Bag'],
                ['Soul Bag', 'Soul Bag'],
                ['Herb Bag', 'Herb Bag'],
                ['Enchanting Bag', 'Enchanting Bag'],
                ['Engineering Bag', 'Engineering Bag'],
                ['Gem Bag', 'Gem Bag'],
                ['Mining Bag', 'Mining Bag'],
                ['Leatherworking Bag', 'Leatherworking Bag'],
            ]),
            self::cat('consumable', 'Consumable', 'Consumable', [
                ['Food & Drink', 'Food & Drink'],
                ['Potion', 'Potion'],
                ['Elixir', 'Elixir'],
                ['Flask', 'Flask'],
                ['Bandage', 'Bandage'],
                ['Item Enhancement', 'Item Enhancement'],
                ['Scroll', 'Scroll'],
                ['Other', 'Other'],
            ]),
            self::cat('tradegoods', 'Trade Goods', 'Trade Goods', [
                ['Elemental', 'Elemental'],
                ['Cloth', 'Cloth'],
                ['Leather', 'Leather'],
                ['Metal & Stone', 'Metal & Stone'],
                ['Meat', 'Meat'],
                ['Herb', 'Herb'],
                ['Enchanting', 'Enchanting'],
                ['Jewelcrafting', 'Jewelcrafting'],
                ['Parts', 'Parts'],
                ['Devices', 'Devices'],
                ['Explosives', 'Explosives'],
                ['Materials', 'Materials'],
                ['Other', 'Other'],
            ]),
            self::cat('projectile', 'Projectile', 'Projectile', [
                ['Arrow', 'Arrow'],
                ['Bullet', 'Bullet'],
            ]),
            self::cat('quiver', 'Quiver', 'Quiver', [
                ['Quiver', 'Quiver'],
                ['Ammo Pouch', 'Ammo Pouch'],
            ]),
            self::cat('recipe', 'Recipe', 'Recipe', [
                ['Book', 'Book'],
                ['Leatherworking', 'Leatherworking'],
                ['Tailoring', 'Tailoring'],
                ['Engineering', 'Engineering'],
                ['Blacksmithing', 'Blacksmithing'],
                ['Cooking', 'Cooking'],
                ['Alchemy', 'Alchemy'],
                ['First Aid', 'First Aid'],
                ['Enchanting', 'Enchanting'],
                ['Fishing', 'Fishing'],
                ['Jewelcrafting', 'Jewelcrafting'],
            ]),
            self::cat('reagent', 'Reagent', 'Reagent', [
                ['Reagent', 'Reagent'],
            ]),
            self::cat('gem', 'Gem', 'Gem', [
                ['Red', 'Red'],
                ['Blue', 'Blue'],
                ['Yellow', 'Yellow'],
                ['Purple', 'Purple'],
                ['Green', 'Green'],
                ['Orange', 'Orange'],
                ['Meta', 'Meta'],
                ['Simple', 'Simple'],
                ['Prismatic', 'Prismatic'],
            ]),
            self::cat('misc', 'Miscellaneous', 'Miscellaneous', [
                ['Junk', 'Junk'],
                ['Reagent', 'Reagent'],
                ['Pet', 'Pet'],
                ['Holiday', 'Holiday'],
                ['Other', 'Other'],
                ['Mount', 'Mount'],
            ]),
        ];
    }

    /**
     * @param list<array{0:string,1:string}> $subs label => subclass match
     * @return array{id:string,label:string,class:string,subs:list<array{id:string,label:string,subclass:string}>}
     */
    private static function cat(string $id, string $label, string $class, array $subs): array
    {
        $out = [];
        foreach ($subs as $i => $pair) {
            $out[] = [
                'id' => $id . '-' . $i,
                'label' => $pair[0],
                'subclass' => $pair[1],
            ];
        }
        return [
            'id' => $id,
            'label' => $label,
            'class' => $class,
            'subs' => $out,
        ];
    }

    public static function matches(string $itemClass, string $itemSubclass, string $wantClass, string $wantSubclass): bool
    {
        $wantClass = trim($wantClass);
        $wantSubclass = trim($wantSubclass);
        if ($wantClass === '' && $wantSubclass === '') {
            return true;
        }
        $ic = mb_strtolower(trim($itemClass), 'UTF-8');
        $is = mb_strtolower(trim($itemSubclass), 'UTF-8');
        $wc = mb_strtolower($wantClass, 'UTF-8');
        $ws = mb_strtolower($wantSubclass, 'UTF-8');

        if ($wc !== '' && $ic !== $wc && !str_contains($ic, $wc) && !str_contains($wc, $ic)) {
            // Allow plural drift: "Trade Goods" vs empty on some locales
            return false;
        }
        if ($ws === '') {
            return true;
        }
        if ($is === $ws || str_contains($is, $ws) || str_contains($ws, $is)) {
            return true;
        }
        // One-Handed Sword vs One-Handed Swords
        $isNorm = rtrim($is, 's');
        $wsNorm = rtrim($ws, 's');
        return $isNorm !== '' && ($isNorm === $wsNorm || str_contains($isNorm, $wsNorm) || str_contains($wsNorm, $isNorm));
    }
}
