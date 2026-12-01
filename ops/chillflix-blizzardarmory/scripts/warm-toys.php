#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Prefetch toy → item icon/source into var/cache/toys so Collections → Toys
 * renders with icons on first page view (large Toy Boxes are 600+ entries).
 *
 * Usage:
 *   php scripts/warm-toys.php retail eu draenor endoraftw
 *   php scripts/warm-toys.php forever eu '' endora-ftw
 */

$root = dirname(__DIR__);
require_once $root . '/lib/helpers.php';
require_once $root . '/lib/BlizzardClient.php';

$game = ArmoryGames::normalize((string) ($argv[1] ?? 'retail'));
$region = ba_region((string) ($argv[2] ?? 'eu'));
$realm = (string) ($argv[3] ?? '');
$name = (string) ($argv[4] ?? '');
$locale = ba_locale_for_region($region);

if ($name === '') {
    fwrite(STDERR, "Usage: php scripts/warm-toys.php <game> <region> <realm> <name>\n");
    exit(1);
}

$cfg = ba_config();
$client = new BlizzardClient($cfg);
if (!$client->hasCredentials()) {
    fwrite(STDERR, "Missing Battle.net credentials.\n");
    exit(1);
}

$toysRaw = $client->getCollectionsToys($game, $region, $name, $locale, $realm);
$list = $toysRaw['toys'] ?? [];
if (!is_array($list) || $list === []) {
    echo "No toys returned for {$game}/{$region}/{$realm}/{$name}\n";
    exit(0);
}

$cacheDir = $root . '/var/cache/toys';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}

$total = count($list);
$done = 0;
$skipped = 0;
$failed = 0;
$started = microtime(true);

echo "Warming {$total} toys for {$game} {$region} {$realm} {$name}…\n";

foreach ($list as $entry) {
    if (!is_array($entry)) {
        continue;
    }
    $toyId = (int) (($entry['toy']['id'] ?? $entry['id'] ?? 0));
    if ($toyId <= 0) {
        continue;
    }
    $file = $cacheDir . '/' . $game . '-' . $toyId . '.json';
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
            $skipped += 1;
            $done += 1;
            continue;
        }
    }

    $data = $client->getToy($game, $region, $toyId, $locale);
    if (!is_array($data)) {
        $failed += 1;
        $done += 1;
        continue;
    }

    $itemId = (int) ($data['item']['id'] ?? $data['media']['id'] ?? 0);
    $source = (string) ($data['source']['name'] ?? '');
    $sourceDetail = (string) ($data['source_description'] ?? '');
    $icon = '';
    $quality = '';
    $binding = '';
    $spells = [];
    if ($itemId > 0) {
        $media = $client->getItemMedia($game, $region, $itemId, $locale);
        foreach ($media['assets'] ?? [] as $asset) {
            if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                $icon = (string) $asset['value'];
                break;
            }
        }
        $item = $client->getItem($game, $region, $itemId, $locale);
        $preview = is_array($item['preview_item'] ?? null) ? $item['preview_item'] : [];
        $quality = strtoupper((string) (
            $item['quality']['type']
            ?? $preview['quality']['type']
            ?? ''
        ));
        $binding = (string) ($preview['binding']['name'] ?? $item['binding']['name'] ?? '');
        // Mirror CharacterService::mapItemSpells for tip text.
        foreach (($preview['spells'] ?? $item['spells'] ?? []) as $sp) {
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
                $trigger = 'ON_USE';
            }
            $desc = preg_replace('/^(Use|Equip|Chance on hit)\s*:\s*/i', '', $desc) ?? $desc;
            if ($desc === '' && $name === '') {
                continue;
            }
            $spells[] = [
                'name' => $name,
                'description' => $desc !== '' ? $desc : $name,
                'trigger' => $trigger,
            ];
        }
    }

    @file_put_contents($file, json_encode([
        'item_id' => $itemId,
        'icon' => $icon,
        'source' => $source,
        'source_description' => $sourceDetail,
        'quality' => $quality,
        'binding' => $binding,
        'spells' => $spells,
        'expires' => time() + 86400 * 30,
    ]));

    $done += 1;
    if ($done % 25 === 0 || $done === $total) {
        $elapsed = microtime(true) - $started;
        echo sprintf(
            "  %d/%d (skip %d, fail %d) %.1fs\n",
            $done,
            $total,
            $skipped,
            $failed,
            $elapsed
        );
    }
}

echo "Done. Cached under var/cache/toys ({$done} processed, {$skipped} already warm, {$failed} failed).\n";
