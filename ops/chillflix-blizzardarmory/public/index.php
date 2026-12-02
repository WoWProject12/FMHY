<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/helpers.php';
require_once dirname(__DIR__) . '/lib/CharacterService.php';
require_once dirname(__DIR__) . '/lib/CharacterSearch.php';
require_once dirname(__DIR__) . '/lib/AuctionService.php';
require_once dirname(__DIR__) . '/lib/PopulationService.php';
require_once dirname(__DIR__) . '/lib/HiddenShare.php';
require_once dirname(__DIR__) . '/lib/AppDownloads.php';

$config = ba_config();
$client = new BlizzardClient($config);
$service = new CharacterService($client);
$search = new CharacterSearch($client);
$auctions = new AuctionService($client, (string) ($config['cache_dir'] ?? ''));
$population = new PopulationService((string) ($config['cache_dir'] ?? ''), $client);

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$base = ba_base();
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base)) ?: '/';
}
$path = '/' . trim($path, '/');
if ($path === '//') {
    $path = '/';
}

$gameIds = implode('|', array_map('preg_quote', array_keys(ArmoryGames::all())));

// PWA shell files (must live at site root for correct service-worker scope).
if ($path === '/manifest.webmanifest' || $path === '/sw.js') {
    $file = dirname(__DIR__) . '/public' . $path;
    if (is_file($file)) {
        $types = [
            '/manifest.webmanifest' => 'application/manifest+json; charset=utf-8',
            '/sw.js' => 'application/javascript; charset=utf-8',
        ];
        header('Content-Type: ' . ($types[$path] ?? 'application/octet-stream'));
        header('Cache-Control: public, max-age=300');
        if ($path === '/sw.js') {
            header('Service-Worker-Allowed: ' . (ba_base() !== '' ? ba_base() . '/' : '/'));
        }
        readfile($file);
        exit;
    }
}

// Routes:
//   /                                      home / search
//   /forever/{region}/{slug}               Forever character (realmless)
//   /character/{region}/{slug}             Forever alias
//   /{game}/{region}/{realm}/{name}        Retail / Classic / …
//   /api/character/...                     JSON

// Same-origin proxy for Wowhead Zam model-viewer assets (avoids CORS)
if (preg_match('#^/mv/(modelviewer/(?:classic|live|wrath)/.+)$#', $path, $m)) {
    ba_proxy_zamimg($m[1]);
    exit;
}

// Same-origin cache for Blizzard / Zamimg icons & portraits (faster repeat loads)
if (preg_match('#^/img/([^/]+)/?$#', $path, $m)) {
    ba_proxy_remote_media(rawurldecode((string) $m[1]));
    exit;
}

// Auction House page
if (preg_match('#^/ah/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    if (!ArmoryGames::supportsAuctionHouse($game)) {
        $game = 'retail';
    }
    $region = ba_region((string) ($_GET['region'] ?? $config['default_region'] ?? 'eu'));
    if ($region === 'all') {
        $region = 'eu';
    }
    ba_render('ah', [
        'title' => 'Auction House — ' . (string) ($config['site_name'] ?? 'HiddenArmory'),
        'has_credentials' => $client->hasCredentials(),
        'default_game' => $game,
        'default_region' => $region,
        'game' => $game,
        'is_ah' => true,
    ]);
    exit;
}

// Counted app package download (APK / desktop shells)
if (preg_match('#^/download/([^/]+)/?$#', $path, $m)) {
    AppDownloads::serve(rawurldecode((string) $m[1]));
    exit;
}

// Desktop / mobile apps + downloads (hidden inside installed clients)
if (preg_match('#^/apps/?$#', $path)) {
    if (AppDownloads::isInstalledClient()) {
        header('Location: ' . ba_url('/'), true, 302);
        exit;
    }
    ba_render('apps', [
        'title' => 'Apps — ' . (string) ($config['site_name'] ?? 'HiddenArmory'),
        'is_apps' => true,
        'download_counts' => AppDownloads::counts(),
        'game' => ArmoryGames::normalize((string) ($_GET['game'] ?? $config['default_game'] ?? 'retail')),
    ]);
    exit;
}

