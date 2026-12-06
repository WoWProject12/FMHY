# VAPlayer deep play-test — Spider-Man: Brand New Day (969681)

## Their end

| Check | Result |
|-------|--------|
| `vaplayer.ru` | HTTP 200 |
| `va_src` → nextgen embed | HTTP 200, captcha gate present |
| streamdata CDN host | `subscriptionbusinesshub.site` (rotated off banned `onlinecoachingacademy.site`) |

Upstream works. The earlier empty/black VA case was **our VPS IP banned on the old CDN host**, not VA missing the title.

## Our pipeline (player VPS, direct IP)

| Step | Result |
|------|--------|
| Unlock (cache) | `ok`, 2 streams, title matched |
| Master `?token=` | HTTP 200 `#EXTM3U` |
| Variant **without** token | HTTP 403 CF HTML |
| Variant **with** token | HTTP 200 media playlist |
| Segment with token | HTTP 200 MPEG-TS (`0x47` sync) |
| Public `vaplayer-resolve` | `ok` / `via: cache` / 2 streams |
| NovaHD / Cine4K controls | both playable |

`cinepro` / `segproxy` already re-attach `token=` / `cast_token=` on absolute `/pl/` children (`UPSTREAM_AUTH_QUERY_KEYS`).

## WARP note

Do **not** send VA CDN through WARP SOCKS. On the current good host:

- VPS direct → master/variant/segment OK
- WARP `:40000` → 403 blocked

WARP stays required for NovaHD / 7Movies Orion, not for VAPlayer CDN.

## Hardening shipped

`scripts/vaplayer-unlock.py` (mirrored `ops/patches/vaplayer-unlock.py`):

1. **Probe master** after host-token stamp; refuse to cache non-`#EXTM3U` / CF-blocked masters.
2. **On `cdn-host-blocked`**: invalidate cache and raise (no more `cache-stale` banned URLs that black-screen Auto).
3. **Skip blocked origins** when streamdata returns multiple hosts.
4. Recognize `subscriptionbusinesshub.site` in the CDN host matcher.
