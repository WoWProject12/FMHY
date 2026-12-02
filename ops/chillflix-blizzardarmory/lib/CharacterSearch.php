<?php
declare(strict_types=1);

/**
 * Fuzzy character lookup when realm is unknown.
 * Retail: Raider.IO search index (prefix / similar names).
 * Forever / Era / Classic (MoP) / Anniversary: official Blizzard armory HTML
 * (classic1x / classic / classicann / forever) — never retail Raider.IO.
 */
final class CharacterSearch
{
    private BlizzardClient $client;
    private string $cacheDir;
    private int $foreverSearchTtl = 120;

    public function __construct(BlizzardClient $client, ?string $cacheDir = null)
    {
        $this->client = $client;
        $this->cacheDir = $cacheDir !== null && $cacheDir !== ''
            ? $cacheDir
            : (function_exists('ba_config')
                ? (string) ((ba_config()['cache_dir'] ?? '') ?: sys_get_temp_dir())
                : sys_get_temp_dir());
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
    }

    /**
     * @return list<array{
     *   name:string,realm:string,realm_slug:string,region:string,game:string,
     *   class:?string,faction:?string,thumbnail:?string,url:string,score:int
     * }>
     */
    public function search(string $query, string $region, string $game, int $limit = 24, string $realm = ''): array
    {
        $query = trim($query);
        if (mb_strlen($query, 'UTF-8') < 2) {
            return [];
        }
        $regionKey = ba_region($region);
        $regions = ba_search_regions($regionKey);
        $game = ArmoryGames::normalize($game);
        $limit = max(1, min(40, $limit));
        $realm = trim($realm);

        // Forever + Era/Classic/Anniv: official Blizzard armory HTML (not retail Raider.IO).
        if (ArmoryGames::usesWebsiteArmorySearch($game)) {
            if ($game === 'forever') {
                if (count($regions) === 1) {
                    return $this->searchForever($query, $regions[0], $limit);
                }
                return $this->mergeRegionSearches(
                    $regions,
                    fn (string $reg): array => $this->searchForever($query, $reg, $limit),
                    $limit
                );
            }
            return $this->mergeRegionSearches(
                $regions,
                fn (string $reg): array => $this->searchRealmArmory($query, $reg, $game, $limit, $realm),
                $limit
            );
        }

        // Retail: Raider.IO is already multi-region; "all" means no single-region preference.
        $prefer = $regionKey === 'all' ? '' : $regions[0];
        return $this->searchRaiderIo($query, $prefer !== '' ? $prefer : 'eu', $game, $limit, $realm, $regionKey === 'all');
    }

    /**
     * @param list<string> $regions
     * @param callable(string):list<array<string,mixed>> $searchOne
     * @return list<array<string,mixed>>
     */
    private function mergeRegionSearches(array $regions, callable $searchOne, int $limit): array
    {
        if (count($regions) === 1) {
            return $searchOne($regions[0]);
        }
        $rows = [];
        $seen = [];
        foreach ($regions as $reg) {
            foreach ($searchOne($reg) as $row) {
                $key = mb_strtolower(
                    (string) ($row['name'] ?? '')
                    . '|'
                    . (string) ($row['realm_slug'] ?? $row['slug'] ?? '')
                    . '|'
                    . (string) ($row['region'] ?? $reg)
                    . '|'
                    . (string) ($row['game'] ?? ''),
                    'UTF-8'
                );
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rows[] = $row;
            }
        }
        usort($rows, static function (array $a, array $b): int {
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });
        return array_slice($rows, 0, $limit);
    }

    /** Fold accents so Endorä ≈ Endora for scoring / URL names. */
    public static function fold(string $value): string
    {
        $value = mb_strtolower(ba_ascii_fold(trim($value)), 'UTF-8');
        if ($value === '') {
            return '';
        }
        return preg_replace('/[^a-z0-9]+/u', '', $value) ?? $value;
    }

