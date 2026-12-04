# 7Movies empty streams — Vidrift boot CF bypass (warm session)

## Symptom

`/api/7movies/client-meta` returned:

```json
{"streams":[],"failureReason":"boot HTTP 403","resolveMode":"vps-boot-helper"}
```

Assist (`:3027`) and boot (`:3887`) were online; WARP SOCKS healthy.

## Cause

Cloudflare started hard-blocking bare `GET embed.vidrift.net/api/boot/...` even through WARP + `curl_cffi` chrome131 (`Attention Required!`). HTML embeds still returned 200.

## Fix (live on player VPS)

`sevenmovies-boot.py` now:

1. Opens a curl_cffi **Session** over WARP
2. Warms `https://7movies.ac/` then `https://embed.vidrift.net/embed2/{movie|tv}/…`
3. Calls `/api/boot/…` with matching embed **Referer**, `x-embed-parent`, and Sec-Fetch headers

`resolveMode` becomes `vps-boot-helper:warp:warm`.

Patch copy: `ops/patches/sevenmovies-boot.py`  
Live path: `/var/www/cinepro/scripts/sevenmovies-boot.py`

## Verify

```bash
curl -sS 'https://www.chillflix.pw/api/7movies/client-meta?tmdbId=550&type=movie' | jq '.streams|length,.resolveMode'
# expect >0 and warp:warm
```
