<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/helpers.php';
require dirname(__DIR__) . '/lib/CharacterService.php';
require dirname(__DIR__) . '/lib/CharacterSearch.php';

$client = new BlizzardClient(ba_config());
$svc = new CharacterService($client);
$s = new CharacterSearch($client);

$r = $svc->load('eu', 'darklakaien', 'en_GB', 'retail', 'durotan');
if (empty($r['character'])) {
    echo "direct miss\n";
    foreach ($s->search('Dark Lakaien', 'eu', 'retail', 8) as $row) {
        echo "hit {$row['name']}@{$row['realm_slug']} {$row['region']} {$row['url']}\n";
    }
    foreach ($s->search('Lakaien', 'eu', 'retail', 8) as $row) {
        echo "hit2 {$row['name']}@{$row['realm_slug']} {$row['url']}\n";
        if (stripos($row['name'], 'lakaien') !== false) {
            $r = $svc->load('eu', ba_character_name($row['name']), 'en_GB', 'retail', $row['realm_slug']);
            break;
        }
    }
}

$c = $r['character'] ?? [];
echo 'name=' . ($c['name'] ?? '') . ' race=' . ($c['race'] ?? '') . ' gender=' . ($c['gender'] ?? '') . "\n";
echo 'model=' . json_encode($c['model'] ?? [], JSON_UNESCAPED_UNICODE) . "\n";
echo 'preview_3d=' . json_encode($c['preview_3d'] ?? null) . "\n";
echo 'render=' . ($c['render'] ?? '') . "\n";
echo 'media=' . json_encode($c['media'] ?? null, JSON_UNESCAPED_UNICODE) . "\n";
echo 'media_local=' . json_encode($c['media_local'] ?? null, JSON_UNESCAPED_UNICODE) . "\n";

$race = (int) ($c['model']['race'] ?? 0);
$gender = (int) ($c['model']['gender'] ?? 0);
$rg = $race > 0 ? ($race * 2 - 1 + $gender) : 0;
echo "raceGender=$rg meta=/meta/character/$rg.json\n";

// Check if zam meta exists via our proxy path expectation
$content = 'https://wow.zamimg.com/modelviewer/live/meta/character/' . $rg . '.json';
$ch = curl_init($content);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_HTTPHEADER => ['User-Agent: HiddenArmory/1.0'],
]);
$body = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
echo "zam meta code=$code len=" . strlen((string) $body) . "\n";
if (is_string($body) && $body !== '') {
    echo 'zam meta head=' . substr($body, 0, 200) . "\n";
}
