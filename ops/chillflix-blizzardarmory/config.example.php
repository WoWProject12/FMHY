<?php
declare(strict_types=1);

/**
 * Copy to config.php or set env vars.
 * Create a client at https://develop.battle.net/access/clients
 * (Client Credentials — Game Data + Profile).
 */
return [
    'base_path' => '/blizzardarmory',
    'site_name' => 'HiddenArmory',
    'blizzard_client_id' => getenv('BLIZZARD_CLIENT_ID') ?: '',
    'blizzard_client_secret' => getenv('BLIZZARD_CLIENT_SECRET') ?: '',
    // Warcraft Logs API v1 key (https://www.warcraftlogs.com/api/clients/) — Retail Pop raid half.
    'warcraftlogs_api_key' => getenv('WARCRAFTLOGS_API_KEY') ?: '',
    'default_region' => 'all',
    'default_locale' => 'en_GB',
    'cache_ttl_seconds' => 600,
    'character_cache_ttl_seconds' => 900,
    'cache_dir' => __DIR__ . '/var/cache',
    'asset_version' => '203',
    // Optional dedicated secret for /h/{token} hidden share links.
    // 'hidden_share_secret' => 'change-me',
];
