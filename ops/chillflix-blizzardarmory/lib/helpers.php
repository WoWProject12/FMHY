<?php
declare(strict_types=1);

function ba_config(): array
{
    static $cfg;
    if ($cfg !== null) {
        return $cfg;
    }
    $file = dirname(__DIR__) . '/config.php';
    $cfg = is_file($file) ? (require $file) : (require dirname(__DIR__) . '/config.example.php');
    $cfg['blizzard_client_id'] = getenv('BLIZZARD_CLIENT_ID') ?: (string) ($cfg['blizzard_client_id'] ?? '');
    $cfg['blizzard_client_secret'] = getenv('BLIZZARD_CLIENT_SECRET') ?: (string) ($cfg['blizzard_client_secret'] ?? '');
    return $cfg;
}

function ba_e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ba_base(): string
{
    $base = rtrim((string) (ba_config()['base_path'] ?? ''), '/');
    return $base === '' ? '' : $base;
}

function ba_url(string $path = '/'): string
{
    $path = '/' . ltrim($path, '/');
    if ($path === '//') {
        $path = '/';
    }
    return ba_base() . ($path === '/' ? '/' : rtrim($path, '/'));
}

/**
 * Fold accents to ASCII so Raider.IO names like Illidàn → illidan
 * (stripping non-ASCII without this deleted letters and broke every non-ASCII hit).
 */
function ba_ascii_fold(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (class_exists('Transliterator')) {
        $t = \Transliterator::create('Any-Latin; Latin-ASCII');
        if ($t !== null) {
            $folded = $t->transliterate($value);
            if (is_string($folded) && $folded !== '') {
                $value = $folded;
            }
        }
    } elseif (function_exists('iconv')) {
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($folded) && $folded !== '') {
            $value = $folded;
        }
    }
    return $value;
}

/** "Endora Ftw" / "Endora-Ftw" / "endora-ftw" → endora-ftw (Forever realmless slug) */
function ba_character_slug(string $raw): string
{
    $raw = trim(rawurldecode($raw));
    $raw = preg_replace('/\s+/u', '-', $raw) ?? $raw;
    $raw = str_replace('_', '-', $raw);
    $raw = ba_ascii_fold($raw);
    $raw = mb_strtolower($raw, 'UTF-8');
    $raw = preg_replace('/[^a-z0-9\-]+/u', '', $raw) ?? $raw;
    $raw = preg_replace('/-+/', '-', $raw) ?? $raw;
    return trim($raw, '-');
}

/** Retail / Classic character name segment (no realm). */
function ba_character_name(string $raw): string
{
    $raw = trim(rawurldecode($raw));
    $raw = preg_replace('/\s+/u', '', $raw) ?? $raw;
    $raw = ba_ascii_fold($raw);
    $raw = mb_strtolower($raw, 'UTF-8');
    $raw = preg_replace('/[^a-z0-9]+/u', '', $raw) ?? $raw;
    return $raw;
}

/** Realm slug for retail / classic lookups. */
function ba_realm_slug(string $raw): string
{
    $raw = trim(rawurldecode($raw));
    $raw = preg_replace('/\s+/u', '-', $raw) ?? $raw;
    $raw = str_replace(['\'', '_'], ['', '-'], $raw);
    $raw = ba_ascii_fold($raw);
    $raw = mb_strtolower($raw, 'UTF-8');
    $raw = preg_replace('/[^a-z0-9\-]+/u', '', $raw) ?? $raw;
    $raw = preg_replace('/-+/', '-', $raw) ?? $raw;
    return trim($raw, '-');
}

function ba_display_name_from_slug(string $slug): string
{
    $parts = explode('-', $slug, 2);
    if (count($parts) === 1) {
        return ucfirst($parts[0]);
    }
    return ucfirst($parts[0]) . ' ' . ucfirst($parts[1]);
}

function ba_region(string $raw): string
{
    $r = strtolower(trim($raw));
    if ($r === 'all' || $r === 'eu-us' || $r === 'eu_us') {
        return 'all';
    }
    return in_array($r, ['eu', 'us', 'kr', 'tw'], true) ? $r : 'eu';
}

/**
 * Regions to query for search. "all" → EU + US armories.
 *
 * @return list<string>
 */
function ba_search_regions(string $raw): array
{
    $r = ba_region($raw);
    if ($r === 'all') {
        return ['eu', 'us'];
    }
    return [$r];
}

require_once __DIR__ . '/ArmoryGames.php';

function ba_locale_for_region(string $region): string
{
    return match ($region) {
        'us' => 'en_US',
        'kr' => 'ko_KR',
        'tw' => 'zh_TW',
        default => 'en_GB',
    };
}

function ba_quality_class(string $type): string
{
    return match (strtoupper($type)) {
        'POOR' => 'q0',
        'COMMON' => 'q1',
        'UNCOMMON' => 'q2',
        'RARE' => 'q3',
        'EPIC' => 'q4',
        'LEGENDARY' => 'q5',
        'ARTIFACT' => 'q6',
        'HEIRLOOM' => 'q7',
        default => 'q1',
    };
}

function ba_slot_order(): array
{
    return [
        'HEAD', 'NECK', 'SHOULDER', 'BACK', 'CHEST', 'WRIST',
        'MAIN_HAND', 'OFF_HAND',
        'HANDS', 'WAIST', 'LEGS', 'FEET', 'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2',
        'RANGED',
    ];
}

function ba_slot_label(string $slot): string
{
    return match (strtoupper($slot)) {
        'HEAD' => 'Head',
        'NECK' => 'Neck',
        'SHOULDER' => 'Shoulder',
        'BACK' => 'Back',
        'CHEST' => 'Chest',
        'WRIST' => 'Wrist',
        'HANDS' => 'Hands',
        'WAIST' => 'Waist',
        'LEGS' => 'Legs',
        'FEET' => 'Feet',
        'FINGER_1', 'FINGER_2' => 'Finger',
        'TRINKET_1', 'TRINKET_2' => 'Trinket',
        'MAIN_HAND' => 'Main Hand',
        'OFF_HAND' => 'Off Hand',
        'RANGED', 'RANGED_RIGHT' => 'Ranged',
        'TABARD' => 'Tabard',
        'SHIRT' => 'Shirt',
        default => ucwords(strtolower(str_replace('_', ' ', $slot))),
    };
}

