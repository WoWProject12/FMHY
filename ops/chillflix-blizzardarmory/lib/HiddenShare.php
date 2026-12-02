<?php
declare(strict_types=1);

require_once __DIR__ . '/ArmoryGames.php';
require_once __DIR__ . '/helpers.php';

/**
 * Opaque share links that load a real character profile without putting the
 * character name in the URL (or in the page chrome when opened).
 *
 * Token format: base64url(payloadJson) . "." . base64url(hmac8)
 */
final class HiddenShare
{
    /** @return array{game:string,region:string,realm:string,name:string}|null */
    public static function decode(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }
        [$body, $sig] = explode('.', $token, 2);
        $payloadRaw = self::b64decode($body);
        $sigRaw = self::b64decode($sig);
        if ($payloadRaw === null || $sigRaw === null || $sigRaw === '') {
            return null;
        }
        $expect = substr(hash_hmac('sha256', $payloadRaw, self::secret(), true), 0, 8);
        if (!hash_equals($expect, $sigRaw)) {
            return null;
        }
        $data = json_decode($payloadRaw, true);
        if (!is_array($data)) {
            return null;
        }
        $game = ArmoryGames::normalize((string) ($data['g'] ?? ''));
        $region = ba_region((string) ($data['r'] ?? 'eu'));
        if ($region === 'all') {
            $region = 'eu';
        }
        $realm = ba_realm_slug((string) ($data['realm'] ?? ''));
        $name = trim((string) ($data['n'] ?? ''));
        if ($name === '') {
            return null;
        }
        if (ArmoryGames::requiresRealm($game) && $realm === '') {
            return null;
        }
        if (!ArmoryGames::requiresRealm($game)) {
            $name = ba_character_slug($name);
            $realm = '';
        } else {
            $name = ba_character_name($name);
        }
        return [
            'game' => $game,
            'region' => $region,
            'realm' => $realm,
            'name' => $name,
        ];
    }

    public static function encode(string $game, string $region, string $realm, string $name): string
    {
        $game = ArmoryGames::normalize($game);
        $region = ba_region($region);
        if ($region === 'all') {
            $region = 'eu';
        }
        $realm = ArmoryGames::requiresRealm($game) ? ba_realm_slug($realm) : '';
        $name = ArmoryGames::requiresRealm($game)
            ? ba_character_name($name)
            : ba_character_slug($name);
        $payload = json_encode([
            'g' => $game,
            'r' => $region,
            'realm' => $realm,
            'n' => $name,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload) || $payload === '') {
            return '';
        }
        $sig = substr(hash_hmac('sha256', $payload, self::secret(), true), 0, 8);
        return self::b64encode($payload) . '.' . self::b64encode($sig);
    }

    public static function url(string $game, string $region, string $realm, string $name): string
    {
        $token = self::encode($game, $region, $realm, $name);
        if ($token === '') {
            return '';
        }
        $path = ba_url('/h/' . rawurlencode($token));
        // Prefer absolute share links so Copy hidden link pastes a usable URL.
        $host = trim((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || str_contains($host, "\n") || str_contains($host, "\r")) {
            return $path;
        }
        $protoHeader = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        $https = $protoHeader === 'https'
            || (!empty($_SERVER['HTTPS']) && (string) $_SERVER['HTTPS'] !== 'off')
            || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
        return ($https ? 'https' : 'http') . '://' . $host . $path;
    }

    private static function secret(): string
    {
        $cfg = ba_config();
        $secret = (string) ($cfg['hidden_share_secret'] ?? '');
        if ($secret !== '') {
            return $secret;
        }
        // Stable fallback from existing Blizzard secret so tokens survive deploys
        // without a dedicated config key.
        $fallback = (string) ($cfg['blizzard_client_secret'] ?? '')
            . '|' . (string) ($cfg['blizzard_client_id'] ?? '')
            . '|hidden-armory-share';
        return hash('sha256', $fallback);
    }

    private static function b64encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64decode(string $value): ?string
    {
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        return $raw === false ? null : $raw;
    }
}