    /**
     * Era / MoP Classic / Anniversary: scrape
     * worldofwarcraft.blizzard.com/{locale}/{classic1x|classic|classicann}/{region}/armory/character?q=
     * Links are /{game}/{region}/armory/character/{realm-slug}/{name}.
     *
     * @return list<array<string,mixed>>
     */
    private function searchRealmArmory(
        string $query,
        string $region,
        string $game,
        int $limit,
        string $realmHint = ''
    ): array {
        $siteGame = ArmoryGames::websiteArmoryGame($game);
        $cacheKey = 'realm_armory_v1_' . md5(
            mb_strtolower($query, 'UTF-8') . '|' . $region . '|' . $game . '|' . $realmHint . '|' . $limit
        );
        $cached = $this->cacheGetJson($cacheKey);
        if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])) {
            /** @var list<array<string,mixed>> $rows */
            $rows = $cached['rows'];
            return array_slice($rows, 0, $limit);
        }

        $localePath = match ($region) {
            'us' => 'en-us',
            'kr' => 'ko-kr',
            'tw' => 'zh-tw',
            default => 'en-gb',
        };
        $url = 'https://worldofwarcraft.blizzard.com/'
            . $localePath
            . '/'
            . rawurlencode($siteGame)
            . '/'
            . rawurlencode($region)
            . '/armory/character?q='
            . rawurlencode($query);

        $html = $this->httpGet($url, [
            'Accept: text/html,application/xhtml+xml',
            'User-Agent: Mozilla/5.0 (compatible; HiddenArmory/1.0; +https://www.chillflix.lol/blizzardarmory)',
            'Accept-Language: en-GB,en;q=0.8',
        ]);
        if ($html === null || $html === '') {
            return [];
        }

        $rows = $this->parseRealmArmoryHtml($html, $region, $game, $siteGame, $query, $realmHint);
        usort($rows, static function (array $a, array $b): int {
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });
        $rows = array_slice($rows, 0, $limit);
        $this->cacheSetJson($cacheKey, ['rows' => $rows], $this->foreverSearchTtl);
        return $rows;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function parseRealmArmoryHtml(
        string $html,
        string $region,
        string $game,
        string $siteGame,
        string $query,
        string $realmHint = ''
    ): array {
        $qFold = self::fold($query);
        $realmHintSlug = $realmHint !== '' ? ba_realm_slug($realmHint) : '';
        $rows = [];
        $seen = [];
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $pathPrefix = '/' . $siteGame . '/' . $region . '/armory/character/';
        $pathQuoted = preg_quote($pathPrefix, '#');

        // Prefer per-card parse: SortTable rows stay isolated (avatars are often missing).
        $cards = preg_split('/(?=<a class="Link SortTable-row")/i', $html) ?: [];
        foreach ($cards as $card) {
            if ($card === '' || !str_contains($card, 'SortTable-row')) {
                continue;
            }
            if (!preg_match(
                '#href="' . $pathQuoted . '([a-z0-9\-]+)/([a-z0-9\-]+)/?"#i',
                $card,
                $hm
            )) {
                continue;
            }
            $realmSlug = strtolower(trim((string) ($hm[1] ?? '')));
            $nameSlug = strtolower(trim((string) ($hm[2] ?? '')));
            if ($realmSlug === '' || $nameSlug === '') {
                continue;
            }
            $dedupe = $nameSlug . '|' . $realmSlug . '|' . $region;
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;

            $name = ba_display_name_from_slug($nameSlug);
            if (preg_match('#Character-name[^>]*>\s*([^<]+)#i', $card, $nm)) {
                $parsed = trim((string) $nm[1]);
                if ($parsed !== '') {
                    $name = preg_replace('/\s+/u', ' ', $parsed) ?? $parsed;
                }
            }
            $realmName = ba_display_name_from_slug($realmSlug);
            if (preg_match('#Character-realm[^>]*>\s*([^<]+)#i', $card, $rm)) {
                $parsed = trim((string) $rm[1]);
                if ($parsed !== '') {
                    $realmName = preg_replace('/\s+/u', ' ', $parsed) ?? $parsed;
                }
            }

            $classLabel = null;
            $level = null;
            if (preg_match('#Character-level[^>]*>\s*<b>(\d+)</b>\s*([^<]*)#i', $card, $lm)) {
                $level = (int) $lm[1];
                $classLabel = trim((string) ($lm[2] ?? ''));
                $classLabel = preg_replace('/\s+/u', ' ', $classLabel) ?? $classLabel;
                if ($classLabel === '') {
                    $classLabel = null;
                }
            }
            if ($classLabel === null && preg_match('#Character--([A-Z]+)#', $card, $cm)) {
                $classLabel = ucwords(strtolower(str_replace('_', ' ', $cm[1])));
            }

            $thumb = null;
            if (preg_match(
                '#https://render\.worldofwarcraft\.com/[^"\'\s)]+-avatar[^"\'\s)]*#i',
                $card,
                $tm
            )) {
                $thumb = $tm[0];
            }

            $faction = null;
            if (preg_match(
                '#SortTable-col SortTable-data text-nowrap">\s*(Alliance|Horde)\s*<#i',
                $card,
                $fm
            )) {
                $faction = ucfirst(strtolower($fm[1]));
            }

            $score = $this->foreverScore($qFold, $name, $nameSlug);
            if ($realmHintSlug !== '' && $realmSlug === $realmHintSlug) {
                $score += 25;
            }

            $row = [
                'name' => $name,
                'realm' => $realmName,
                'realm_slug' => $realmSlug,
                'region' => $region,
                'game' => $game,
                'class' => $classLabel,
                'faction' => $faction,
                'thumbnail' => $thumb,
                'url' => ArmoryGames::characterUrl($game, $region, $name, $realmSlug),
                'score' => $score,
                'same_region' => true,
                'same_realm' => $realmHintSlug !== '' && $realmSlug === $realmHintSlug,
            ];
            if ($level !== null && $level > 0) {
                $row['level'] = $level;
            }
            $rows[] = $row;
        }

        // Fallback: unique realm/name links when SortTable markup is absent.
        if ($rows === [] && preg_match_all(
            '#' . $pathQuoted . '([a-z0-9\-]+)/([a-z0-9\-]+)/?#i',
            $html,
            $linkMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        )) {
            foreach ($linkMatches as $lm) {
                $realmSlug = strtolower(trim((string) ($lm[1][0] ?? '')));
                $nameSlug = strtolower(trim((string) ($lm[2][0] ?? '')));
                if ($realmSlug === '' || $nameSlug === '') {
                    continue;
                }
                $dedupe = $nameSlug . '|' . $realmSlug . '|' . $region;
                if (isset($seen[$dedupe])) {
                    continue;
                }
                $seen[$dedupe] = true;
                $pos = (int) ($lm[0][1] ?? 0);
                $window = substr($html, max(0, $pos - 200), 1600);
                $thumb = null;
                if (preg_match(
                    '#https://render\.worldofwarcraft\.com/[^"\'\s)]+-avatar[^"\'\s)]*#i',
                    $window,
                    $tm
                )) {
                    $thumb = $tm[0];
                }
                $name = ba_display_name_from_slug($nameSlug);
                if (preg_match('#Character-name[^>]*>\s*([^<]+)#i', $window, $nm)) {
                    $parsed = trim((string) $nm[1]);
                    if ($parsed !== '') {
                        $name = preg_replace('/\s+/u', ' ', $parsed) ?? $parsed;
                    }
                }
                $realmName = ba_display_name_from_slug($realmSlug);
                if (preg_match('#Character-realm[^>]*>\s*([^<]+)#i', $window, $rm)) {
                    $parsed = trim((string) $rm[1]);
                    if ($parsed !== '') {
                        $realmName = preg_replace('/\s+/u', ' ', $parsed) ?? $parsed;
                    }
                }
                $score = $this->foreverScore($qFold, $name, $nameSlug);
                if ($realmHintSlug !== '' && $realmSlug === $realmHintSlug) {
                    $score += 25;
                }
                $rows[] = [
                    'name' => $name,
                    'realm' => $realmName,
                    'realm_slug' => $realmSlug,
                    'region' => $region,
                    'game' => $game,
                    'class' => null,
                    'faction' => null,
                    'thumbnail' => $thumb,
                    'url' => ArmoryGames::characterUrl($game, $region, $name, $realmSlug),
                    'score' => $score,
                    'same_region' => true,
                    'same_realm' => $realmHintSlug !== '' && $realmSlug === $realmHintSlug,
                ];
            }
        }

        return $rows;
    }

    /**
     * Forever has no Battle.net character-search API. Use the official armory
     * HTML results, then fall back to exact slug probes.
     *
     * Multi-word typos like "Endora wtf" (meant "Endora Ftw") fall back to a
     * first-name armory search, then rank by surname similarity.
     *
     * @return list<array<string,mixed>>
     */
    private function searchForever(string $query, string $region, int $limit): array
    {
        $rows = $this->searchForeverArmory($query, $region, $limit);
        if ($rows !== []) {
            return $rows;
        }

        $parts = $this->foreverNameParts($query);
        if (count($parts) >= 2) {
            $first = $parts[0];
            $surnameHint = $parts[1];
            $firstRows = $this->searchForeverArmory($first, $region, max($limit, 24));
            if ($firstRows === []) {
                $firstRows = $this->searchForeverExactSlugs($first . '-' . $surnameHint, $region, $limit);
            }
            if ($firstRows !== []) {
                return $this->rankForeverBySurname($firstRows, $first, $surnameHint, $limit);
            }
        }

        // Fallback: exact slug / hyphen-split probes when the website is down.
        return $this->searchForeverExactSlugs($query, $region, $limit);
    }

    /**
     * Split "Endora Ftw" / "endora-ftw" / "endoraftw" into first + surname hints.
     *
     * @return list<string>
     */
    private function foreverNameParts(string $query): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
        if ($q === '') {
            return [];
        }
        if (preg_match('/^(.+?)[\s\-_]+(.+)$/u', $q, $m)) {
            $a = self::fold((string) $m[1]);
            $b = self::fold((string) $m[2]);
            return ($a !== '' && $b !== '') ? [$a, $b] : [];
        }
        // Compact compound with no separator: prefer first-name lengths 3–8.
        $compact = self::fold($q);
        if (strlen($compact) < 5) {
            return [];
        }
        // Only useful as a hint when exact armory already failed — return empty
        // here so slug-candidate fallback handles unspaced forms.
        return [];
    }

    /**
     * Prefer surnames close to the typed hint (typos / swaps like wtf↔ftw).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function rankForeverBySurname(array $rows, string $firstFold, string $surnameHint, int $limit): array
    {
        $hint = self::fold($surnameHint);
        foreach ($rows as &$row) {
            $name = (string) ($row['name'] ?? '');
            $slug = (string) ($row['slug'] ?? '');
            $surname = '';
            if (str_contains($name, ' ')) {
                $bits = preg_split('/\s+/u', $name) ?: [];
                $surname = self::fold((string) end($bits));
            } elseif (str_contains($slug, '-')) {
                $bits = explode('-', $slug, 2);
                $surname = self::fold((string) ($bits[1] ?? ''));
            }
            $bonus = 0;
            if ($surname !== '' && $hint !== '') {
                if ($surname === $hint) {
                    $bonus = 80;
                } else {
                    $fullDist = levenshtein($hint, $surname);
                    if ($fullDist <= 1) {
                        $bonus = 70;
                    } elseif ($fullDist <= 2 && max(strlen($hint), strlen($surname)) <= 8) {
                        $bonus = 55;
                    }
                    // Anagram / same letters (wtf ↔ ftw).
                    $a = str_split($hint);
                    $b = str_split($surname);
                    sort($a);
                    sort($b);
                    if ($a === $b) {
                        $bonus = max($bonus, 65);
                    }
                }
            }
            $row['_surname_bonus'] = $bonus;
            $row['score'] = (int) ($row['score'] ?? 0) + $bonus;
        }
        unset($row);

        // Prefer close surnames; if the user typed a surname and nothing is close,
        // return nothing for this region (avoids flooding EU+US with unrelated Endora*).
        $close = array_values(array_filter(
            $rows,
            static fn (array $r): bool => ((int) ($r['_surname_bonus'] ?? 0)) >= 55
        ));
        if ($close !== []) {
            $rows = $close;
        } elseif ($hint !== '') {
            return [];
        }

        usort($rows, static function (array $a, array $b): int {
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        foreach ($rows as &$row) {
            unset($row['_surname_bonus']);
        }
        unset($row);

        return array_slice($rows, 0, $limit);
    }

    /**
     * Parse https://worldofwarcraft.blizzard.com/{locale}/forever/{region}/armory/character?q=
     *
     * @return list<array<string,mixed>>
     */
    private function searchForeverArmory(string $query, string $region, int $limit): array
    {
        $cacheKey = 'forever_armory_v2_' . md5(mb_strtolower($query, 'UTF-8') . '|' . $region . '|' . $limit);
        $cached = $this->cacheGetJson($cacheKey);
        if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])) {
            /** @var list<array<string,mixed>> $rows */
            $rows = $cached['rows'];
            return array_slice($rows, 0, $limit);
        }

        $localePath = match ($region) {
            'us' => 'en-us',
            'kr' => 'ko-kr',
            'tw' => 'zh-tw',
            default => 'en-gb',
        };
        $url = 'https://worldofwarcraft.blizzard.com/'
            . $localePath
            . '/forever/'
            . rawurlencode($region)
            . '/armory/character?q='
            . rawurlencode($query);

        $html = $this->httpGet($url, [
            'Accept: text/html,application/xhtml+xml',
            'User-Agent: Mozilla/5.0 (compatible; HiddenArmory/1.0; +https://www.chillflix.lol/blizzardarmory)',
            'Accept-Language: en-GB,en;q=0.8',
        ]);
        if ($html === null || $html === '') {
            return [];
        }

        $rows = $this->parseForeverArmoryHtml($html, $region, $query);
        usort($rows, static function (array $a, array $b): int {
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });
        $rows = array_slice($rows, 0, $limit);
        $this->cacheSetJson($cacheKey, ['rows' => $rows], $this->foreverSearchTtl);
        return $rows;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function parseForeverArmoryHtml(string $html, string $region, string $query): array
    {
        $qFold = self::fold($query);
        $rows = [];
        $seen = [];
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Map slug → avatar from render CDN URLs next to character links.
        $avatars = [];
        if (preg_match_all(
            '#(?:href="/forever/' . preg_quote($region, '#') . '/armory/character/([a-z0-9\-]+)/?"[^>]*>[\s\S]{0,900}?background-image:\s*url\((["\']?)(https://render\.worldofwarcraft\.com/[^)"\']+-avatar[^)"\']*)\2\)'
            . '|background-image:\s*url\((["\']?)(https://render\.worldofwarcraft\.com/[^)"\']+-avatar[^)"\']*)\4\)[\s\S]{0,900}?href="/forever/'
            . preg_quote($region, '#') . '/armory/character/([a-z0-9\-]+))#iu',
            $html,
            $avMatches,
            PREG_SET_ORDER
        )) {
            foreach ($avMatches as $am) {
                $slug = strtolower(trim((string) (($am[1] ?? '') !== '' ? $am[1] : ($am[6] ?? ''))));
                $thumb = trim((string) (($am[3] ?? '') !== '' ? $am[3] : ($am[5] ?? '')));
                if ($slug !== '' && $thumb !== '' && !isset($avatars[$slug])) {
                    $avatars[$slug] = $thumb;
                }
            }
        }
        // Simpler pass: for each avatar URL, find nearest character slug in a window.
        if ($avatars === [] && preg_match_all(
            '#https://render\.worldofwarcraft\.com/forever-[a-z]+/character/\d+/\d+-avatar(?:-sd)?\.jpg#i',
            $html,
            $urlMatches,
            PREG_OFFSET_CAPTURE
        )) {
            foreach ($urlMatches[0] as [$thumb, $pos]) {
                $window = substr($html, max(0, $pos - 700), 1400);
                if (preg_match(
                    '#/forever/' . preg_quote($region, '#') . '/armory/character/([a-z0-9\-]+)#i',
                    $window,
                    $sm
                )) {
                    $slug = strtolower($sm[1]);
                    if (!isset($avatars[$slug])) {
                        $avatars[$slug] = $thumb;
                    }
                }
            }
        }

        // Character cards: slug + display name, with optional level/class nearby.
        $pattern = '#href="/forever/'
            . preg_quote($region, '#')
            . '/armory/character/([a-z0-9\-]+)/?"[^>]*>'
            . '[\s\S]{0,1400}?'
            . 'Character-name[^>]*>([^<]+)'
            . '(?:[\s\S]{0,500}?Character-level[^>]*>\s*<b>(\d+)</b>\s*([^<]+))?#iu';

        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $slug = strtolower(trim((string) ($m[1] ?? '')));
                $name = trim((string) ($m[2] ?? ''));
                $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
                if ($slug === '' || $name === '' || isset($seen[$slug])) {
                    continue;
                }
                $seen[$slug] = true;
                $level = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
                $class = isset($m[4]) ? trim((string) $m[4]) : '';
                $class = preg_replace('/\s+/u', ' ', $class) ?? $class;

                $rows[] = $this->foreverRow(
                    $name,
                    $slug,
                    $region,
                    $class !== '' ? $class : null,
                    null,
                    $this->foreverScore($qFold, $name, $slug),
                    $level,
                    $avatars[$slug] ?? null
                );
            }
        }

        // Fallback: slug links only (still better than retail lookalikes).
        if ($rows === [] && preg_match_all(
            '#/forever/' . preg_quote($region, '#') . '/armory/character/([a-z0-9\-]+)#i',
            $html,
            $slugMatches
        )) {
            foreach ($slugMatches[1] as $slugRaw) {
                $slug = strtolower(trim((string) $slugRaw));
                if ($slug === '' || isset($seen[$slug])) {
                    continue;
                }
                $seen[$slug] = true;
                $name = ba_display_name_from_slug($slug);
                $rows[] = $this->foreverRow(
                    $name,
                    $slug,
                    $region,
                    null,
                    null,
                    $this->foreverScore($qFold, $name, $slug),
                    null,
                    $avatars[$slug] ?? null
                );
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function searchForeverExactSlugs(string $query, string $region, int $limit): array
    {
        $candidates = $this->foreverSlugCandidates($query);
        $rows = [];
        $seen = [];
        $qFold = self::fold($query);

        foreach ($candidates as $try) {
            if ($try === '' || isset($seen[$try])) {
                continue;
            }
            $seen[$try] = true;
            $profile = $this->client->getCharacter('forever', $region, $try, ba_locale_for_region($region));
            if ($profile === null || empty($profile['id'])) {
                continue;
            }
            $name = trim((string) ($profile['name'] ?? ''));
            if (!empty($profile['surname'])) {
                $name = trim($name . ' ' . (string) $profile['surname']);
            }
            if ($name === '' && !empty($profile['name_search'])) {
                $name = trim((string) $profile['name_search']);
            }
            if ($name === '') {
                $name = ba_display_name_from_slug($try);
            }
            $rows[] = $this->foreverRow(
                $name,
                $try,
                $region,
                (string) ($profile['character_class']['name'] ?? '') ?: null,
                (string) ($profile['faction']['name'] ?? '') ?: null,
                $this->foreverScore($qFold, $name, $try),
                isset($profile['level']) ? (int) $profile['level'] : null
            );
            if (count($rows) >= $limit) {
                break;
            }
        }

        usort($rows, static function (array $a, array $b): int {
            return ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
        });
        return array_slice($rows, 0, $limit);
    }

    /**
     * Build Forever slug candidates: exact, spaced, and hyphen splits for compounds.
     *
     * @return list<string>
     */
    private function foreverSlugCandidates(string $query): array
    {
        $slug = ba_character_slug($query);
        $out = [];
        foreach ([
            $slug,
            ba_character_slug(str_replace(['-', '_'], ' ', $query)),
            ba_character_slug(preg_replace('/\s+/', '-', $query) ?? $query),
        ] as $try) {
            if (is_string($try) && $try !== '') {
                $out[] = $try;
            }
        }

        // endoraftw → endora-ftw (prefer first-name lengths 3–8 when unspaced).
        $compact = preg_replace('/[^a-z0-9]/', '', strtolower(ba_ascii_fold($query))) ?? '';
        if (strlen($compact) >= 4 && !str_contains($slug, '-')) {
            $max = strlen($compact);
            for ($i = 3; $i <= min(8, $max - 2); $i++) {
                $out[] = substr($compact, 0, $i) . '-' . substr($compact, $i);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array<string,mixed>
     */
    private function foreverRow(
        string $name,
        string $slug,
        string $region,
        ?string $class,
        ?string $faction,
        int $score,
        ?int $level,
        ?string $thumbnail = null
    ): array {
        $row = [
            'name' => $name,
            'realm' => 'Forever',
            'realm_slug' => '',
            'region' => $region,
            'game' => 'forever',
            'class' => $class,
            'faction' => $faction,
            'thumbnail' => $thumbnail,
            'url' => ArmoryGames::characterUrl('forever', $region, $slug),
            'score' => $score,
            'same_region' => true,
            'slug' => $slug,
        ];
        if ($level !== null && $level > 0) {
            $row['level'] = $level;
        }
        return $row;
    }

    private function foreverScore(string $qFold, string $name, string $slug): int
    {
        if ($qFold === '') {
            return 10;
        }
        $nameFold = self::fold($name);
        $slugFold = self::fold($slug);
        $score = 8;
        if ($nameFold === $qFold || $slugFold === $qFold) {
            $score = 100;
        } elseif (str_starts_with($nameFold, $qFold) || str_starts_with($slugFold, $qFold)) {
            $score = 85;
        } elseif (str_contains($nameFold, $qFold) || str_contains($slugFold, $qFold)) {
            $score = 60;
        } elseif (levenshtein($qFold, substr($nameFold, 0, max(strlen($qFold), 1))) <= 2) {
            $score = 40;
        }
        $prefix = 0;
        $max = min(strlen($qFold), strlen($nameFold));
        while ($prefix < $max && $qFold[$prefix] === $nameFold[$prefix]) {
            $prefix++;
        }
        $score += min(20, $prefix * 2);
        return $score;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function searchRaiderIo(
        string $query,
        string $region,
        string $game,
        int $limit,
        string $realmHint = '',
        bool $allRegions = false
    ): array {
        $qFold = self::fold($query);
        $terms = $this->raiderIoTerms($query);
        $realmHintSlug = $realmHint !== '' ? ba_realm_slug($realmHint) : '';
        // When browsing EU+US together, only keep those two regions in the list.
        $allowRegions = $allRegions ? ['eu' => true, 'us' => true] : null;

        $rows = [];
        $seen = [];

        foreach ($terms as $term) {
            $url = 'https://raider.io/api/search?term=' . rawurlencode($term);
            $raw = $this->httpGet($url);
            if ($raw === null || $raw === '') {
                continue;
            }
            $json = json_decode($raw, true);
            if (!is_array($json)) {
                continue;
            }

            foreach ($json['matches'] ?? [] as $match) {
                if (!is_array($match) || ($match['type'] ?? '') !== 'character') {
                    continue;
                }
                $data = $match['data'] ?? null;
                if (!is_array($data)) {
                    continue;
                }
                $name = (string) ($data['name'] ?? $match['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $realmSlug = (string) ($data['realm']['slug'] ?? $data['realm']['altSlug'] ?? '');
                $realmName = (string) ($data['realm']['name'] ?? $realmSlug);
                $matchRegion = ba_region((string) ($data['region']['slug'] ?? $region));
                if ($allowRegions !== null && !isset($allowRegions[$matchRegion])) {
                    continue;
                }
                $dedupe = mb_strtolower($name . '|' . $realmSlug . '|' . $matchRegion, 'UTF-8');
                if (isset($seen[$dedupe])) {
                    continue;
                }
                $seen[$dedupe] = true;

                $thumb = (string) ($data['thumbnail_url'] ?? '');
                if ($thumb !== '' && str_starts_with($thumb, '//')) {
                    $thumb = 'https:' . $thumb;
                }

                $nameFold = self::fold($name);
                // Drop distant noise pulled in by short typo/prefix terms.
                if ($qFold !== '' && $nameFold !== '') {
                    $dist = levenshtein(
                        $qFold,
                        strlen($nameFold) > 255 ? substr($nameFold, 0, 255) : $nameFold
                    );
                    $maxLen = max(strlen($qFold), strlen($nameFold));
                    if ($dist > 3 && !str_starts_with($nameFold, $qFold) && !str_starts_with($qFold, $nameFold)) {
                        // Allow shared long prefixes (Endora* typos).
                        $shared = 0;
                        $cap = min(strlen($qFold), strlen($nameFold));
                        while ($shared < $cap && $qFold[$shared] === $nameFold[$shared]) {
                            $shared++;
                        }
                        if ($shared < 4 || $dist > 4) {
                            continue;
                        }
                    }
                } else {
                    $dist = 99;
                    $maxLen = 1;
                }

                $score = 8;
                if ($nameFold === $qFold) {
                    $score = 100;
                } elseif ($qFold !== '' && str_starts_with($nameFold, $qFold)) {
                    $score = 85;
                } elseif ($qFold !== '' && str_contains($nameFold, $qFold)) {
                    $score = 55;
                } elseif ($dist <= 1) {
                    $score = 92;
                } elseif ($dist <= 2 && $maxLen <= 16) {
                    $score = 78;
                } elseif ($dist <= 3 && $maxLen <= 16) {
                    $score = 55;
                }
                // Anagram of whole name (endorawtf ↔ endoraftw).
                if ($score < 90 && strlen($nameFold) === strlen($qFold) && $qFold !== '') {
                    $a = str_split($qFold);
                    $b = str_split($nameFold);
                    sort($a);
                    sort($b);
                    if ($a === $b) {
                        $score = max($score, 88);
                    }
                }
                // Prefer longer shared prefix (Endoraft → Endoraftw).
                $prefix = 0;
                $max = min(strlen($qFold), strlen($nameFold));
                while ($prefix < $max && $qFold[$prefix] === $nameFold[$prefix]) {
                    $prefix++;
                }
                $score += min(20, $prefix * 2);
                if (!$allRegions && $matchRegion === $region) {
                    $score += 15;
                } elseif ($allRegions && ($matchRegion === 'eu' || $matchRegion === 'us')) {
                    $score += 8;
                }
                if ($realmHintSlug !== '' && ba_realm_slug($realmSlug) === $realmHintSlug) {
                    $score += 25;
                }

                $rows[] = [
                    'name' => $name,
                    'realm' => $realmName,
                    'realm_slug' => $realmSlug,
                    'region' => $matchRegion,
                    'game' => $game,
                    'class' => (string) ($data['class']['name'] ?? ''),
                    'faction' => (string) ($data['faction'] ?? ''),
                    'thumbnail' => $thumb !== '' ? $thumb : null,
                    'url' => ArmoryGames::characterUrl($game, $matchRegion, $name, $realmSlug),
                    'score' => $score,
                    'same_region' => $allRegions ? in_array($matchRegion, ['eu', 'us'], true) : ($matchRegion === $region),
                    'same_realm' => $realmHintSlug !== '' && ba_realm_slug($realmSlug) === $realmHintSlug,
                ];
            }

            // Enough solid hits — stop expanding typo terms.
            if (count($rows) >= $limit && $term === $terms[0]) {
                // keep going through typo terms only when the exact term was empty/weak
            }
            if ($rows !== [] && $term === $terms[0] && count(array_filter(
                $rows,
                static fn (array $r): bool => ((int) ($r['score'] ?? 0)) >= 100
            )) > 0) {
                break;
            }
        }

        usort($rows, static function (array $a, array $b): int {
            $realm = ((int) (!empty($b['same_realm']))) <=> ((int) (!empty($a['same_realm'])));
            if ($realm !== 0) {
                return $realm;
            }
            $sr = ((int) (!empty($b['same_region']))) <=> ((int) (!empty($a['same_region'])));
            if ($sr !== 0) {
                return $sr;
            }
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return array_slice($rows, 0, $limit);
    }

    /**
     * Query + folded form + typo variants (trailing anagrams / adjacent swaps / prefixes).
     *
     * @return list<string>
     */
    private function raiderIoTerms(string $query): array
    {
        $fold = self::fold($query);
        $terms = [$query, $fold];

        // Adjacent swaps: Endorawtf → Endoratwf, Endorawft, …
        if (strlen($fold) >= 4) {
            $chars = str_split($fold);
            $n = count($chars);
            for ($i = max(0, $n - 4); $i < $n - 1; $i++) {
                $swap = $chars;
                $tmp = $swap[$i];
                $swap[$i] = $swap[$i + 1];
                $swap[$i + 1] = $tmp;
                $terms[] = implode('', $swap);
            }
        }

        // Trailing 3-letter anagrams: …wtf → …ftw / …twf / …
        if (strlen($fold) >= 5) {
            $head = substr($fold, 0, -3);
            $tail = substr($fold, -3);
            foreach ($this->stringPermutations($tail) as $perm) {
                $terms[] = $head . $perm;
            }
        }

        // Prefixes so Endorawtf can discover Endoraftw via Endora / Endoraft.
        if (strlen($fold) >= 6) {
            for ($len = strlen($fold) - 1; $len >= 5; $len--) {
                $terms[] = substr($fold, 0, $len);
            }
        }

        $out = [];
        $seen = [];
        foreach ($terms as $t) {
            $t = trim((string) $t);
            if ($t === '' || mb_strlen($t, 'UTF-8') < 2) {
                continue;
            }
            $key = mb_strtolower($t, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $t;
            if (count($out) >= 12) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function stringPermutations(string $value): array
    {
        $value = strtolower($value);
        $len = strlen($value);
        if ($len <= 1) {
            return [$value];
        }
        if ($len > 4) {
            return [$value];
        }
        $chars = str_split($value);
        $perms = [];
        $build = static function (array $pool, string $prefix) use (&$build, &$perms): void {
            if ($pool === []) {
                $perms[] = $prefix;
                return;
            }
            $used = [];
            foreach ($pool as $i => $ch) {
                if (isset($used[$ch])) {
                    continue;
                }
                $used[$ch] = true;
                $rest = $pool;
                unset($rest[$i]);
                $build(array_values($rest), $prefix . $ch);
            }
        };
        $build($chars, '');
        return $perms;
    }

    /**
     * @param list<string> $headers
     */
    private function httpGet(string $url, array $headers = []): ?string
    {
        if ($headers === []) {
            $headers = [
                'Accept: application/json',
                'User-Agent: ForeverArmory/1.0',
            ];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300 && is_string($body)) {
                return $body;
            }
            return null;
        }

        $ctx = stream_context_create([
            'http' => [
                'timeout' => 10,
                'header' => implode("\r\n", $headers) . "\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) ? $body : null;
    }

    private function cacheGetJson(string $key): ?array
    {
        $path = $this->cacheDir . '/' . $key . '.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['expires'], $data['payload'])) {
            return null;
        }
        if ((int) $data['expires'] < time()) {
            @unlink($path);
            return null;
        }
        return is_array($data['payload']) ? $data['payload'] : null;
    }

    private function cacheSetJson(string $key, array $payload, int $ttl): void
    {
        $path = $this->cacheDir . '/' . $key . '.json';
        $raw = json_encode([
            'expires' => time() + max(1, $ttl),
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE);
        if (is_string($raw)) {
            @file_put_contents($path, $raw, LOCK_EX);
        }
    }
}