function ba_class_color(string $className): string
{
    return match (strtolower($className)) {
        'warrior' => '#c79c6e',
        'paladin' => '#f58cba',
        'hunter' => '#abd473',
        'rogue' => '#fff569',
        'priest' => '#ffffff',
        'death knight', 'deathknight' => '#c41f3b',
        'shaman' => '#0070de',
        'mage' => '#69ccf0',
        'warlock' => '#9482c9',
        'monk' => '#00ff96',
        'druid' => '#ff7d0a',
        'demon hunter', 'demonhunter' => '#a330c9',
        'evoker' => '#33937f',
        default => '#e8d5a3',
    };
}

/**
 * Official armory scenic backdrop behind the paperdoll.
 * Race CDN files only exist for a classic subset — everything else 403s on S3,
 * so fall through to class art, then a local atmosphere image.
 */
function ba_armory_background_url(string $raceName, string $className = '', int $raceId = 0): string
{
    $raceKey = strtolower(trim(preg_replace('/\s+/', '', $raceName) ?? $raceName));
    $raceSlugMap = [
        'undead' => 'undead',
        'forsaken' => 'undead',
        'orc' => 'orc',
        'human' => 'human',
        'dwarf' => 'dwarf',
        'gnome' => 'gnome',
        'troll' => 'troll',
        'tauren' => 'tauren',
    ];
    if ($raceId === 5) {
        $raceKey = 'undead';
    }
    $raceSlug = $raceSlugMap[$raceKey] ?? null;
    if ($raceSlug !== null) {
        return 'https://render.worldofwarcraft.com/profile-backgrounds/v2/armory_bg_race_' . $raceSlug . '.jpg';
    }

    $classKey = strtolower(trim(preg_replace('/\s+/', '_', $className) ?? $className));
    $classSlugMap = [
        'warrior' => 'warrior',
        'paladin' => 'paladin',
        'hunter' => 'hunter',
        'rogue' => 'rogue',
        'priest' => 'priest',
        'death_knight' => 'death_knight',
        'deathknight' => 'death_knight',
        'shaman' => 'shaman',
        'mage' => 'mage',
        'warlock' => 'warlock',
        'monk' => 'monk',
        'druid' => 'druid',
        'demon_hunter' => 'demon_hunter',
        'demonhunter' => 'demon_hunter',
        'evoker' => 'evoker',
    ];
    $classSlug = $classSlugMap[$classKey] ?? null;
    if ($classSlug !== null) {
        return 'https://render.worldofwarcraft.com/profile-backgrounds/v2/armory_bg_class_' . $classSlug . '.jpg';
    }

    return ba_url('/assets/renders/bg-hiddenarmory.jpg');
}

function ba_time_ago(int $ts): string
{
    if ($ts <= 0) {
        return 'unknown';
    }
    $diff = max(0, time() - $ts);
    if ($diff < 60) {
        return $diff . 's ago';
    }
    if ($diff < 3600) {
        return (int) floor($diff / 60) . ' minutes ago';
    }
    if ($diff < 86400) {
        return (int) floor($diff / 3600) . ' hours ago';
    }
    return (int) floor($diff / 86400) . ' days ago';
}

function ba_render(string $view, array $data = []): void
{
    extract($data, EXTR_SKIP);
    $viewFile = dirname(__DIR__) . '/views/' . $view . '.php';
    if (!is_file($viewFile)) {
        http_response_code(500);
        echo 'Missing view';
        return;
    }
    require dirname(__DIR__) . '/views/layout.php';
}

/** Asset URL with cache-bust query. */
function ba_asset(string $path): string
{
    $ver = (string) (ba_config()['asset_version'] ?? '4');
    return ba_url('/assets/' . ltrim($path, '/')) . '?v=' . rawurlencode($ver);
}

/** Format a Forever armory stat value for display. */
function ba_format_stat_value(mixed $value): string
{
    if (is_array($value)) {
        $type = strtoupper((string) ($value['type'] ?? 'WHOLE'));
        if ($type === 'RANGE') {
            $min = $value['min']['value'] ?? $value['min'] ?? null;
            $max = $value['max']['value'] ?? $value['max'] ?? null;
            if ($min !== null && $max !== null) {
                return ba_format_stat_value(['type' => 'WHOLE', 'value' => $min])
                    . ' – '
                    . ba_format_stat_value(['type' => 'WHOLE', 'value' => $max]);
            }
        }
        if (!array_key_exists('value', $value) || $value['value'] === null || $value['value'] === '') {
            return '—';
        }
        $num = $value['value'];
        if ($type === 'PERCENTAGE') {
            return rtrim(rtrim(number_format((float) $num, 2, '.', ''), '0'), '.') . '%';
        }
        if ($type === 'DECIMAL') {
            $f = (float) $num;
            return abs($f - round($f)) < 0.001
                ? number_format((int) round($f))
                : rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
        }
        if (is_float($num) || (is_string($num) && str_contains((string) $num, '.'))) {
            return number_format((float) $num, 0, '.', ',');
        }
        return number_format((int) $num, 0, '.', ',');
    }
    if ($value === null || $value === '') {
        return '—';
    }
    if (is_numeric($value)) {
        $f = (float) $value;
        if (str_contains((string) $value, '%')) {
            return (string) $value;
        }
        return number_format($f, abs($f - round($f)) < 0.001 ? 0 : 2, '.', ',');
    }
    return (string) $value;
}

/**
 * Official Forever CharacterStat icons (vendored from assets-bwa Icon/svg).
 * SVG files ship without fills — force currentColor so color-stat-* tints them.
 */
