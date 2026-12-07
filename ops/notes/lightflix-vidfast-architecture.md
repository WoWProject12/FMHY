# Lightflix.app × VidFast — investigation (2026-12-07)

## What Lightflix actually does

**Not** a same-origin HTML rewrite / chrome-strip proxy like Chillflix `/play` (Viddrift).

### Two player paths

1. **Primary — native Lightflix HLS**
   - Own UI (`lf-buffer`, source picker, seek, etc.)
   - Boot via `POST /api/playback-init` (+ PoW when challenged)
   - Streams as same-origin `/playlist/...m3u8` (Hls.js `loadSource`)
   - This is the “fully their chrome” experience

2. **Fallback — direct VidFast iframe**
   - Trigger: `onMaxRetriesReached` / `shouldFallBackToIframe` after native sources fail
   - URL builder (`buildVidFastEmbedUrl`):

```js
// tv/${id}/${s}/${e}  or  movie/${id}
https://www.vidfast.pro/${path}?autoplay=true&autoNext=true&theme=4f46e5&server=alfa
```

   - `<iframe allow="autoplay; encrypted-media; fullscreen; picture-in-picture" allowFullScreen>`
   - **VidFast’s own controls stay visible** (themed indigo `4f46e5`, default server `alfa`)
   - Lightflix only wraps the page (title, lights dimmer, episode nav below) — no CSS injection into the iframe, no `/_media` proxy

### `/en/watch/embed/...`

Schema.org `embedUrl` for **embedding Lightflix itself** (sandbox detection: “Remove the sandbox attribute…”). Not a VidFast reverse-proxy.

## Implications for Chillflix

| Approach | Play reliability | Movy owns transport |
|----------|------------------|---------------------|
| Lightflix-style direct `vidfast.pro` iframe | High (CDN Referer = VidFast) | No — VidFast chrome visible; parent listens `PLAYER_EVENT` only |
| Chillflix `/fast` same-origin proxy | Needs CDN `/_media` + CF-safe fetch | Yes — hide partner chrome, drive `<video>` |

**Ship Lightflix-style direct embed for playback first**; keep `/fast` proxy as optional same-origin path.


## Chillflix default (post-401 feedback)

`/fast` same-origin proxy was masking chrome correctly when healthy, but VidFast `vm-key` through WARP SOCKS returned **401/429/555/556** under load — Lightflix never hits that path.

**Default now matches Lightflix reliability:**
- Browser → `https://www.vidfast.pro/...` directly (no Chillflix SOCKS hop)
- Movy parent skin via `videasyPlayerSurface` (`pointer-events-none` iframe + Movy controls)
- VidFast query hide hints: `title=false&poster=false&hideServer=true&…`
- Optional strip proxy: `NEXT_PUBLIC_VIDFAST_PROXY=1` → `/fast` (APA91 + `_media` fixes kept for that mode)

Cross-origin cannot CSS-inject into VidFast; the “own skin” is the **parent overlay**, same idea as Lightflix wrapping their page chrome around the iframe (their primary “full skin” path is still native HLS, not VidFast).
