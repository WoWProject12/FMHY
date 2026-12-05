# VAPlayer empty on Spider-Man: Brand New Day (969681)

## Tested 2026-12-05

Unlock **does** find the title (captcha + streamdata + wasm decrypt → 2 URLs).
Both land on CDN host `onlinecoachingacademy.site`.

That host returns Cloudflare **Website Access Blocked** for:

- player VPS direct IP
- WARP SOCKS (including after IP rotate)
- headless Chrome
- old Squid `5.231.248.14:3128`

`generate.php` and playlist fetches both 403. Remapping the path onto other
`.site` CDN hosts 404s. Only `availableSources: ["justhd"]`.

So VAPlayer cannot return playable streams for this title until upstream
assigns a different CDN host (it last succeeded ~2026-12-04).

## What does work (play-tested)

| Provider | Meta streams | Upstream play |
|----------|--------------|---------------|
| NovaHD   | 1            | HTTP 200 HLS  |
| Cine4K   | 1            | HTTP 200 HLS  |
| 7Movies  | 8 when WARP up | Orion MP4 200 via WARP |

## Unlock change

`vaplayer-unlock.py` now surfaces `cdn-host-blocked: <host>` (no useless
429-style retries). Rotator catalog-drops those jobs.