function ba_stat_icon_svg(string $enum): string
{
    $enum = strtoupper(preg_replace('/[^A-Za-z]/', '', $enum) ?? $enum);
    $file = match ($enum) {
        'HEALTH' => 'health.svg',
        'MANA' => 'mana.svg',
        'STRENGTH' => 'strength.svg',
        'AGILITY' => 'agility.svg',
        'INTELLECT' => 'intellect.svg',
        'STAMINA' => 'stamina.svg',
        'CRITICALSTRIKE' => 'critical-strike.svg',
        'HASTE' => 'haste.svg',
        'MASTERY' => 'mastery.svg',
        'VERSATILITY' => 'versatility.svg',
        'ENERGY' => 'energy.svg',
        'RAGE' => 'rage.svg',
        'FOCUS' => 'focus.svg',
        'FURY' => 'fury.svg',
        'INSANITY' => 'insanity.svg',
        'MAELSTROM' => 'maelstrom.svg',
        'PAIN' => 'pain.svg',
        'RUNICPOWER' => 'runic-power.svg',
        'SPIRIT' => 'spirit.svg',
        default => '',
    };

    $dir = dirname(__DIR__) . '/public/assets/blizzard/icons/';
    if ($file !== '' && is_file($dir . $file)) {
        $svg = (string) file_get_contents($dir . $file);
        $svg = preg_replace('/\s(width|height)="[^"]*"/', '', $svg, 2) ?? $svg;
        if (!str_contains($svg, 'class="Icon-svg"') && !str_contains($svg, "class='Icon-svg'")) {
            $svg = preg_replace('/<svg\b/', '<svg class="Icon-svg" aria-hidden="true"', $svg, 1) ?? $svg;
        }
        // Tint via parent .color-stat-* { color }
        if (!str_contains($svg, 'fill="currentColor"') && !str_contains($svg, 'fill:currentColor')) {
            $svg = preg_replace('/<svg\b/', '<svg fill="currentColor"', $svg, 1) ?? $svg;
        }
        return $svg;
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" class="Icon-svg" aria-hidden="true" fill="currentColor"><circle cx="32" cy="32" r="18"/></svg>';
}

/** Standing enum for Forever Reputation--* classes */
function ba_reputation_standing_enum(string $standing): string
{
    $key = strtoupper(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($standing)) ?? '');
    $key = trim($key, '_');
    $allowed = [
        'EXALTED', 'REVERED', 'HONORED', 'FRIENDLY', 'NEUTRAL', 'UNFRIENDLY',
        'HOSTILE', 'HATED', 'STRANGER', 'ACQUAINTANCE', 'BUDDY', 'FRIEND',
        'GOOD_FRIEND', 'BEST_FRIEND',
    ];
    return in_array($key, $allowed, true) ? $key : 'DEFAULT';
}

/**
 * Proxy Zamimg model-viewer files through our origin.
 * Only modelviewer/{classic|live|wrath}/… paths are allowed.
 */
