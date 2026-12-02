<?php
declare(strict_types=1);

/**
 * Separated Blizzard profile “armories” that share the same Forever UI.
 */
final class ArmoryGames
{
    /**
     * @return array<string, array{
     *   id:string,label:string,short:string,requires_realm:bool,
     *   profile:string,static:string,render:string,viewer:string
     * }>
     */
    public static function all(): array
    {
        return [
            'forever' => [
                'id' => 'forever',
                'label' => 'Forever',
                'short' => 'Forever',
                'requires_realm' => false,
                'profile' => 'profile-forever',
                'static' => 'static-forever',
                'render' => 'forever',
                'viewer' => 'live',
            ],
            'retail' => [
                'id' => 'retail',
                'label' => 'Midnight',
                'short' => 'Midnight',
                'requires_realm' => true,
                'profile' => 'profile',
                'static' => 'static',
                'render' => '',
                'viewer' => 'live',
            ],
            'classic' => [
                'id' => 'classic',
                'label' => 'Classic Era',
                'short' => 'Era',
                'requires_realm' => true,
                'profile' => 'profile-classic1x',
                'static' => 'static-classic1x',
                'render' => 'classic',
                'viewer' => 'classic',
            ],
            'mop' => [
                'id' => 'mop',
                'label' => 'Mists of Pandaria',
                'short' => 'MoP',
                'requires_realm' => true,
                'profile' => 'profile-classic',
                'static' => 'static-classic',
                'render' => 'classic',
                'viewer' => 'classic',
            ],
            'anniversary' => [
                'id' => 'anniversary',
                'label' => 'Anniversary',
                'short' => 'Anniversary',
                'requires_realm' => true,
                'profile' => 'profile-classicann',
                'static' => 'static-classicann',
                'render' => 'classic',
                'viewer' => 'classic',
            ],
        ];
    }

    public static function get(string $id): ?array
    {
        $id = strtolower(trim($id));
        $all = self::all();
        return $all[$id] ?? null;
    }

    public static function normalize(string $raw): string
    {
        $id = strtolower(trim($raw));
        return self::get($id) !== null ? $id : 'forever';
    }

    public static function profileNamespace(string $game, string $region): string
    {
        $g = self::get(self::normalize($game));
        $prefix = (string) ($g['profile'] ?? 'profile-forever');
        return $prefix === 'profile' ? 'profile-' . $region : $prefix . '-' . $region;
    }

    public static function staticNamespace(string $game, string $region): string
    {
        $g = self::get(self::normalize($game));
        $prefix = (string) ($g['static'] ?? 'static-forever');
        return $prefix === 'static' ? 'static-' . $region : $prefix . '-' . $region;
    }

    public static function dynamicNamespace(string $game, string $region): string
    {
        $region = ba_region($region);
        if ($region === 'all') {
            $region = 'eu';
        }
        return match (self::normalize($game)) {
            'retail' => 'dynamic-' . $region,
            'classic' => 'dynamic-classic1x-' . $region,
            'mop' => 'dynamic-classic-' . $region,
            'anniversary' => 'dynamic-classicann-' . $region,
            default => 'dynamic-forever-' . $region,
        };
    }

    /** Forever has no connected-realm AH API. */
    public static function supportsAuctionHouse(string $game): bool
    {
        return in_array(self::normalize($game), ['retail', 'classic', 'mop', 'anniversary'], true);
    }

    /** Era / Anniversary expose Alliance / Horde / Blackwater houses. */
    public static function hasFactionAuctionHouses(string $game): bool
    {
        return in_array(self::normalize($game), ['classic', 'anniversary'], true);
    }

    /** Retail region-wide commodity AH. */
    public static function hasCommodities(string $game): bool
    {
        return self::normalize($game) === 'retail';
    }

    /** Wowhead search path prefix for item name suggestions. */
    public static function wowheadSearchPath(string $game): string
    {
        return match (self::normalize($game)) {
            'retail' => '',
            'mop' => '/mop-classic',
            'anniversary' => '/classic',
            'classic' => '/classic',
            default => '/classic',
        };
    }

    public static function requiresRealm(string $game): bool
    {
        $g = self::get(self::normalize($game));
        return !empty($g['requires_realm']);
    }

    public static function viewerEnv(string $game): string
    {
        $g = self::get(self::normalize($game));
        return (string) ($g['viewer'] ?? 'live');
    }

    /** CDN folder prefix used in render.worldofwarcraft.com/{prefix}-{region}/… */
    public static function renderPrefix(string $game, string $region): string
    {
        $g = self::get(self::normalize($game));
        $kind = (string) ($g['render'] ?? 'forever');
        if ($kind === '') {
            return $region;
        }
        return $kind . '-' . $region;
    }

    public static function characterPath(string $game, string $region, string $nameOrSlug, string $realm = ''): string
    {
        $game = self::normalize($game);
        if (!self::requiresRealm($game)) {
            return '/profile/wow/character/' . rawurlencode($nameOrSlug);
        }
        $realm = ba_realm_slug($realm);
        $name = ba_character_name($nameOrSlug);
        return '/profile/wow/character/' . rawurlencode($realm) . '/' . rawurlencode($name);
    }

    public static function characterUrl(string $game, string $region, string $nameOrSlug, string $realm = ''): string
    {
        $game = self::normalize($game);
        $region = ba_region($region);
        if ($region === 'all') {
            $region = 'eu';
        }
        if (!self::requiresRealm($game)) {
            return ba_url('/' . $game . '/' . $region . '/' . ba_character_slug($nameOrSlug));
        }
        return ba_url(
            '/' . $game . '/' . $region . '/' . ba_realm_slug($realm) . '/' . ba_character_name($nameOrSlug)
        );
    }

    /**
     * Path segment on worldofwarcraft.blizzard.com for public armory HTML search.
     * forever → forever, retail → modern, classic(Era) → classic1x, mop → classic, anniversary → classicann
     */
    public static function websiteArmoryGame(string $game): string
    {
        return match (self::normalize($game)) {
            'forever' => 'forever',
            'classic' => 'classic1x',
            'mop' => 'classic',
            'anniversary' => 'classicann',
            default => 'modern',
        };
    }

    /** Games that should use Blizzard website armory HTML (not Raider.IO retail). */
    public static function usesWebsiteArmorySearch(string $game): bool
    {
        return in_array(self::normalize($game), ['forever', 'classic', 'mop', 'anniversary'], true);
    }
}
