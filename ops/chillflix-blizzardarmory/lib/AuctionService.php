<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/AuctionCategories.php';
require_once __DIR__ . '/BlizzardClient.php';
require_once __DIR__ . '/IconService.php';
require_once __DIR__ . '/helpers.php';

/**
 * Connected-realm Auction House snapshots + item search.
 */
final class AuctionService
{
    private BlizzardClient $client;
    private IconService $icons;
    private string $cacheDir;
    private int $snapshotTtl = 900;

    public function __construct(BlizzardClient $client, ?string $cacheDir = null)
    {
        $this->client = $client;
        $this->icons = new IconService(
            ($cacheDir !== null && $cacheDir !== '' ? $cacheDir : null)
        );
        $this->cacheDir = $cacheDir !== null && $cacheDir !== ''
            ? rtrim($cacheDir, '/') . '/ah'
            : (function_exists('ba_config')
                ? rtrim((string) ((ba_config()['cache_dir'] ?? '') ?: sys_get_temp_dir()), '/') . '/ah'
                : sys_get_temp_dir() . '/ah');
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    /**
     * @return list<array{id:int,label:string,realms:list<array{id:int,name:string,slug:string}>,slugs:string}>
     */
    public function listConnectedRealms(string $game, string $region, string $locale): array
    {
        $game = ArmoryGames::normalize($game);
        $region = ba_region($region);
        if ($region === 'all') {
            $region = 'eu';
        }
        if (!ArmoryGames::supportsAuctionHouse($game)) {
            return [];
        }

        $cacheKey = $this->cacheDir . '/realms_' . $game . '_' . $region . '_' . md5($locale) . '.json';
        $cached = $this->readCacheFile($cacheKey);
        if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])) {
            /** @var list<array{id:int,label:string,realms:list<array{id:int,name:string,slug:string}>,slugs:string}> $rows */
            $rows = $cached['rows'];
            return $rows;
        }

        $index = $this->client->getConnectedRealmIndex($game, $region, $locale);
        $ids = [];
        foreach (($index['connected_realms'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $href = (string) ($row['href'] ?? '');
            if ($href !== '' && preg_match('#connected-realm/(\d+)#', $href, $m)) {
                $ids[] = (int) $m[1];
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        $ns = ArmoryGames::dynamicNamespace($game, $region);
        $requests = [];
        foreach ($ids as $id) {
            $requests['cr_' . $id] = [
                'region' => $region,
                'path' => '/data/wow/connected-realm/' . $id,
                'namespace' => $ns,
                'locale' => $locale,
                'ttl' => 86400,
                'timeout' => 20,
            ];
        }
        $fetched = $requests !== [] ? $this->client->getMany($requests) : [];

        $rows = [];
        foreach ($ids as $id) {
            $cr = $fetched['cr_' . $id] ?? null;
            if (!is_array($cr)) {
                continue;
            }
            $realms = [];
            foreach (($cr['realms'] ?? []) as $realm) {
                if (!is_array($realm)) {
                    continue;
                }
                $name = $realm['name'] ?? '';
                if (is_array($name)) {
                    $name = (string) ($name[$locale] ?? $name['en_GB'] ?? $name['en_US'] ?? reset($name) ?: '');
                }
                $name = trim((string) $name);
                $slug = (string) ($realm['slug'] ?? ba_realm_slug($name));
                if ($name === '') {
                    $name = ba_display_name_from_slug($slug !== '' ? $slug : (string) $id);
                }
                $realms[] = [
                    'id' => (int) ($realm['id'] ?? 0),
                    'name' => $name,
                    'slug' => $slug,
                ];
            }
            if ($realms === []) {
                continue;
            }
            usort($realms, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
            $label = implode(' / ', array_map(static fn (array $r): string => $r['name'], $realms));
            $slugs = implode(' ', array_map(static fn (array $r): string => $r['slug'] . ' ' . $r['name'], $realms));
            $rows[] = [
                'id' => (int) $id,
                'label' => $label,
                'realms' => $realms,
                'slugs' => mb_strtolower($slugs, 'UTF-8'),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        $this->writeCacheFile($cacheKey, ['rows' => $rows], 86400);
        return $rows;
    }

    /**
     * @return list<array{id:int,name:string}>
     */
    public function listAuctionHouses(string $game, string $region, int $connectedRealmId, string $locale): array
    {
        if (!ArmoryGames::hasFactionAuctionHouses($game)) {
            return [['id' => 0, 'name' => 'Auction House']];
        }
        $index = $this->client->getAuctionHousesIndex($game, $region, $connectedRealmId, $locale);
        $out = [];
        foreach (($index['auctions'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                $href = (string) ($row['key']['href'] ?? $row['href'] ?? '');
                if ($href !== '' && preg_match('#/auctions/(\d+)#', $href, $m)) {
                    $id = (int) $m[1];
                }
            }
            $name = $row['name'] ?? '';
            if (is_array($name)) {
                $name = (string) ($name[$locale] ?? $name['en_GB'] ?? reset($name) ?: '');
            }
            $name = trim((string) $name);
            if ($id <= 0) {
                continue;
            }
            if ($name === '') {
                $name = 'Auction House #' . $id;
            }
            $out[] = ['id' => $id, 'name' => $name];
        }
        return $out;
    }

    /**
     * Search AH listings by item id or name (Wowhead top results → AH snapshot).
     *
     * @return array{
     *   game:string,region:string,connected_realm_id:int,house_id:?int,mode:string,
     *   query:string,total_auctions:int,unique_items:int,available:bool,notice:?string,
     *   results:list<array<string,mixed>>
     * }
     */
    public function search(
        string $game,
        string $region,
        int $connectedRealmId,
        string $query,
        string $locale,
        ?int $houseId = null,
        string $mode = 'auctions',
        int $limit = 40,
        string $quality = '',
        string $itemClass = '',
        string $itemSubclass = ''
    ): array {
        $game = ArmoryGames::normalize($game);
        $region = ba_region($region);
        if ($region === 'all') {
            $region = 'eu';
        }
        $query = trim($query);
        $limit = max(1, min(60, $limit));
        $mode = $mode === 'commodities' ? 'commodities' : 'auctions';
        $quality = strtoupper(trim($quality));
        if (!in_array($quality, ['POOR', 'COMMON', 'UNCOMMON', 'RARE', 'EPIC', 'LEGENDARY', 'ARTIFACT', 'HEIRLOOM'], true)) {
            $quality = '';
        }
        $itemClass = trim($itemClass);
        $itemSubclass = trim($itemSubclass);
        $hasClassFilter = $itemClass !== '' || $itemSubclass !== '';

        $empty = [
            'game' => $game,
            'region' => $region,
            'connected_realm_id' => $connectedRealmId,
            'house_id' => $houseId,
            'mode' => $mode,
            'query' => $query,
            'quality' => $quality,
            'item_class' => $itemClass,
            'item_subclass' => $itemSubclass,
            'client' => self::clientProfile($game),
            'total_auctions' => 0,
            'unique_items' => 0,
            'available' => false,
            'notice' => null,
            'results' => [],
        ];

        if (!ArmoryGames::supportsAuctionHouse($game)) {
            $empty['notice'] = 'Auction House data is not available for Forever.';
            return $empty;
        }
        if ($mode === 'commodities' && !ArmoryGames::hasCommodities($game)) {
            $empty['notice'] = 'Commodities are only available for Retail.';
            return $empty;
        }
        if ($mode === 'auctions' && $connectedRealmId <= 0) {
            $empty['notice'] = 'Pick a connected realm first.';
            return $empty;
        }

        $snapshot = $mode === 'commodities'
            ? $this->commoditySnapshot($game, $region, $locale)
            : $this->auctionSnapshot($game, $region, $connectedRealmId, $locale, $houseId);

        if ($snapshot === null) {
            if (ArmoryGames::hasFactionAuctionHouses($game)) {
                $empty['notice'] = 'Blizzard is not publishing Classic Era / Anniversary auction snapshots right now (API 404). Retail and MoP Classic still work.';
            } else {
                $empty['notice'] = 'Could not load auction data for this realm — try another connected realm.';
            }
            return $empty;
        }

        $byItem = $snapshot['by_item'];
        $empty['available'] = true;
        $empty['total_auctions'] = (int) ($snapshot['total'] ?? 0);
        $empty['unique_items'] = count($byItem);

        $itemIds = $this->resolveItemIds($game, $query, $hasClassFilter ? max($limit * 4, 80) : $limit);
        if ($query !== '' && $itemIds === []) {
            $empty['notice'] = 'No items matched “' . $query . '”.';
            return $empty;
        }

        // No query: browse cheapest listings; with a class plate, scan deeper so Armor→Plate hits.
        if ($itemIds === []) {
            $pairs = [];
            foreach ($byItem as $id => $agg) {
                $unit = (int) ($agg['min_unit'] ?? 0);
                if ($unit <= 0) {
                    continue;
                }
                $pairs[] = [(int) $id, $unit];
            }
            usort($pairs, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $scan = $hasClassFilter || $quality !== '' ? min(count($pairs), 900) : min(24, $limit);
            $itemIds = array_map(static fn (array $p): int => $p[0], array_slice($pairs, 0, $scan));
        }

        $results = [];
        $scanned = 0;
        foreach ($itemIds as $itemId) {
            $scanned++;
            $agg = $byItem[(string) $itemId] ?? $byItem[$itemId] ?? null;
            $meta = $this->itemMeta($game, $region, $itemId, $locale);
            if ($quality !== '' && ($meta['quality'] ?? '') !== $quality) {
                continue;
            }
            if ($hasClassFilter && !AuctionCategories::matches(
                (string) ($meta['item_class'] ?? ''),
                (string) ($meta['item_subclass'] ?? ''),
                $itemClass,
                $itemSubclass
            )) {
                continue;
            }
            if (!is_array($agg)) {
                // Name suggest hit with no AH listings — still show a stub so the user knows.
                if ($query !== '') {
                    $results[] = $this->resultRow($itemId, $meta, null);
                }
                continue;
            }
            $results[] = $this->resultRow($itemId, $meta, $agg);
            if ($hasClassFilter && $query === '' && count($results) >= $limit) {
                break;
            }
        }

        usort($results, static function (array $a, array $b): int {
            $ao = !empty($a['on_ah']) ? 0 : 1;
            $bo = !empty($b['on_ah']) ? 0 : 1;
            if ($ao !== $bo) {
                return $ao <=> $bo;
            }
            $au = (int) ($a['min_unit'] ?? PHP_INT_MAX);
            $bu = (int) ($b['min_unit'] ?? PHP_INT_MAX);
            if ($au !== $bu) {
                return $au <=> $bu;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        $empty['results'] = array_slice($results, 0, $limit);
        if ($empty['results'] === [] && $query === '' && $quality === '' && !$hasClassFilter) {
            $empty['notice'] = 'No auctions found on this house.';
        } elseif ($empty['results'] === [] && ($quality !== '' || $hasClassFilter)) {
            $label = $itemSubclass !== '' ? $itemSubclass : ($itemClass !== '' ? $itemClass : '');
            if ($quality !== '' && $label !== '') {
                $empty['notice'] = 'No ' . ucfirst(strtolower($quality)) . ' ' . $label . ' auctions matched.';
            } elseif ($quality !== '') {
                $empty['notice'] = 'No ' . ucfirst(strtolower($quality)) . ' items matched.';
            } else {
                $empty['notice'] = 'No ' . $label . ' auctions matched on this house.';
            }
        }
        return $empty;
    }

    /**
     * Per-client AH chrome / copy for the UI.
     *
     * @return array{id:string,skin:string,title:string,subtitle:string,browse_label:string,has_commodities:bool,has_faction_houses:bool,money_label:string}
     */
    public static function clientProfile(string $game): array
    {
        $game = ArmoryGames::normalize($game);
        return match ($game) {
            'retail' => [
                'id' => 'retail',
                'skin' => 'retail',
                'title' => 'Auction House',
                'subtitle' => 'Connected-realm buyouts · region commodities',
                'browse_label' => 'Browse',
                'has_commodities' => true,
                'has_faction_houses' => false,
                'money_label' => 'Buyout',
            ],
            'mop' => [
                'id' => 'mop',
                'skin' => 'mop',
                'title' => 'Auction House',
                'subtitle' => 'MoP Classic · shared connected-realm AH',
                'browse_label' => 'Browse',
                'has_commodities' => false,
                'has_faction_houses' => false,
                'money_label' => 'Buyout',
            ],
            'anniversary' => [
                'id' => 'anniversary',
                'skin' => 'classic',
                'title' => 'Auction House',
                'subtitle' => 'Anniversary realms · Alliance / Horde / Blackwater',
                'browse_label' => 'Browse',
                'has_commodities' => false,
                'has_faction_houses' => true,
                'money_label' => 'Buyout',
            ],
            default => [
                'id' => 'classic',
                'skin' => 'classic',
                'title' => 'Auction House',
                'subtitle' => 'Classic Era · Alliance / Horde / Blackwater',
                'browse_label' => 'Browse',
                'has_commodities' => false,
                'has_faction_houses' => true,
                'money_label' => 'Buyout',
            ],
        };
    }

    /**
     * @param array<string,mixed> $meta
     * @param array<string,mixed>|null $agg
     * @return array<string,mixed>
     */
    private function resultRow(int $itemId, array $meta, ?array $agg): array
    {
        $minBuy = is_array($agg) && isset($agg['min_buyout']) ? (int) $agg['min_buyout'] : null;
        $minUnit = is_array($agg) && isset($agg['min_unit']) ? (int) $agg['min_unit'] : null;
        $samples = [];
        if (is_array($agg) && isset($agg['samples']) && is_array($agg['samples'])) {
            foreach ($agg['samples'] as $sample) {
                if (!is_array($sample)) {
                    continue;
                }
                $buy = isset($sample['buyout']) ? (int) $sample['buyout'] : null;
                $unit = isset($sample['unit']) ? (int) $sample['unit'] : null;
                $samples[] = [
                    'quantity' => (int) ($sample['quantity'] ?? 1),
                    'buyout' => $buy,
                    'unit' => $unit,
                    'buyout_parts' => $buy !== null ? self::moneyParts($buy) : null,
                    'unit_parts' => $unit !== null ? self::moneyParts($unit) : null,
                    'time_left' => (string) ($sample['time_left'] ?? ''),
                    'time_left_label' => self::timeLeftLabel((string) ($sample['time_left'] ?? '')),
                ];
            }
        }

        return [
            'item_id' => $itemId,
            'name' => $meta['name'],
            'quality' => $meta['quality'],
            'quality_class' => $meta['quality_class'],
            'icon_url' => $meta['icon_url'],
            'item_class' => $meta['item_class'],
            'item_subclass' => $meta['item_subclass'],
            'level' => $meta['level'],
            'required_level' => $meta['required_level'],
            'quantity' => is_array($agg) ? (int) ($agg['quantity'] ?? 0) : 0,
            'auctions' => is_array($agg) ? (int) ($agg['auctions'] ?? 0) : 0,
            'min_buyout' => $minBuy,
            'min_unit' => $minUnit,
            'min_buyout_text' => $minBuy !== null ? self::formatCopper($minBuy) : '',
            'min_unit_text' => $minUnit !== null ? self::formatCopper($minUnit) : '',
            'min_buyout_parts' => $minBuy !== null ? self::moneyParts($minBuy) : null,
            'min_unit_parts' => $minUnit !== null ? self::moneyParts($minUnit) : null,
            'time_left' => is_array($agg) ? (string) ($agg['soonest'] ?? '') : '',
            'time_left_label' => self::timeLeftLabel(is_array($agg) ? (string) ($agg['soonest'] ?? '') : ''),
            'samples' => $samples,
            'on_ah' => is_array($agg),
        ];
    }

    /** @return array{gold:int,silver:int,copper:int} */
    public static function moneyParts(int $copper): array
    {
        $copper = max(0, $copper);
        return [
            'gold' => intdiv($copper, 10000),
            'silver' => intdiv($copper % 10000, 100),
            'copper' => $copper % 100,
        ];
    }

    public static function timeLeftLabel(string $code): string
    {
        return match (strtoupper($code)) {
            'SHORT' => 'Short',
            'MEDIUM' => 'Medium',
            'LONG' => 'Long',
            'VERY_LONG' => 'Very Long',
            default => $code !== '' ? ucwords(strtolower(str_replace('_', ' ', $code))) : '—',
        };
    }

    /**
     * @return list<int>
     */
    private function resolveItemIds(string $game, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        if (preg_match('/^\d{1,10}$/', $query)) {
            return [(int) $query];
        }
        return $this->wowheadSuggestItemIds($game, $query, $limit);
    }

    /**
     * @return list<int>
     */
    private function wowheadSuggestItemIds(string $game, string $query, int $limit): array
    {
        $cacheKey = $this->cacheDir . '/suggest_' . md5($game . '|' . mb_strtolower($query, 'UTF-8')) . '.json';
        $cached = $this->readCacheFile($cacheKey);
        if (is_array($cached) && isset($cached['ids']) && is_array($cached['ids'])) {
            return array_map('intval', array_slice($cached['ids'], 0, $limit));
        }

        $path = ArmoryGames::wowheadSearchPath($game);
        $url = 'https://www.wowhead.com' . $path . '/search?q=' . rawurlencode($query);
        $html = $this->httpGet($url);
        $ids = [];
        if (is_string($html) && $html !== '') {
            if (preg_match('/WH\.SearchPage\.showTopResults\((\[.*?\])\);/s', $html, $m)) {
                $arr = json_decode($m[1], true);
                if (is_array($arr)) {
                    foreach ($arr as $row) {
                        if (!is_array($row) || (int) ($row['type'] ?? 0) !== 3) {
                            continue;
                        }
                        $id = (int) ($row['typeId'] ?? 0);
                        if ($id > 0) {
                            $ids[] = $id;
                        }
                    }
                }
            }
            // Fallback: item= links
            if ($ids === [] && preg_match_all('/\bitem[=:](\d{2,10})\b/i', $html, $mm)) {
                foreach ($mm[1] as $rawId) {
                    $ids[] = (int) $rawId;
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        $this->writeCacheFile($cacheKey, ['ids' => $ids], 3600);
        return array_slice($ids, 0, $limit);
    }

    /**
     * @return array{total:int,by_item:array<string,array{quantity:int,auctions:int,min_buyout:?int,min_unit:?int}>}|null
     */
    private function auctionSnapshot(
        string $game,
        string $region,
        int $connectedRealmId,
        string $locale,
        ?int $houseId
    ): ?array {
        $houseKey = $houseId !== null && $houseId > 0 ? (string) $houseId : 'main';
        $cacheKey = $this->cacheDir . '/snap_v2_' . $game . '_' . $region . '_' . $connectedRealmId . '_' . $houseKey . '.json';
        $cached = $this->readCacheFile($cacheKey);
        if (is_array($cached) && isset($cached['by_item']) && is_array($cached['by_item'])) {
            return [
                'total' => (int) ($cached['total'] ?? 0),
                'by_item' => $cached['by_item'],
            ];
        }

        $useHouse = ArmoryGames::hasFactionAuctionHouses($game) ? $houseId : null;
        if (ArmoryGames::hasFactionAuctionHouses($game) && ($useHouse === null || $useHouse <= 0)) {
            $houses = $this->listAuctionHouses($game, $region, $connectedRealmId, $locale);
            $useHouse = (int) (($houses[0]['id'] ?? 0));
            if ($useHouse <= 0) {
                return null;
            }
        }

        $raw = $this->client->getAuctions($game, $region, $connectedRealmId, $locale, $useHouse);
        if (!is_array($raw)) {
            return null;
        }
        // Some connected realms return a valid payload with zero auctions.
        $auctions = $raw['auctions'] ?? [];
        if (!is_array($auctions)) {
            return null;
        }

        $summary = $this->summarizeAuctions($auctions);
        $this->writeCacheFile($cacheKey, $summary, $this->snapshotTtl);
        return $summary;
    }

    /**
     * @return array{total:int,by_item:array<string,array{quantity:int,auctions:int,min_buyout:?int,min_unit:?int}>}|null
     */
    private function commoditySnapshot(string $game, string $region, string $locale): ?array
    {
        $cacheKey = $this->cacheDir . '/commodities_v2_' . $game . '_' . $region . '.json';
        $cached = $this->readCacheFile($cacheKey);
        if (is_array($cached) && isset($cached['by_item']) && is_array($cached['by_item'])) {
            return [
                'total' => (int) ($cached['total'] ?? 0),
                'by_item' => $cached['by_item'],
            ];
        }

        $raw = $this->client->getCommodities($game, $region, $locale);
        if (!is_array($raw) || !isset($raw['auctions']) || !is_array($raw['auctions'])) {
            return null;
        }
        $summary = $this->summarizeAuctions($raw['auctions']);
        $this->writeCacheFile($cacheKey, $summary, $this->snapshotTtl);
        return $summary;
    }

    /**
     * @param list<mixed> $auctions
     * @return array{total:int,by_item:array<string,array<string,mixed>>}
     */
    private function summarizeAuctions(array $auctions): array
    {
        $byItem = [];
        $total = 0;
        $timeRank = ['SHORT' => 1, 'MEDIUM' => 2, 'LONG' => 3, 'VERY_LONG' => 4];
        foreach ($auctions as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = $row['item'] ?? null;
            $itemId = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
            if ($itemId <= 0) {
                continue;
            }
            $qty = max(1, (int) ($row['quantity'] ?? 1));
            $buyout = null;
            if (isset($row['buyout']) && is_numeric($row['buyout'])) {
                $buyout = (int) $row['buyout'];
            } elseif (isset($row['unit_price']) && is_numeric($row['unit_price'])) {
                // Commodities are unit-priced.
                $buyout = (int) $row['unit_price'] * $qty;
            }
            $unit = null;
            if (isset($row['unit_price']) && is_numeric($row['unit_price'])) {
                $unit = (int) $row['unit_price'];
            } elseif ($buyout !== null && $buyout > 0) {
                $unit = intdiv($buyout, $qty);
            }
            // Skip bid-only noise for min buyout tables.
            if ($buyout === null && $unit === null) {
                continue;
            }

            $timeLeft = strtoupper((string) ($row['time_left'] ?? ''));
            $key = (string) $itemId;
            if (!isset($byItem[$key])) {
                $byItem[$key] = [
                    'quantity' => 0,
                    'auctions' => 0,
                    'min_buyout' => null,
                    'min_unit' => null,
                    'soonest' => '',
                    'samples' => [],
                ];
            }
            $byItem[$key]['quantity'] += $qty;
            $byItem[$key]['auctions']++;
            if ($buyout !== null && $buyout > 0) {
                $prev = $byItem[$key]['min_buyout'];
                if ($prev === null || $buyout < $prev) {
                    $byItem[$key]['min_buyout'] = $buyout;
                }
            }
            if ($unit !== null && $unit > 0) {
                $prev = $byItem[$key]['min_unit'];
                if ($prev === null || $unit < $prev) {
                    $byItem[$key]['min_unit'] = $unit;
                }
            }
            if ($timeLeft !== '') {
                $cur = (string) ($byItem[$key]['soonest'] ?? '');
                $curRank = $timeRank[$cur] ?? 99;
                $newRank = $timeRank[$timeLeft] ?? 99;
                if ($newRank < $curRank) {
                    $byItem[$key]['soonest'] = $timeLeft;
                }
            }

            // Keep a few cheapest unit samples for the in-game style detail pane.
            $sample = [
                'quantity' => $qty,
                'buyout' => $buyout,
                'unit' => $unit,
                'time_left' => $timeLeft,
            ];
            $samples = $byItem[$key]['samples'];
            $samples[] = $sample;
            usort($samples, static function (array $a, array $b): int {
                $au = (int) ($a['unit'] ?? PHP_INT_MAX);
                $bu = (int) ($b['unit'] ?? PHP_INT_MAX);
                return $au <=> $bu;
            });
            $byItem[$key]['samples'] = array_slice($samples, 0, 5);
            $total++;
        }

        return ['total' => $total, 'by_item' => $byItem];
    }

    /**
     * @return array{
     *   name:string,quality:string,quality_class:string,icon_url:?string,
     *   item_class:string,item_subclass:string,level:?int,required_level:?int
     * }
     */
    private function itemMeta(string $game, string $region, int $itemId, string $locale): array
    {
        $name = 'Item #' . $itemId;
        $quality = 'COMMON';
        $icon = null;
        $itemClass = '';
        $itemSubclass = '';
        $level = null;
        $reqLevel = null;

        $item = $this->client->getItem($game, $region, $itemId, $locale);
        if (is_array($item)) {
            $n = $item['name'] ?? '';
            if (is_array($n)) {
                $n = (string) ($n[$locale] ?? $n['en_GB'] ?? reset($n) ?: '');
            }
            $n = trim((string) $n);
            if ($n !== '') {
                $name = $n;
            }
            $quality = strtoupper((string) ($item['quality']['type'] ?? $quality));
            $itemClass = trim((string) ($item['item_class']['name'] ?? ''));
            $itemSubclass = trim((string) ($item['item_subclass']['name'] ?? ''));
            if (isset($item['level']) && is_numeric($item['level'])) {
                $level = (int) $item['level'];
            }
            if (isset($item['required_level']) && is_numeric($item['required_level'])) {
                $reqLevel = (int) $item['required_level'];
            }
        }

        $media = $this->client->getItemMedia($game, $region, $itemId, $locale);
        if (is_array($media)) {
            foreach (($media['assets'] ?? []) as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                if (($asset['key'] ?? '') === 'icon' && !empty($asset['value'])) {
                    $icon = (string) $asset['value'];
                    break;
                }
            }
        }
        if ($icon === null) {
            $icon = $this->icons->iconUrl($itemId);
        }

        if (!in_array($quality, ['POOR', 'COMMON', 'UNCOMMON', 'RARE', 'EPIC', 'LEGENDARY', 'ARTIFACT', 'HEIRLOOM'], true)) {
            $quality = 'COMMON';
        }

        return [
            'name' => $name,
            'quality' => $quality,
            'quality_class' => ba_quality_class($quality),
            'icon_url' => $icon,
            'item_class' => $itemClass,
            'item_subclass' => $itemSubclass,
            'level' => $level,
            'required_level' => $reqLevel,
        ];
    }

    public static function formatCopper(int $copper): string
    {
        if ($copper <= 0) {
            return '0';
        }
        $g = intdiv($copper, 10000);
        $s = intdiv($copper % 10000, 100);
        $c = $copper % 100;
        $parts = [];
        if ($g > 0) {
            $parts[] = number_format($g) . 'g';
        }
        if ($s > 0 || $g > 0) {
            $parts[] = $s . 's';
        }
        $parts[] = $c . 'c';
        return implode(' ', $parts);
    }

    private function readCacheFile(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $wrap = json_decode($raw, true);
        if (!is_array($wrap) || !isset($wrap['expires']) || !array_key_exists('data', $wrap)) {
            return null;
        }
        if ((int) $wrap['expires'] < time()) {
            @unlink($file);
            return null;
        }
        return is_array($wrap['data']) ? $wrap['data'] : null;
    }

    private function writeCacheFile(string $file, array $data, int $ttl): void
    {
        @file_put_contents($file, json_encode([
            'expires' => time() + max(1, $ttl),
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE));
    }

    private function httpGet(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            $raw = @file_get_contents($url);
            return is_string($raw) ? $raw : null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'User-Agent: Mozilla/5.0 (compatible; HiddenArmory/1.0)',
                'Accept: text/html,application/xhtml+xml',
            ],
        ]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($out === false || $code < 200 || $code >= 300) {
            return null;
        }
        return (string) $out;
    }
}