function ba_proxy_zamimg(string $relPath): void
{
    $relPath = ltrim($relPath, '/');
    // Paths include numeric ids and occasional + (never allow ..)
    if (!preg_match('#^modelviewer/(classic|live|wrath)/[A-Za-z0-9._+/\-]+$#', $relPath)) {
        http_response_code(400);
        header('Content-Type: text/plain');
        echo 'Bad path';
        return;
    }
    if (str_contains($relPath, '..')) {
        http_response_code(400);
        return;
    }

    $cacheDir = dirname(__DIR__) . '/var/cache/mv';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = $cacheDir . '/' . md5($relPath) . '.bin';
    $metaFile = $cacheFile . '.meta';

    $diskTtl = 86400 * 30;
    if (is_file($cacheFile) && is_file($metaFile) && filemtime($cacheFile) > time() - $diskTtl) {
        $meta = json_decode((string) file_get_contents($metaFile), true) ?: [];
        $ctype = (string) ($meta['type'] ?? 'application/octet-stream');
        header('Content-Type: ' . $ctype);
        header('Cache-Control: public, max-age=604800, immutable');
        header('X-BA-MV-Cache: HIT');
        readfile($cacheFile);
        return;
    }

    $candidates = [$relPath];

    // Live/classic numeric character metas (ChrModelId). Also map legacy name paths
    // like meta/character/undeadmale.json → meta/character/9.json.
    static $charNameToId = [
        'humanmale' => 1, 'humanfemale' => 2,
        'orcmale' => 3, 'orcfemale' => 4,
        'dwarfmale' => 5, 'dwarffemale' => 6,
        'nightelfmale' => 7, 'nightelffemale' => 8,
        'undeadmale' => 9, 'scourgemale' => 9, 'undeadfemale' => 10, 'scourgefemale' => 10,
        'taurenmale' => 11, 'taurenfemale' => 12,
        'gnomemale' => 13, 'gnomefemale' => 14,
        'trollmale' => 15, 'trollfemale' => 16,
        'goblinmale' => 17, 'goblinfemale' => 18,
    ];
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/)meta/character/([a-z]+)\.json$#', $relPath, $cm)) {
        $key = strtolower($cm[2]);
        if (isset($charNameToId[$key])) {
            $candidates[] = $cm[1] . 'meta/character/' . $charNameToId[$key] . '.json';
        }
    }
    // Legacy model/character/{race}/{gender}.m2 → m2/{fileDataId}.m2 via character meta Model field
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/)model/character/([a-z]+)/(male|female)\.m2$#', $relPath, $mm)) {
        $race = strtolower($mm[2]);
        if ($race === 'scourge') {
            $race = 'undead';
        }
        $key = $race . $mm[3];
        if (isset($charNameToId[$key])) {
            $prefix = $mm[1];
            $metaUrl = 'https://wow.zamimg.com/' . $prefix . 'meta/character/' . $charNameToId[$key] . '.json';
            $metaBody = null;
            $chMeta = curl_init($metaUrl);
            curl_setopt_array($chMeta, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Mozilla/5.0',
                    'Referer: https://www.wowhead.com/modelviewer',
                ],
            ]);
            $metaBody = curl_exec($chMeta);
            curl_close($chMeta);
            $metaJson = is_string($metaBody) ? json_decode($metaBody, true) : null;
            $modelId = (int) ($metaJson['Model'] ?? 0);
            if ($modelId > 0) {
                $candidates[] = $prefix . 'm2/' . $modelId . '.m2';
                $candidates[] = 'modelviewer/live/m2/' . $modelId . '.m2';
            }
        }
    }
    // Classic viewer requests mo3/{id}.mo3; prefer real m2 when mo3 is gone (live viewer uses m2 natively).
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/)mo3/(\d+)\.mo3$#', $relPath, $mo)) {
        $candidates[] = $mo[1] . 'm2/' . $mo[2] . '.m2';
        if (str_contains($mo[1], '/classic/')) {
            $candidates[] = 'modelviewer/live/m2/' . $mo[2] . '.m2';
        }
    }
    // Armor display metas sometimes requested as meta/item/{displayId}.json
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/)meta/item/(\d+)\.json$#', $relPath, $mm)) {
        $candidates[] = $mm[1] . 'meta/armor/1/' . $mm[2] . '.json';
        $candidates[] = $mm[1] . 'meta/armor/5/' . $mm[2] . '.json';
        $candidates[] = $mm[1] . 'meta/armor/3/' . $mm[2] . '.json';
        $candidates[] = 'modelviewer/live/meta/item/' . $mm[2] . '.json';
    }
    // Character skin / body textures are often requested as .png but Zam CDN
    // only ships .webp now — without this fallback the body is invisible and
    // only floating gear remains.
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/textures/\d+)\.png$#', $relPath, $tm)) {
        $candidates[] = $tm[1] . '.webp';
        if (str_contains($tm[1], '/classic/') || str_contains($tm[1], '/wrath/')) {
            $id = substr($tm[1], strrpos($tm[1], '/') + 1);
            $candidates[] = 'modelviewer/live/textures/' . $id . '.webp';
        }
    }
    if (preg_match('#^(modelviewer/(?:classic|live|wrath)/textures/\d+)\.webp$#', $relPath, $tm)) {
        $candidates[] = $tm[1] . '.png';
    }

    if (!function_exists('curl_init')) {
        http_response_code(502);
        return;
    }

    $body = false;
    $code = 0;
    $ctype = '';
    foreach ($candidates as $candidate) {
        $url = 'https://wow.zamimg.com/' . $candidate;
        foreach ([true, false] as $withOrigin) {
            $headers = [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept: */*',
                'Accept-Language: en-US,en;q=0.9',
                'Referer: https://www.wowhead.com/modelviewer',
            ];
            if ($withOrigin) {
                $headers[] = 'Origin: https://www.wowhead.com';
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);
            if ($body !== false && $code >= 200 && $code < 300) {
                break 2;
            }
        }
    }
    if ($body === false || $code < 200 || $code >= 300) {
        // Stale disk hit is better than a blank model on a flaky upstream.
        if (is_file($cacheFile) && is_file($metaFile)) {
            $meta = json_decode((string) file_get_contents($metaFile), true) ?: [];
            $ctype = (string) ($meta['type'] ?? 'application/octet-stream');
            header('Content-Type: ' . $ctype);
            header('Cache-Control: public, max-age=300');
            header('X-BA-MV-Cache: STALE');
            readfile($cacheFile);
            return;
        }
        http_response_code(502);
        header('Content-Type: text/plain');
        echo 'Upstream error';
        return;
    }
    @file_put_contents($cacheFile, $body);
    @file_put_contents($metaFile, json_encode(['type' => $ctype ?: 'application/octet-stream']));
    header('Content-Type: ' . ($ctype ?: 'application/octet-stream'));
    header('Cache-Control: public, max-age=604800, immutable');
    header('X-BA-MV-Cache: MISS');
    echo $body;
}

/**
 * Rewrite Blizzard / Zamimg media to our same-origin cache proxy.
 * Browser then caches from chillflix (Cache-Control immutable) instead of
 * re-hitting render.worldofwarcraft.com / wow.zamimg.com every visit.
 */
function ba_cached_media_url(?string $url): string
{
    $url = trim((string) $url);
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return $url;
    }
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    $allowed = [
        'render.worldofwarcraft.com',
        'wow.zamimg.com',
        'nether.wowhead.com',
    ];
    if (!in_array($host, $allowed, true)) {
        return $url;
    }
    // Already proxied
    if (str_contains($url, '/blizzardarmory/img/')) {
        return $url;
    }
    $token = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
    return ba_url('/img/' . $token);
}

/**
 * Recursively rewrite Blizzard/Zamimg media URLs inside character payloads
 * (talents, professions, collections, equipment, etc.).
 *
 * @param mixed $value
 * @return mixed
 */
function ba_rewrite_cached_media_tree(mixed $value): mixed
{
    if (is_string($value)) {
        return ba_cached_media_url($value);
    }
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $k => $v) {
        $value[$k] = ba_rewrite_cached_media_tree($v);
    }
    return $value;
}

/** Serve a cached upstream icon/portrait/render through our origin. */
function ba_proxy_remote_media(string $token): void
{
    $token = trim($token);
    if ($token === '' || strlen($token) > 2048) {
        http_response_code(400);
        return;
    }
    $pad = strlen($token) % 4;
    if ($pad > 0) {
        $token .= str_repeat('=', 4 - $pad);
    }
    $url = base64_decode(strtr($token, '-_', '+/'), true);
    if (!is_string($url) || !preg_match('#^https?://#i', $url)) {
        http_response_code(400);
        return;
    }
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    $allowed = [
        'render.worldofwarcraft.com',
        'wow.zamimg.com',
        'nether.wowhead.com',
    ];
    if (!in_array($host, $allowed, true)) {
        http_response_code(403);
        return;
    }
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    // Only cache media-like paths (icons, character renders, npc zooms, textures).
    if (!preg_match('#\.(jpg|jpeg|png|webp|gif)(\?|$)|/icons/|/character/|/npcs/|/profile-#i', $path . $url)) {
        http_response_code(403);
        return;
    }

    $cacheDir = dirname(__DIR__) . '/var/cache/img';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $key = md5($url);
    $cacheFile = $cacheDir . '/' . $key . '.bin';
    $metaFile = $cacheFile . '.meta';
    $diskTtl = 86400 * 30;
    if (is_file($cacheFile) && is_file($metaFile) && filemtime($cacheFile) > time() - $diskTtl) {
        $meta = json_decode((string) file_get_contents($metaFile), true) ?: [];
        $ctype = (string) ($meta['type'] ?? 'image/jpeg');
        header('Content-Type: ' . $ctype);
        header('Cache-Control: public, max-age=604800, immutable');
        header('X-BA-IMG-Cache: HIT');
        readfile($cacheFile);
        return;
    }

    if (!function_exists('curl_init')) {
        http_response_code(502);
        return;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0',
            'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
            'Referer: https://worldofwarcraft.blizzard.com/',
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300 || $body === '') {
        if (is_file($cacheFile) && is_file($metaFile)) {
            $meta = json_decode((string) file_get_contents($metaFile), true) ?: [];
            header('Content-Type: ' . (string) ($meta['type'] ?? 'image/jpeg'));
            header('Cache-Control: public, max-age=300');
            header('X-BA-IMG-Cache: STALE');
            readfile($cacheFile);
            return;
        }
        http_response_code(502);
        return;
    }
    if ($ctype === '' || !str_starts_with(strtolower($ctype), 'image/')) {
        $ctype = 'image/jpeg';
    }
    @file_put_contents($cacheFile, $body);
    @file_put_contents($metaFile, json_encode(['type' => $ctype, 'src' => $url]));
    header('Content-Type: ' . $ctype);
    header('Cache-Control: public, max-age=604800, immutable');
    header('X-BA-IMG-Cache: MISS');
    echo $body;
}


/**
 * Load Forever talent-tree layout for a class (Holy/Prot/Ret grids).
 *
 * @return array{class?:string,columns:int,rows:int,trees:list<array<string,mixed>>,icons:array<string,array<string,mixed>>}|null
 */
function ba_talent_tree_layout(string $className): ?array
{
    $slug = strtolower(preg_replace('/[^a-zA-Z]+/', '', $className) ?? '');
    if ($slug === '') {
        return null;
    }
    $path = dirname(__DIR__) . '/data/talent-trees/' . $slug . '.json';
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        return null;
    }
    $iconPath = dirname(__DIR__) . '/data/talent-trees/' . $slug . '-icons.json';
    $icons = is_file($iconPath) ? json_decode((string) file_get_contents($iconPath), true) : [];
    $data['icons'] = is_array($icons) ? $icons : [];
    $tipPath = dirname(__DIR__) . '/data/talent-trees/' . $slug . '-tooltips.json';
    $tips = is_file($tipPath) ? json_decode((string) file_get_contents($tipPath), true) : [];
    $data['tooltips'] = is_array($tips) ? $tips : [];
    $data['columns'] = max(1, (int) ($data['columns'] ?? 4));
    $data['rows'] = max(1, (int) ($data['rows'] ?? 7));
    return $data;
}

