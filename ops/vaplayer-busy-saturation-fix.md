# VAPlayer “still doesn’t return” — saturation + CDN ban

## What the user saw

`vaplayer-resolve` returning `ok:false` / `via:unlock-pending` / `VAPlayer unlock busy — queued` even for titles that already had a warm unlock cache.

## Causes (stacked)

1. **CDN host ban while JWT still valid**  
   `subscriptionbusinesshub.site` flipped to CF Website Access Blocked. Cache JWTs were still alive (~hours), so resolve kept serving dead URLs until remint. Force remint moved Brand New Day (969681) to `onlinecoursecreator.site` (playable).

2. **Nginx fake busy under load**  
   `@vaplayer_resolve_busy` returns the same JSON when upstream 502/503/504. Cold unlock soft-waits (up to 8s) filled `max_conns=40` on player-b, so even **warm-cache** titles never hit Next and looked “busy.”

3. **Unlock queue stampede**  
   Soft-timeout Auto walks queued 500+ jobs and starved captcha remints.

## Live fixes

- Reminted 969681 → `onlinecoursecreator.site` (master/variant/segment OK)
- Soft-wait cap in compiled resolve: **1.5s** (was 8s)
- `chillflix_vaplayer` `max_conns` **80** (was 40)
- Rotator CDN probe + purge of CF-banned caches; queue keep **80** / age **10m**
- Unlock already probes before cache write / invalidates on `cdn-host-blocked`

## Verify

```bash
curl -sS "https://chillflix.pw/api/playback/vaplayer-resolve?type=movie&tmdbId=969681" \
  -H "Origin: https://chillflix.pw" -H "Referer: https://chillflix.pw/embed/movie/969681"
# expect ok:true via:cache streams:2
```