// Realm population
if (preg_match('#^/pop/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    // Forever (and any client without a live feed) stays locked — default to Midnight.
    if (!PopulationService::hasLiveCounts($game)) {
        $game = 'retail';
    }
    $region = strtoupper(ba_region((string) ($_GET['region'] ?? 'all')));
    if (!in_array($region, ['EU', 'US', 'ALL'], true)) {
        $region = 'ALL';
    }
    ba_render('pop', [
        'title' => 'Population — ' . (string) ($config['site_name'] ?? 'HiddenArmory'),
        'default_game' => $game,
        'default_region' => $region,
        'game' => $game,
        'is_pop' => true,
    ]);
    exit;
}

// Population JSON
if (preg_match('#^/api/pop/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    $region = strtoupper(ba_region((string) ($_GET['region'] ?? 'all')));
    if (!in_array($region, ['EU', 'US', 'ALL'], true)) {
        $region = 'ALL';
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    echo json_encode($population->snapshot($game, $region), JSON_UNESCAPED_UNICODE);
    exit;
}

// AH connected realms
if (preg_match('#^/api/ah/realms/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    $region = ba_region((string) ($_GET['region'] ?? 'eu'));
    if ($region === 'all') {
        $region = 'eu';
    }
    $locale = ba_locale_for_region($region);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    echo json_encode([
        'game' => $game,
        'region' => $region,
        'supports' => ArmoryGames::supportsAuctionHouse($game),
        'commodities' => ArmoryGames::hasCommodities($game),
        'multi_house' => ArmoryGames::hasFactionAuctionHouses($game),
        'realms' => ArmoryGames::supportsAuctionHouse($game)
            ? $auctions->listConnectedRealms($game, $region, $locale)
            : [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AH faction houses (Era / Anniversary)
if (preg_match('#^/api/ah/houses/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'classic'));
    $region = ba_region((string) ($_GET['region'] ?? 'eu'));
    if ($region === 'all') {
        $region = 'eu';
    }
    $cr = (int) ($_GET['cr'] ?? 0);
    $locale = ba_locale_for_region($region);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    echo json_encode([
        'game' => $game,
        'region' => $region,
        'connected_realm_id' => $cr,
        'multi' => ArmoryGames::hasFactionAuctionHouses($game),
        'houses' => $cr > 0 ? $auctions->listAuctionHouses($game, $region, $cr, $locale) : [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// AH item search / browse
if (preg_match('#^/api/ah/search/?$#', $path)) {
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    $region = ba_region((string) ($_GET['region'] ?? 'eu'));
    if ($region === 'all') {
        $region = 'eu';
    }
    $locale = ba_locale_for_region($region);
    $cr = (int) ($_GET['cr'] ?? 0);
    $house = isset($_GET['house']) && $_GET['house'] !== '' ? (int) $_GET['house'] : null;
    $q = trim((string) ($_GET['q'] ?? ''));
    $mode = (string) ($_GET['mode'] ?? 'auctions');
    $limit = (int) ($_GET['limit'] ?? 40);
    $quality = (string) ($_GET['quality'] ?? '');
    $itemClass = (string) ($_GET['item_class'] ?? '');
    $itemSubclass = (string) ($_GET['item_subclass'] ?? '');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=60');
    echo json_encode(
        $auctions->search(
            $game,
            $region,
            $cr,
            $q,
            $locale,
            $house,
            $mode,
            $limit,
            $quality,
            $itemClass,
            $itemSubclass
        ),
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
    exit;
}

// Fuzzy character search → list of matches (realm optional)
if (preg_match('#^/api/search/?$#', $path)) {
    $q = trim((string) ($_GET['q'] ?? ''));
    $region = ba_region((string) ($_GET['region'] ?? $config['default_region'] ?? 'all'));
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    $realm = trim((string) ($_GET['realm'] ?? ''));
    $limit = (int) ($_GET['limit'] ?? 24);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=30');
    echo json_encode([
        'query' => $q,
        'region' => $region,
        'game' => $game,
        'realm' => $realm,
        'results' => $q === '' ? [] : $search->search($q, $region, $game, $limit, $realm),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if (preg_match('#^/api/character/(?:(' . $gameIds . ')/)?([a-zA-Z]{2})/([^/]+)(?:/([^/]+))?/?$#', $path, $m)) {
    $game = ArmoryGames::normalize($m[1] !== '' ? $m[1] : 'forever');
    $region = ba_region($m[2]);
    $locale = ba_locale_for_region($region);
    if (ArmoryGames::requiresRealm($game)) {
        $realm = (string) ($m[3] ?? '');
        $name = (string) ($m[4] ?? '');
        $result = $service->load($region, $name, $locale, $game, $realm);
    } else {
        $slug = ba_character_slug((string) ($m[3] ?? ''));
        $result = $service->load($region, $slug, $locale, $game);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=60');
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Missed exact lookup → home search results (fuzzy list), never a dead-end 404.
 *
 * @param list<array<string,mixed>> $results
 */
$renderSearchHome = static function (
    string $q,
    string $region,
    string $game,
    string $realm,
    array $results,
    ?string $notice = null
) use ($client, $config): void {
    ba_render('home', [
        'title' => (string) ($config['site_name'] ?? 'HiddenArmory'),
        'has_credentials' => $client->hasCredentials(),
        'default_region' => $region,
        'default_game' => $game,
        'search_query' => $q,
        'search_realm' => $realm,
        'search_results' => $results,
        'search_notice' => $notice,
    ]);
};

// Hidden share link: /h/{token} — same profile, masked name in the UI/URL.
if (preg_match('#^/h/([^/]+)/?$#', $path, $m)) {
    $decoded = HiddenShare::decode(rawurldecode((string) $m[1]));
    if ($decoded === null) {
        http_response_code(404);
        ba_render('home', [
            'title' => (string) ($config['site_name'] ?? 'HiddenArmory'),
            'has_credentials' => $client->hasCredentials(),
            'default_region' => ba_region((string) ($config['default_region'] ?? 'eu')),
            'default_game' => 'retail',
            'search_query' => '',
            'search_realm' => '',
            'search_results' => [],
            'search_notice' => 'That hidden link is invalid or expired.',
        ]);
        exit;
    }
    $game = $decoded['game'];
    $region = $decoded['region'];
    $realm = $decoded['realm'];
    $nameOrSlug = $decoded['name'];
    $locale = ba_locale_for_region($region);
    $result = ArmoryGames::requiresRealm($game)
        ? $service->load($region, $nameOrSlug, $locale, $game, $realm)
        : $service->load($region, $nameOrSlug, $locale, $game);
    if (empty($result['character'])) {
        http_response_code(404);
        ba_render('home', [
            'title' => (string) ($config['site_name'] ?? 'HiddenArmory'),
            'has_credentials' => $client->hasCredentials(),
            'default_region' => $region,
            'default_game' => $game,
            'search_query' => '',
            'search_realm' => '',
            'search_results' => [],
            'search_notice' => 'That hidden profile could not be loaded.',
        ]);
        exit;
    }
    header('Cache-Control: private, max-age=30');
    header('X-Robots-Tag: noindex, nofollow');
    ba_render('character', [
        'title' => 'Hidden — ' . (string) ($config['site_name'] ?? 'HiddenArmory'),
        'character' => $result['character'],
        'source' => $result['source'],
        'error' => $result['error'],
        'has_credentials' => $client->hasCredentials(),
        'region' => $region,
        'slug' => $nameOrSlug,
        'game' => $game,
        'realm' => $realm,
        'hidden_share' => true,
        'hidden_share_url' => HiddenShare::url($game, $region, $realm, $nameOrSlug),
    ]);
    exit;
}

// Forever realmless (and legacy /character alias)
if (preg_match('#^/(?:forever|character)/([a-zA-Z]{2})/([^/]+)/?$#', $path, $m)) {
    $region = ba_region($m[1]);
    $slug = ba_character_slug($m[2]);
    $locale = ba_locale_for_region($region);
    $result = $service->load($region, $slug, $locale, 'forever');
    if (empty($result['character'])) {
        $q = ba_display_name_from_slug($slug);
        $results = $search->search($q, $region, 'forever', 24);
        $renderSearchHome(
            $q,
            $region,
            'forever',
            '',
            $results,
            'No exact Forever character for “' . $q . '”. Pick a match below or try another spelling.'
        );
        exit;
    }
    header('Cache-Control: private, max-age=30');
    ba_render('character', [
        'title' => $result['character']['name'] . ' — Forever',
        'character' => $result['character'],
        'source' => $result['source'],
        'error' => $result['error'],
        'has_credentials' => $client->hasCredentials(),
        'region' => $region,
        'slug' => $slug,
        'game' => 'forever',
        'realm' => '',
        'hidden_share' => false,
        'hidden_share_url' => HiddenShare::url('forever', $region, '', (string) ($result['character']['name'] ?? $slug)),
    ]);
    exit;
}

// Realm-based games: /retail|classic|mop|anniversary/{region}/{realm}/{name}
if (preg_match('#^/(' . $gameIds . ')/([a-zA-Z]{2})/([^/]+)/([^/]+)/?$#', $path, $m)) {
    $game = ArmoryGames::normalize($m[1]);
    if (!ArmoryGames::requiresRealm($game)) {
        // e.g. mistaken /forever/eu/realm/name — treat last two as ignored realm + slug
        $region = ba_region($m[2]);
        $slug = ba_character_slug($m[4]);
        header('Location: ' . ArmoryGames::characterUrl('forever', $region, $slug), true, 302);
        exit;
    }
    $region = ba_region($m[2]);
    $realm = ba_realm_slug($m[3]);
    $name = ba_character_name($m[4]);
    $locale = ba_locale_for_region($region);
    $result = $service->load($region, $name, $locale, $game, $realm);
    $label = (string) (ArmoryGames::get($game)['label'] ?? $game);
    if (empty($result['character'])) {
        // Fuzzy list instead of hard 404 — wrong realm/typo still shows lookalikes.
        $results = $search->search($name, $region, $game, 24);
        $notice = 'No exact character for “' . $name . '”'
            . ($realm !== '' ? ' on ' . $realm : '')
            . '. Pick a match below.';
        $renderSearchHome($name, $region, $game, $realm, $results, $notice);
        exit;
    }
    header('Cache-Control: private, max-age=30');
    ba_render('character', [
        'title' => $result['character']['name'] . ' — ' . $label,
        'character' => $result['character'],
        'source' => $result['source'],
        'error' => $result['error'],
        'has_credentials' => $client->hasCredentials(),
        'region' => $region,
        'slug' => $name,
        'game' => $game,
        'realm' => $realm,
        'hidden_share' => false,
        'hidden_share_url' => HiddenShare::url($game, $region, $realm, (string) ($result['character']['name'] ?? $name)),
    ]);
    exit;
}

// /retail/eu/endoraftw  (name only, realm missing) → search list
if (preg_match('#^/(' . $gameIds . ')/([a-zA-Z]{2})/([^/]+)/?$#', $path, $m)) {
    $game = ArmoryGames::normalize($m[1]);
    $region = ba_region($m[2]);
    $maybe = rawurldecode((string) $m[3]);
    if (ArmoryGames::requiresRealm($game)) {
        $results = $search->search($maybe, $region, $game, 24);
        if (count($results) === 1 && !empty($results[0]['url'])) {
            $exact = CharacterSearch::fold((string) ($results[0]['name'] ?? '')) === CharacterSearch::fold($maybe);
            if ($exact) {
                header('Location: ' . (string) $results[0]['url'], true, 302);
                exit;
            }
        }
        $renderSearchHome(
            $maybe,
            $region,
            $game,
            '',
            $results,
            'Pick a realm match for “' . $maybe . '”.'
        );
        exit;
    }
}

if ($path === '/' || $path === '/index.php') {
    $q = trim((string) ($_GET['q'] ?? ''));
    $region = ba_region((string) ($_GET['region'] ?? $config['default_region'] ?? 'all'));
    $game = ArmoryGames::normalize((string) ($_GET['game'] ?? 'retail'));
    $realm = trim((string) ($_GET['realm'] ?? ''));
    $results = [];
    $notice = isset($_GET['notice']) ? trim((string) $_GET['notice']) : null;

    if ($q !== '') {
        $searchRegions = ba_search_regions($region);
        // Realm provided: try exact open, but fall back to fuzzy list on miss.
        if (ArmoryGames::requiresRealm($game) && $realm !== '') {
            foreach ($searchRegions as $tryRegion) {
                $locale = ba_locale_for_region($tryRegion);
                $direct = $service->load($tryRegion, ba_character_name($q), $locale, $game, ba_realm_slug($realm));
                if (!empty($direct['character'])) {
                    header('Location: ' . ArmoryGames::characterUrl($game, $tryRegion, $q, $realm));
                    exit;
                }
            }
            $results = $search->search($q, $region, $game, 24, $realm);
            $notice = 'No exact hit for “' . $q . '”'
                . ($realm !== '' ? ' on ' . $realm : '')
                . '. Showing close matches.';
            $renderSearchHome($q, $region, $game, $realm, $results, $notice);
            exit;
        }
        if (!ArmoryGames::requiresRealm($game) && !isset($_GET['list'])) {
            // Forever: try direct slug across selected regions first.
            $slug = ba_character_slug($q);
            foreach ($searchRegions as $tryRegion) {
                $direct = $service->load($tryRegion, $slug, ba_locale_for_region($tryRegion), 'forever');
                if (!empty($direct['character'])) {
                    header('Location: ' . ArmoryGames::characterUrl('forever', $tryRegion, $q));
                    exit;
                }
            }
        }
        $results = $search->search($q, $region, $game, 24, $realm);
        // Only auto-open an exact same-game name match (never a similar/prefix or cross-game fill-in).
        if (count($results) === 1 && !empty($results[0]['url'])) {
            $hit = $results[0];
            $exact = CharacterSearch::fold((string) ($hit['name'] ?? '')) === CharacterSearch::fold($q);
            $sameGame = ArmoryGames::normalize((string) ($hit['game'] ?? $game)) === $game;
            if ($exact && $sameGame) {
                header('Location: ' . (string) $hit['url'], true, 302);
                exit;
            }
        }
        if ($q !== '' && $results !== [] && $notice === null) {
            $notice = 'Similar names for “' . $q . '”. Pick a match below.';
        }
    }

    $renderSearchHome($q, $region, $game, $realm, $results, $notice);
    exit;
}

http_response_code(404);
ba_render('error', [
    'title' => 'Not found',
    'message' => 'That page does not exist.',
    'has_credentials' => $client->hasCredentials(),
]);