/**
 * Map spent character talents by name for quick lookup.
 *
 * @param list<array<string,mixed>> $specializations
 * @return array{by_name: array<string,array<string,mixed>>, tree_points: array<string,int>, active: string}
 */
function ba_talent_spent_index(array $specializations): array
{
    $byName = [];
    $treePoints = [];
    $active = '';
    foreach ($specializations as $spec) {
        if (!is_array($spec)) {
            continue;
        }
        $tree = (string) ($spec['name'] ?? '');
        $points = 0;
        foreach ($spec['talents'] ?? [] as $t) {
            if (!is_array($t)) {
                continue;
            }
            $name = (string) ($t['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $rank = max(0, (int) ($t['rank'] ?? 0));
            $points += $rank;
            $byName[$name] = [
                'rank' => $rank,
                'icon' => (string) ($t['icon'] ?? ''),
                'description' => (string) ($t['description'] ?? ''),
                'tree' => $tree,
            ];
        }
        if ($tree !== '') {
            $treePoints[$tree] = (int) ($spec['points'] ?? $points);
        }
        if (!empty($spec['active']) && $tree !== '') {
            $active = $tree;
        }
    }
    return ['by_name' => $byName, 'tree_points' => $treePoints, 'active' => $active];
}

/**
 * Local Forever item tooltip catalog (merged from data/items/*.json).
 *
 * @return array<string,array<string,mixed>> keyed by item id string
 */
function ba_item_catalog(): array
{
    static $catalog = null;
    if (is_array($catalog)) {
        return $catalog;
    }
    $catalog = [];
    $dir = dirname(__DIR__) . '/data/items';
    if (!is_dir($dir)) {
        return $catalog;
    }
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            continue;
        }
        $items = is_array($data['items'] ?? null) ? $data['items'] : $data;
        foreach ($items as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ((int) ($row['id'] ?? $id));
            if ($key === '0') {
                continue;
            }
            $catalog[$key] = array_merge($catalog[$key] ?? [], $row);
        }
    }
    return $catalog;
}

/**
 * Normalize item-set tip payload (name, pieces, bonuses).
 *
 * @param array<string,mixed>|null $set
 * @param mixed $localSet
 * @return array<string,mixed>|null
 */
