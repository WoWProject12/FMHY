# Sources empty (Brand New Day) — WARP SOCKS down

## Symptom
On `969681` (Spider-Man: Brand New Day) and other titles, multiple Sources
looked empty at once (7Movies / NovaHD / anything WARP-backed).

## Cause
`warp-svc` was **Disconnected** (`Reason: Settings Changed`). Local SOCKS
`127.0.0.1:40000` was gone → NovaHD `ECONNREFUSED 127.0.0.1:40000`, 7Movies
boot warm failed, etc.

VAPlayer for this title can still fail separately (CDN host
`onlinecoachingacademy.site` CF-blocked) even when WARP is healthy.

## Fix
```bash
warp-cli mode proxy
warp-cli proxy-port 40000
warp-cli connect
# or: systemctl restart warp-svc && warp-cli connect
```

Cron watchdog on player VPS:
`/var/www/chillflix.pw/scripts/ensure-warp-socks.sh` (every minute).

## Verified after restore (969681)
- 7Movies: 8 streams
- NovaHD: 1 stream
- Cine4K: 1 stream
