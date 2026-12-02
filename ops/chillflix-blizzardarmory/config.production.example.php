<?php
declare(strict_types=1);

/**
 * Example production config for chillflix reverse-proxy deploy.
 * Copy to config.php on the server (do not rsync over it from local).
 */
return [
    'base_path' => '/blizzardarmory',
    'site_name' => 'HiddenArmory',
    'blizzard_client_id' => getenv('BLIZZARD_CLIENT_ID') ?: '',
    'blizzard_client_secret' => getenv('BLIZZARD_CLIENT_SECRET') ?: '',
    'default_region' => 'eu',
    'default_locale' => 'en_GB',
    'cache_ttl_seconds' => 600,
    'character_cache_ttl_seconds' => 900,
    'cache_dir' => __DIR__ . '/var/cache',
    'warcraftlogs_api_key' => getenv('WARCRAFTLOGS_API_KEY') ?: '',
    'asset_version' => '169',
];