function ba_item_set_tip(?array $set, mixed $localSet = null): ?array
{
    if ($set === null && (is_string($localSet) || is_array($localSet))) {
        if (is_string($localSet) && $localSet !== '') {
            return [
                'name' => $localSet,
                'display' => $localSet,
                'items' => [],
                'effects' => [],
            ];
        }
        if (is_array($localSet)) {
            $set = $localSet;
        }
    }
    if (!is_array($set)) {
        return null;
    }
    $name = (string) ($set['name'] ?? '');
    $display = (string) ($set['display'] ?? $name);
    $items = [];
    foreach (is_array($set['items'] ?? null) ? $set['items'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $itemName = (string) ($row['name'] ?? '');
        if ($itemName === '') {
            continue;
        }
        $items[] = [
            'name' => $itemName,
            'equipped' => !empty($row['equipped']),
        ];
    }
    $effects = [];
    foreach (is_array($set['effects'] ?? null) ? $set['effects'] : [] as $fx) {
        if (!is_array($fx)) {
            continue;
        }
        $text = (string) ($fx['text'] ?? $fx['display_string'] ?? '');
        if ($text === '') {
            continue;
        }
        $effects[] = [
            'text' => $text,
            'active' => !empty($fx['active']),
            'required' => (int) ($fx['required'] ?? $fx['required_count'] ?? 0),
        ];
    }
    if ($name === '' && $display === '' && $items === [] && $effects === []) {
        return null;
    }
    return [
        'name' => $name !== '' ? $name : $display,
        'display' => $display !== '' ? $display : $name,
        'items' => $items,
        'effects' => $effects,
    ];
}

/**
 * Format equipment stats the way Blizzard tooltips do:
 * merge hybrid primaries into "+N [Agility or Intellect]", green secondaries,
 * and skip raw negated duplicates.
 *
 * @param list<array<string,mixed>> $stats
 * @return list<array{text:string,negated:bool,equip_bonus:bool}>
 */
function ba_format_item_stat_lines(array $stats): array
{
    $primaryTypes = ['AGILITY' => 'Agility', 'STRENGTH' => 'Strength', 'INTELLECT' => 'Intellect'];
    $primaries = [];
    $others = [];
    foreach ($stats as $st) {
        if (!is_array($st)) {
            continue;
        }
        $type = strtoupper((string) ($st['type'] ?? ''));
        $name = (string) ($st['name'] ?? ($primaryTypes[$type] ?? ''));
        $line = (string) ($st['display'] ?? '');
        $value = is_numeric($st['value'] ?? null) ? (0 + $st['value']) : 0;
        if ($line === '' && $name !== '' && $value != 0) {
            $line = ($value >= 0 ? '+' : '') . $value . ' ' . $name;
        }
        if ($line === '') {
            continue;
        }
        $row = [
            'text' => $line,
            'negated' => !empty($st['negated']),
            'equip_bonus' => !empty($st['equip_bonus']),
            'type' => $type,
            'name' => $name,
            'value' => $value,
        ];
        if (isset($primaryTypes[$type])) {
            $primaries[$type] = $row;
        } else {
            $others[] = $row;
        }
    }

    $out = [];
    $hasNegatedPrimary = false;
    foreach ($primaries as $row) {
        if (!empty($row['negated'])) {
            $hasNegatedPrimary = true;
            break;
        }
    }
    // Retail hybrid primaries: one active + negated siblings → "+N [Agility or Intellect]".
    // Classic/Forever often has multiple real primaries (Agi+Str) — keep them separate.
    if (count($primaries) >= 2 && $hasNegatedPrimary) {
        $active = null;
        foreach (['AGILITY', 'STRENGTH', 'INTELLECT'] as $key) {
            if (!isset($primaries[$key])) {
                continue;
            }
            if (empty($primaries[$key]['negated'])) {
                $active = $primaries[$key];
                break;
            }
            $active ??= $primaries[$key];
        }
        $labels = [];
        foreach (['AGILITY', 'STRENGTH', 'INTELLECT'] as $key) {
            if (isset($primaries[$key])) {
                $labels[] = $primaryTypes[$key];
            }
        }
        $value = (float) ($active['value'] ?? 0);
        $prefix = ($value >= 0 ? '+' : '') . (int) $value;
        $out[] = [
            'text' => $prefix . ' [' . implode(' or ', $labels) . ']',
            'negated' => false,
            'equip_bonus' => false,
        ];
    } else {
        foreach ($primaries as $row) {
            $out[] = [
                'text' => (string) $row['text'],
                'negated' => !empty($row['negated']),
                'equip_bonus' => !empty($row['equip_bonus']),
            ];
        }
    }

    foreach ($others as $row) {
        $out[] = [
            'text' => (string) $row['text'],
            'negated' => !empty($row['negated']),
            'equip_bonus' => !empty($row['equip_bonus']),
        ];
    }
    return $out;
}

/**
 * Build a self-hosted item tooltip payload (no Wowhead).
 * Mirrors Classic/Forever in-game item tip fields.
 *
 * @param array<string,mixed> $item
 * @return array<string,mixed>
 */
function ba_item_tip_payload(array $item): array
{
    $id = (int) ($item['id'] ?? 0);
    $local = $id > 0 ? (ba_item_catalog()[(string) $id] ?? []) : [];
    $pick = static function (string $key, mixed $default = '') use ($item, $local): mixed {
        if (array_key_exists($key, $item) && $item[$key] !== null && $item[$key] !== '' && $item[$key] !== []) {
            return $item[$key];
        }
        if (array_key_exists($key, $local) && $local[$key] !== null && $local[$key] !== '') {
            return $local[$key];
        }
        return $default;
    };

    $stats = $item['stats'] ?? null;
    if (!is_array($stats) || $stats === []) {
        $stats = is_array($local['stats'] ?? null) ? $local['stats'] : [];
    }
    // Prefer live API display strings; keep numeric name/value fallbacks.
    $enchants = $item['enchants'] ?? null;
    if (!is_array($enchants) || $enchants === []) {
        $enchants = is_array($local['enchants'] ?? null) ? $local['enchants'] : [];
    }
    $sockets = $item['sockets'] ?? null;
    if (!is_array($sockets) || $sockets === []) {
        $sockets = is_array($local['sockets'] ?? null) ? $local['sockets'] : [];
    }
    $statLines = ba_format_item_stat_lines(is_array($stats) ? $stats : []);
    $spellLines = [];
    foreach (is_array($item['spells'] ?? null) ? $item['spells'] : [] as $sp) {
        if (!is_array($sp)) {
            continue;
        }
        $desc = trim((string) ($sp['description'] ?? ''));
        if ($desc === '') {
            continue;
        }
        if (preg_match('/^(Use|Equip|Chance on hit)\s*:/i', $desc)) {
            $spellLines[] = $desc;
            continue;
        }
        $trigger = strtoupper((string) ($sp['trigger'] ?? 'ON_EQUIP'));
        $prefix = match ($trigger) {
            'ON_USE', 'USE' => 'Use: ',
            'ON_PROC', 'CHANCE_ON_HIT' => 'Chance on hit: ',
            default => 'Equip: ',
        };
        $spellLines[] = $prefix . $desc;
    }
    $enchantLines = [];
    foreach ($enchants as $enc) {
        $text = is_array($enc) ? (string) ($enc['display'] ?? $enc['display_string'] ?? '') : (string) $enc;
        if ($text !== '') {
            $enchantLines[] = $text;
        }
    }
    $socketLines = [];
    foreach ($sockets as $sock) {
        if (!is_array($sock)) {
            continue;
        }
        $line = (string) ($sock['display'] ?? '');
        if ($line === '') {
            $parts = array_filter([(string) ($sock['type'] ?? ''), (string) ($sock['item'] ?? '')]);
            $line = implode(': ', $parts);
        }
        if ($line !== '') {
            $socketLines[] = $line;
        }
    }

    // Prefer live equipped item data; fall back to the Forever local catalog only.
    $weapon = is_array($item['weapon'] ?? null) ? $item['weapon'] : (is_array($local['weapon'] ?? null) ? $local['weapon'] : null);
    if (is_array($weapon)) {
        $speed = (float) ($weapon['speed'] ?? 0);
        if ($speed >= 100) {
            $speed /= 1000;
        }
        $weapon = [
            'damage_display' => (string) ($weapon['damage_display'] ?? ''),
            'damage_min' => (int) ($weapon['damage_min'] ?? 0),
            'damage_max' => (int) ($weapon['damage_max'] ?? 0),
            'speed' => $speed,
            'dps' => (float) ($weapon['dps'] ?? 0),
        ];
        if ($weapon['damage_display'] === '' && ($weapon['damage_min'] > 0 || $weapon['damage_max'] > 0)) {
            $weapon['damage_display'] = $weapon['damage_min'] . ' - ' . $weapon['damage_max'] . ' Damage';
        }
    } else {
        $weapon = null;
    }

    $level = (int) ($item['level'] ?? 0);
    if ($level <= 0) {
        $level = (int) ($local['level'] ?? 0);
    }
    $requiredLevel = (int) ($item['required_level'] ?? 0);
    if ($requiredLevel <= 0) {
        $requiredLevel = (int) ($local['required_level'] ?? 0);
    }
    $armor = (int) ($item['armor'] ?? 0);
    if ($armor <= 0 && isset($local['armor'])) {
        $armor = (int) $local['armor'];
    }

    $nameDescription = trim((string) ($item['name_description'] ?? ''));
    $nameDescriptionColor = null;
    if (is_array($item['name_description_color'] ?? null)) {
        $nameDescriptionColor = $item['name_description_color'];
    }

    return [
        'kind' => 'item',
        'id' => $id,
        'name' => (string) ($item['name'] ?? $local['name'] ?? 'Unknown'),
        'name_description' => $nameDescription !== '' ? $nameDescription : null,
        'name_description_color' => $nameDescriptionColor,
        'quality' => (string) ($item['quality'] ?? $local['quality'] ?? 'COMMON'),
        'quality_class' => (string) ($item['quality_class'] ?? $local['quality_class'] ?? 'q1'),
        'level' => $level,
        'required_level' => $requiredLevel,
        'slot_label' => (string) ($item['slot_label'] ?? $local['slot_label'] ?? ba_slot_label((string) ($item['slot'] ?? ''))),
        'subclass' => (string) ($item['subclass'] ?? $local['subclass'] ?? ''),
        'binding' => (string) ($item['binding'] ?? $local['binding'] ?? ''),
        'unique' => (bool) ($item['unique'] ?? $local['unique'] ?? false),
        'armor' => $armor,
        'weapon' => $weapon,
        'durability' => (string) ($item['durability'] ?? $local['durability'] ?? ''),
        'sell_price' => (string) ($item['sell_price'] ?? $local['sell_price'] ?? ''),
        'set' => ba_item_set_tip(is_array($item['set'] ?? null) ? $item['set'] : null, $local['set'] ?? null),
        'icon_url' => (string) ($item['icon_url'] ?? $local['icon_url'] ?? ''),
        'stats' => $statLines,
        'enchants' => $enchantLines,
        'sockets' => $socketLines,
        'spells' => $spellLines,
        'equip' => (string) ($item['equip'] ?? $local['equip'] ?? ''),
        'use' => (string) ($item['use'] ?? $local['use'] ?? ''),
        'chance_on_hit' => (string) ($item['chance_on_hit'] ?? $local['chance_on_hit'] ?? ''),
        'flavor' => (string) ($item['flavor'] ?? $local['flavor'] ?? ''),
        'description' => (string) ($item['description'] ?? $local['description'] ?? ''),
    ];
}

/**
 * Tooltip payload for Toy Box entries (same BaTip renderer as gear).
 *
 * @param array<string,mixed> $toy
 * @return array<string,mixed>
 */
function ba_toy_tip_payload(array $toy): array
{
    $spellLines = [];
    foreach (is_array($toy['spells'] ?? null) ? $toy['spells'] : [] as $sp) {
        if (!is_array($sp)) {
            continue;
        }
        $desc = trim((string) ($sp['description'] ?? ''));
        if ($desc === '') {
            continue;
        }
        if (preg_match('/^(Use|Equip|Chance on hit)\s*:/i', $desc)) {
            $spellLines[] = $desc;
            continue;
        }
        $trigger = strtoupper((string) ($sp['trigger'] ?? 'ON_USE'));
        $prefix = match ($trigger) {
            'ON_USE', 'USE' => 'Use: ',
            'ON_PROC', 'CHANCE_ON_HIT' => 'Chance on hit: ',
            default => 'Equip: ',
        };
        $spellLines[] = $prefix . $desc;
    }

    $source = trim((string) ($toy['source_description'] ?? $toy['source'] ?? ''));
    $desc = $source !== '' ? ('Source: ' . $source) : '';

    return [
        'kind' => 'item',
        'id' => (int) ($toy['item_id'] ?? $toy['id'] ?? 0),
        'name' => (string) ($toy['name'] ?? 'Toy'),
        'quality' => (string) ($toy['quality'] ?? 'COMMON'),
        'quality_class' => (string) ($toy['quality_class'] ?? ba_quality_class((string) ($toy['quality'] ?? 'COMMON'))),
        'level' => 0,
        'required_level' => 0,
        'slot_label' => 'Toy',
        'subclass' => 'Toy',
        'binding' => (string) ($toy['binding'] ?? ''),
        'unique' => false,
        'armor' => 0,
        'weapon' => null,
        'durability' => '',
        'sell_price' => '',
        'set' => null,
        'icon_url' => (string) ($toy['icon'] ?? $toy['image'] ?? ''),
        'stats' => [],
        'enchants' => [],
        'sockets' => [],
        'spells' => $spellLines,
        'equip' => '',
        'use' => '',
        'chance_on_hit' => '',
        'flavor' => '',
        'description' => $desc,
    ];
}

/**
 * Render one Forever/classic spider-web talent tree panel.
 *
 * @param array<string,mixed> $treeDef
 * @param array{by_name: array<string,array<string,mixed>>, tree_points: array<string,int>, active: string} $spent
 * @param array<string,array<string,mixed>> $icons
 * @param array<string,array<string,mixed>> $tooltips
 */
function ba_render_talent_tree(array $treeDef, array $spent, array $icons, int $columns, int $rows, array $tooltips = []): void
{
    $treeName = (string) ($treeDef['name'] ?? 'Tree');
    $talents = is_array($treeDef['talents'] ?? null) ? $treeDef['talents'] : [];
    $points = (int) ($spent['tree_points'][$treeName] ?? 0);
    $isActive = strcasecmp((string) ($spent['active'] ?? ''), $treeName) === 0;
    $byPos = [];
    $byTalentName = [];
    foreach ($talents as $t) {
        if (!is_array($t)) {
            continue;
        }
        $row = (int) ($t['row'] ?? 0);
        $col = (int) ($t['col'] ?? 0);
        if ($row < 1 || $col < 1) {
            continue;
        }
        $byPos[$row . ':' . $col] = $t;
        $byTalentName[(string) ($t['name'] ?? '')] = $t;
    }

    $sprite = ba_asset('blizzard/talents/sprite-paladin.webp');
    $bg = ba_asset('blizzard/talents/bg-paladin.jpg');
    $classes = 'TalentSpider';
    if ($isActive) {
        $classes .= ' is-active';
    }
    if ($points <= 0) {
        $classes .= ' is-empty-tree';
    }

    echo '<article class="' . $classes . '" data-tree-points="' . $points . '">';
    echo '<header class="TalentSpider-header">';
    echo '<h3 class="TalentSpider-name">' . ba_e($treeName) . '</h3>';
    echo '<div class="TalentSpider-points"><b>' . $points . '</b><span> / 51</span></div>';
    echo '</header>';
    echo '<div class="TalentSpider-body" style="background-image:url(\'' . ba_e($bg) . '\')">';
    echo '<div class="TalentSpider-grid" style="--talent-cols:' . $columns . ';--talent-rows:' . $rows . '">';

    // Prerequisite arrows
    echo '<svg class="TalentSpider-arrows" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">';
    foreach ($talents as $t) {
        if (!is_array($t)) {
            continue;
        }
        $req = (string) ($t['requires'] ?? '');
        if ($req === '' || !isset($byTalentName[$req])) {
            continue;
        }
        $from = $byTalentName[$req];
        $to = $t;
        $fr = (int) $from['row'];
        $fc = (int) $from['col'];
        $tr = (int) $to['row'];
        $tc = (int) $to['col'];
        $x1 = (($fc - 0.5) / $columns) * 100;
        $y1 = (($fr - 0.15) / $rows) * 100;
        $x2 = (($tc - 0.5) / $columns) * 100;
        $y2 = (($tr - 0.85) / $rows) * 100;
        $childName = (string) ($t['name'] ?? '');
        $learned = ((int) ($spent['by_name'][$childName]['rank'] ?? 0)) > 0
            && ((int) ($spent['by_name'][$req]['rank'] ?? 0)) > 0;
        $cls = $learned ? 'is-lit' : 'is-dim';
        echo '<line class="' . $cls . '" x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '" />';
    }
    echo '</svg>';

    for ($r = 1; $r <= $rows; $r++) {
        for ($c = 1; $c <= $columns; $c++) {
            $key = $r . ':' . $c;
            if (!isset($byPos[$key])) {
                echo '<div class="TalentSpider-slot is-empty" style="grid-row:' . $r . ';grid-column:' . $c . '"></div>';
                continue;
            }
            $t = $byPos[$key];
            $name = (string) ($t['name'] ?? '');
            $max = max(1, (int) ($t['max_rank'] ?? 1));
            $rank = (int) ($spent['by_name'][$name]['rank'] ?? 0);
            $rowNum = (int) ($t['row'] ?? $r);
            $pointsRequired = max(0, ($rowNum - 1) * 5);
            $ranks = is_array($tooltips[$name]['ranks'] ?? null) ? $tooltips[$name]['ranks'] : [];
            $rankText = static function (array $ranks, int $want) : string {
                foreach ($ranks as $rr) {
                    if (!is_array($rr)) {
                        continue;
                    }
                    if ((int) ($rr['rank'] ?? 0) === $want) {
                        return (string) ($rr['text'] ?? '');
                    }
                }
                return '';
            };
            $currentText = $rank > 0 ? $rankText($ranks, $rank) : $rankText($ranks, 1);
            $spentDesc = (string) ($spent['by_name'][$name]['description'] ?? '');
            if ($currentText === '' && $spentDesc !== '') {
                $currentText = $spentDesc;
            }
            if ($currentText === '' && isset($tooltips[$name]['description'])) {
                $currentText = (string) $tooltips[$name]['description'];
            }
            $nextText = ($rank > 0 && $rank < $max) ? $rankText($ranks, $rank + 1) : '';
            if ($rank <= 0 && $max > 1) {
                // Unlearned: show rank 1 as main, optionally preview rank 2 under Next rank
                $nextText = $rankText($ranks, 2);
            }
            $iconUrl = (string) ($spent['by_name'][$name]['icon'] ?? '');
            $state = $rank <= 0 ? 'is-off' : ($rank >= $max ? 'is-max' : 'is-on');
            $tip = [
                'kind' => 'talent',
                'name' => $name,
                'tree' => $treeName,
                'rank' => $rank,
                'max_rank' => $max,
                'row' => $rowNum,
                'points_required' => $pointsRequired,
                'description' => $currentText,
                'next_rank' => $nextText,
                'ranks' => $ranks,
                'requires' => (string) ($t['requires'] ?? ''),
            ];
            $tipJson = htmlspecialchars(json_encode($tip, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8');
            echo '<button type="button" class="TalentSpider-slot ' . $state . '" style="grid-row:' . $r . ';grid-column:' . $c . '" data-ba-tip="' . $tipJson . '">';
            echo '<div class="TalentSpider-icon" aria-hidden="true">';
            if ($iconUrl !== '') {
                echo '<img src="' . ba_e($iconUrl) . '" alt="" width="40" height="40" loading="lazy">';
            } elseif (isset($icons[$name])) {
                $px = (float) ($icons[$name]['pos_x'] ?? 0);
                $py = (float) ($icons[$name]['pos_y'] ?? 0);
                echo '<span class="TalentSpider-spr" style="background-image:url(\'' . ba_e($sprite) . '\');background-position:' . $px . '% ' . $py . '%"></span>';
            } else {
                echo '<span class="TalentSpider-fallback">' . ba_e(mb_substr($name, 0, 2)) . '</span>';
            }
            echo '</div>';
            echo '<span class="TalentSpider-rank">' . $rank . '/' . $max . '</span>';
            echo '</button>';
        }
    }

    echo '</div></div></article>';
}
