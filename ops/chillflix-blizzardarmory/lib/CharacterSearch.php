<?php
declare(strict_types=1);

/**
 * Fuzzy character lookup when realm is unknown.
 * Retail/Classic: Raider.IO search index (prefix / similar names).
 * Forever: official Blizzard Forever armory HTML search (no profile search API),
 * with exact slug tries as a fast path / fallback.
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
    public function search(string $query, string $region, string $game, int $limit = 24): array
    {
        $query = trim($query);
        if (mb_strlen($query, 'UTF-8') < 2) {
            return [];
        }
        $region = ba_region($region);
        $game = ArmoryGames::normalize($game);
        $limit = max(1, min(40, $limit));

        if ($game === 'forever') {
            return $this->searchForever($query, $region, $limit);
        }

        return $this->searchRaiderIo($query, $region, $game, $limit);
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
        $hintLen = strlen($hint);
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
                } elseif (str_starts_with($surname, $hint) || str_starts_with($hint, $surname)) {
                    $bonus = 55;
                } else {
                    $dist = levenshtein(
                        $hint,
                        substr($surname, 0, max($hintLen, 1))
                    );
                    // Full-string distance for short surnames (wtf vs ftw = 2).
                    $fullDist = levenshtein($hint, $surname);
                    $best = min($dist, $fullDist);
                    if ($best <= 1) {
                        $bonus = 70;
                    } elseif ($best <= 2) {
                        $bonus = 50;
                    } elseif ($best <= 3 && max($hintLen, strlen($surname)) <= 6) {
                        $bonus = 30;
                    }
                    // Anagram / same letters (wtf ↔ ftw).
                    if ($bonus < 60) {
                        $a = str_split($hint);
                        $b = str_split($surname);
                        sort($a);
                        sort($b);
                        if ($a === $b) {
                            $bonus = max($bonus, 65);
                        }
                    }
                }
            }
            // Keep first-name matches visible even with a bad surname typo.
            if ($bonus === 0 && $firstFold !== '' && str_starts_with(self::fold($name), $firstFold)) {
                $bonus = 15;
            }
            $row['score'] = (int) ($row['score'] ?? 0) + $bonus;
        }
        unset($row);

        usort($rows, static function (array $a, array $b): int {
            $sc = ((int) ($b['score'] ?? 0)) <=> ((int) ($a['score'] ?? 0));
            if ($sc !== 0) {
                return $sc;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return array_slice($rows, 0, $limit);
    }

    /**
     * Parse https://worldofwarcraft.blizzard.com/{locale}/forever/{region}/armory/character?q=
     *
     * @return list<array<string,mixed>>
     */
    private function searchForeverArmory(string $query, string $region, int $limit): array
    {
        $cacheKey = 'forever_armory_' . md5(mb_strtolower($query, 'UTF-8') . '|' . $region . '|' . $limit);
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

        // Character cards: slug + display name, with optional level/class nearby.
        $pattern = '#href="/forever/'
            . preg_quote($region, '#')
            . '/armory/character/([a-z0-9\-]+)"[^>]*>'
            . '[\s\S]{0,1200}?'
            . 'Character-name[^>]*>([^<]+)'
            . '(?:[\s\S]{0,400}?Character-level[^>]*>\s*<b>(\d+)</b>\s*([^<]+))?#iu';

        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $slug = strtolower(trim((string) ($m[1] ?? '')));
                $name = trim(html_entity_decode((string) ($m[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
                if ($slug === '' || $name === '' || isset($seen[$slug])) {
                    continue;
                }
                $seen[$slug] = true;
                $level = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
                $class = isset($m[4]) ? trim(html_entity_decode((string) $m[4], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
                $class = preg_replace('/\s+/u', ' ', $class) ?? $class;

                $rows[] = $this->foreverRow(
                    $name,
                    $slug,
                    $region,
                    $class !== '' ? $class : null,
                    null,
                    $this->foreverScore($qFold, $name, $slug),
                    $level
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
                    null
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
        ?int $level
    ): array {
        $row = [
            'name' => $name,
            'realm' => 'Forever',
            'realm_slug' => '',
            'region' => $region,
            'game' => 'forever',
            'class' => $class,
            'faction' => $faction,
            'thumbnail' => null,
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
    private function searchRaiderIo(string $query, string $region, string $game, int $limit): array
    {
        // Ask Raider.IO for the raw query + folded ASCII variant for accent-tolerant hits.
        $terms = array_values(array_unique(array_filter([
            $query,
            self::fold($query),
        ], static fn ($t) => is_string($t) && mb_strlen($t, 'UTF-8') >= 2)));

        $rows = [];
        $seen = [];
        $qFold = self::fold($query);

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
                $score = 8;
                if ($nameFold === $qFold) {
                    $score = 100;
                } elseif ($qFold !== '' && str_starts_with($nameFold, $qFold)) {
                    $score = 85;
                } elseif ($qFold !== '' && str_contains($nameFold, $qFold)) {
                    $score = 55;
                } elseif ($qFold !== '' && levenshtein($qFold, substr($nameFold, 0, max(strlen($qFold), 1))) <= 2) {
                    $score = 40;
                }
                // Prefer longer shared prefix (Endoraft → Endoraftw).
                $prefix = 0;
                $max = min(strlen($qFold), strlen($nameFold));
                while ($prefix < $max && $qFold[$prefix] === $nameFold[$prefix]) {
                    $prefix++;
                }
                $score += min(20, $prefix * 2);
                if ($matchRegion === $region) {
                    $score += 15;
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
                    'same_region' => $matchRegion === $region,
                ];
            }
        }

        usort($rows, static function (array $a, array $b): int {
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
