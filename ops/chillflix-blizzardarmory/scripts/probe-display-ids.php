<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/helpers.php';
require dirname(__DIR__) . '/lib/CharacterService.php';

$client = new BlizzardClient(ba_config());
$svc = new CharacterService($client);

$r = $svc->load('eu', 'max', 'en_GB', 'retail', 'ravenholdt');
echo "Max model items: " . count($r['character']['model']['items'] ?? []) . "\n";

foreach ($r['character']['equipment'] as $it) {
    if (!is_array($it)) {
        continue;
    }
    $slot = (string) ($it['slot'] ?? '');
    if (in_array($slot, ['NECK', 'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2'], true)) {
        continue;
    }
    $did = (int) ($it['display_id'] ?? 0);
    $iid = (int) ($it['id'] ?? 0);
    $mog = (int) ($it['transmog_item_id'] ?? 0);
    if ($did > 0) {
        echo "OK  $slot id=$iid mog=$mog display=$did name={$it['name']}\n";
        continue;
    }
    echo "MISS $slot id=$iid mog=$mog name={$it['name']}\n";

    foreach (array_unique(array_filter([$iid, $mog])) as $probeId) {
        $url = 'https://www.wowhead.com/item=' . $probeId . '&xml';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => ['User-Agent: ForeverArmory/1.0', 'Accept: application/xml'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $m = [];
        preg_match('/icon\s+displayId="(\d+)"/', (string) $body, $m);
        echo "  xml $probeId code=$code display=" . ($m[1] ?? 'none') . ' len=' . strlen((string) $body) . "\n";

        if (empty($m[1])) {
            $ch = curl_init('https://www.wowhead.com/item=' . $probeId);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (compatible; ForeverArmory/1.0)'],
            ]);
            $html = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $m2 = [];
            preg_match('/"' . $probeId . '"\s*:\s*\{[^}]*"displayid"\s*:\s*(\d+)/', (string) $html, $m2);
            $m3 = [];
            preg_match('/"displayid"\s*:\s*(\d+)/', (string) $html, $m3);
            echo "  html $probeId code=$code display=" . ($m2[1] ?? 'no') . ' any=' . ($m3[1] ?? 'no') . ' len=' . strlen((string) $html) . "\n";
        }

        // Blizzard item endpoint
        $item = $client->getItem('retail', 'eu', (int) $probeId, 'en_GB');
        if (is_array($item)) {
            $preview = [
                'id' => $item['id'] ?? null,
                'name' => $item['name'] ?? null,
                'media' => $item['media']['key']['href'] ?? null,
                'preview_item' => isset($item['preview_item']),
                'inventory_type' => $item['inventory_type']['type'] ?? null,
            ];
            echo '  blizzard item: ' . json_encode($preview, JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "  blizzard item: null\n";
        }
    }
}

// Raw transmog appearance structure from equipment
$eq = $client->getEquipment('retail', 'eu', 'max', 'en_GB', 'ravenholdt');
foreach (($eq['equipped_items'] ?? []) as $row) {
    $slot = (string) ($row['slot']['type'] ?? '');
    if (in_array($slot, ['NECK', 'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2'], true)) {
        continue;
    }
    if (!empty($row['transmog'])) {
        echo "RAW transmog $slot: " . json_encode($row['transmog'], JSON_UNESCAPED_UNICODE) . "\n";
    }
}
