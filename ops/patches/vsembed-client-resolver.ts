/**
 * VSEmbed / Vidsrc.sh — resolve in the viewer's browser (residential IP),
 * play native HLS in Chillflix (VAPlayer pattern).
 *
 * Live route:
 *   1) GET https://vidsrc.sh/vs_src.php?type=movie&id={tmdb} → { src }
 *   2) landing HTML with window.CFG.playerUrl (stellarconductornexus.com)
 *   3) player HTML with apiToken + api → data.vidsrc.sh/...&stream_urls
 *   4) wasm decrypt + CDN generate.php token stamp (IP-bound — must be viewer)
 *
 * VPS IPs get nginx 403 on vs_src.php. We scrape from the watcher:
 *   - direct fetch + null-origin bridge (CORS)
 *   - hidden vidsrc.sh embed postMessage leak (same idea as VAPlayer)
 * No official-embed iframe fallback — streams only, like VAPlayer.
 */

const EMBED_HOST = "https://vidsrc.sh"
const PLAYER_ORIGIN_FALLBACK = "https://stellarconductornexus.com"

export type VsembedClientMedia = {
  type: "movie" | "tv"
  tmdbId: string
  season?: string
  episode?: string
}

export type VsembedClientStream = {
  url: string
  quality: string
  fileName?: string
}

export type VsembedClientResolveResult = {
  streams: VsembedClientStream[]
  referer: string
  origin: string
  headers: Record<string, string>
  failureReason?: string
}

export function buildVsembedStreamHeaders(origin = PLAYER_ORIGIN_FALLBACK): Record<string, string> {
  return {
    Referer: `${origin}/`,
    Origin: origin,
    Accept: "*/*",
    "Accept-Language": "en-US,en;q=0.9",
  }
}

/** @deprecated use buildVsembedStreamHeaders */
export const VSEMBED_STREAM_HEADERS = buildVsembedStreamHeaders()

type StreamUrlsPayload = {
  data?: {
    stream_urls?: string | string[]
    file_name?: string
  }
  vs?: {
    w?: number
    wasm_url?: string
    wasm?: string
  }
  status_code?: string | number
  error?: string
}

function buildVsSrcUrl(media: VsembedClientMedia): string | null {
  const tmdbId = String(media.tmdbId || "").trim()
  if (!/^\d+$/.test(tmdbId)) return null
  if (media.type === "tv") {
    const season = Math.max(1, Number(media.season) || 1)
    const episode = Math.max(1, Number(media.episode) || 1)
    return `${EMBED_HOST}/vs_src.php?type=tv&id=${tmdbId}&season=${season}&episode=${episode}`
  }
  return `${EMBED_HOST}/vs_src.php?type=movie&id=${tmdbId}`
}

export function buildVsembedEmbedUrl(media: VsembedClientMedia): string | null {
  const tmdbId = String(media.tmdbId || "").trim()
  if (!/^\d+$/.test(tmdbId)) return null
  if (media.type === "tv") {
    const season = Math.max(1, Number(media.season) || 1)
    const episode = Math.max(1, Number(media.episode) || 1)
    return `${EMBED_HOST}/embed/tv/${tmdbId}/${season}/${episode}`
  }
  return `${EMBED_HOST}/embed/movie/${tmdbId}`
}

function embedReferer(media: VsembedClientMedia): string {
  return buildVsembedEmbedUrl(media) || `${EMBED_HOST}/`
}

async function fetchText(
  url: string,
  headers: Record<string, string>,
  timeoutMs = 20_000
): Promise<{ ok: boolean; status: number; text: string }> {
  try {
    const response = await fetch(url, {
      headers,
      credentials: "omit",
      cache: "no-store",
      mode: "cors",
      signal: AbortSignal.timeout(timeoutMs),
    })
    return { ok: response.ok, status: response.status, text: await response.text() }
  } catch (error) {
    return {
      ok: false,
      status: 0,
      text: error instanceof Error ? error.message : "fetch failed",
    }
  }
}

/** Origin-null srcdoc bridge — some endpoints allow ACAO null when chillflix is blocked. */
async function fetchTextViaNullBridge(
  url: string,
  headers: Record<string, string>
): Promise<{ ok: boolean; status: number; text: string }> {
  if (typeof document === "undefined") {
    return { ok: false, status: 0, text: "no document" }
  }
  const requestId = `vsembed-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
  return new Promise((resolve) => {
    const iframe = document.createElement("iframe")
    iframe.setAttribute("sandbox", "allow-scripts")
    iframe.style.cssText =
      "position:fixed;left:-99999px;top:0;width:1px;height:1px;opacity:0;pointer-events:none;border:0"
    let settled = false
    const finish = (result: { ok: boolean; status: number; text: string }) => {
      if (settled) return
      settled = true
      window.removeEventListener("message", onMessage)
      try {
        iframe.remove()
      } catch {
        /* ignore */
      }
      resolve(result)
    }
    const timer = window.setTimeout(
      () => finish({ ok: false, status: 0, text: "bridge timeout" }),
      18_000
    )
    const onMessage = (event: MessageEvent) => {
      const data = event.data as {
        source?: string
        requestId?: string
        ok?: boolean
        status?: number
        text?: string
        error?: string
      }
      if (!data || data.source !== "vsembed-null-bridge" || data.requestId !== requestId) return
      window.clearTimeout(timer)
      finish({
        ok: Boolean(data.ok),
        status: Number(data.status) || 0,
        text: String(data.text || data.error || ""),
      })
    }
    window.addEventListener("message", onMessage)
    iframe.srcdoc = `<!doctype html><script>
(async function(){
  var requestId = ${JSON.stringify(requestId)};
  var url = ${JSON.stringify(url)};
  var headers = ${JSON.stringify(headers)};
  try {
    var res = await fetch(url, { headers: headers, credentials: "omit", cache: "no-store" });
    var text = await res.text();
    parent.postMessage({ source: "vsembed-null-bridge", requestId: requestId, ok: res.ok, status: res.status, text: text }, "*");
  } catch (e) {
    parent.postMessage({ source: "vsembed-null-bridge", requestId: requestId, ok: false, error: String(e && e.message || e) }, "*");
  }
})();
<\/script>`
    document.documentElement.appendChild(iframe)
  })
}

async function fetchTextSmart(
  url: string,
  headers: Record<string, string>
): Promise<{ ok: boolean; status: number; text: string }> {
  let hit = await fetchText(url, headers)
  if (!hit.ok || /failed to fetch|cors|networkerror/i.test(hit.text)) {
    const bridged = await fetchTextViaNullBridge(url, headers)
    if (bridged.ok || bridged.status > 0) hit = bridged
  }
  return hit
}

function collectHttpUrls(value: unknown, out = new Set<string>()): Set<string> {
  if (typeof value === "string") {
    const matches = value.match(/https?:\/\/[^\s"'<>\\]+/g)
    if (matches) {
      for (const raw of matches) {
        const cleaned = raw.replace(/[),.;]+$/g, "")
        if (/^https?:\/\//i.test(cleaned)) out.add(cleaned)
      }
    }
    return out
  }
  if (Array.isArray(value)) {
    for (const item of value) collectHttpUrls(item, out)
    return out
  }
  if (value && typeof value === "object") {
    for (const item of Object.values(value as Record<string, unknown>)) {
      collectHttpUrls(item, out)
    }
  }
  return out
}

function looksLikeStreamUrl(url: string): boolean {
  return (
    /\.m3u8(\?|$)/i.test(url) ||
    /\/generate\.php/i.test(url) ||
    /\/playlist/i.test(url) ||
    /stream/i.test(url)
  )
}

/**
 * Hidden vidsrc.sh embed — watcher IP + their origin. Captures stream URLs from
 * forwarded postMessage payloads if the embed/player leaks them (VAPlayer pattern).
 */
async function scrapeViaHiddenVidsrcEmbed(
  media: VsembedClientMedia
): Promise<{ streams: string[]; origin: string } | null> {
  if (typeof document === "undefined") return null
  const embedUrl = buildVsembedEmbedUrl(media)
  if (!embedUrl) return null

  return new Promise((resolve) => {
    const iframe = document.createElement("iframe")
    iframe.src = embedUrl
    iframe.setAttribute(
      "allow",
      "autoplay; fullscreen; encrypted-media; picture-in-picture"
    )
    iframe.referrerPolicy = "origin"
    iframe.style.cssText =
      "position:fixed;left:-99999px;top:0;width:2px;height:2px;opacity:0;pointer-events:none;border:0"
    const found = new Set<string>()
    const timer = window.setTimeout(() => finish(), 14_000)

    function finish() {
      window.clearTimeout(timer)
      window.removeEventListener("message", onMessage)
      try {
        iframe.remove()
      } catch {
        /* ignore */
      }
      const streams = [...found].filter(looksLikeStreamUrl)
      resolve(streams.length ? { streams, origin: PLAYER_ORIGIN_FALLBACK } : null)
    }

    function onMessage(event: MessageEvent) {
      if (event.source !== iframe.contentWindow) return
      for (const url of collectHttpUrls(event.data)) {
        if (looksLikeStreamUrl(url) && !/vidsrc\.sh\/embed\//i.test(url)) {
          found.add(url)
        }
      }
      if (found.size > 0) finish()
    }

    window.addEventListener("message", onMessage)
    document.body.appendChild(iframe)
  })
}

async function decryptStreamUrls(payload: StreamUrlsPayload): Promise<string[]> {
  const encrypted = payload.data?.stream_urls
  if (Array.isArray(encrypted)) return encrypted.filter(Boolean)
  if (typeof encrypted !== "string" || !encrypted) {
    throw new Error("vsembed stream_urls missing")
  }
  const wasmUrl = payload.vs?.wasm_url
  if (!wasmUrl) throw new Error("vsembed wasm decryptor missing")

  const wasmRes = await fetch(wasmUrl, {
    credentials: "omit",
    cache: "no-store",
    signal: AbortSignal.timeout(20_000),
  })
  if (!wasmRes.ok) throw new Error(`wasm HTTP ${wasmRes.status}`)
  const wasm = await wasmRes.arrayBuffer()
  const mod = await WebAssembly.compile(wasm)
  const inst = await WebAssembly.instantiate(mod, {})
  const exports = inst.exports as unknown as {
    alloc: (n: number) => number
    decrypt: (ptr: number, len: number) => number
    memory: { buffer: ArrayBuffer }
  }
  const bin = Uint8Array.from(atob(encrypted), (c) => c.charCodeAt(0))
  const ptr = exports.alloc(bin.length)
  new Uint8Array(exports.memory.buffer, ptr, bin.length).set(bin)
  const outLen = exports.decrypt(ptr, bin.length)
  const txt = new TextDecoder().decode(new Uint8Array(exports.memory.buffer, ptr + 12, outLen))
  return txt
    .split("\n")
    .map((line) => line.trim())
    .filter(Boolean)
}

async function stampHostToken(
  playlistUrl: string,
  referer: string,
  apiToken?: string
): Promise<string> {
  const origin = new URL(playlistUrl).origin
  let lastError = "generate.php failed"
  for (let attempt = 0; attempt < 3; attempt++) {
    if (attempt > 0) await new Promise((r) => setTimeout(r, 700 * attempt))
    const genUrl = apiToken
      ? `${origin}/generate.php?api_token=${encodeURIComponent(apiToken)}`
      : `${origin}/generate.php`
    // Browsers ignore custom Referer/Origin; keep this a CORS-simple GET.
    const hit = await fetchTextSmart(genUrl, {
      Accept: "application/json,text/plain,*/*",
    })
    if (hit.status === 429) {
      lastError = "generate.php 429"
      continue
    }
    if (!hit.ok) throw new Error(`generate.php HTTP ${hit.status || 0}`)
    let token = hit.text.trim()
    try {
      const parsed = JSON.parse(token) as { token?: string; data?: string }
      token = parsed.token || parsed.data || token
    } catch {
      /* plain */
    }
    if (!token) throw new Error("generate.php empty token")
    const joiner = playlistUrl.includes("?") ? "&" : "?"
    return `${playlistUrl}${joiner}token=${encodeURIComponent(token)}`
  }
  throw new Error(lastError)
}

function qualityFromFileName(fileName?: string): string {
  const name = String(fileName || "")
  if (/2160|4\s*k|uhd/i.test(name)) return "4K"
  if (/1080/i.test(name)) return "1080p"
  if (/720/i.test(name)) return "720p"
  if (/480|360/i.test(name)) return "480p"
  return "Auto"
}

async function scrapeViaVidsrcSh(
  media: VsembedClientMedia
): Promise<{ payload: StreamUrlsPayload; referer: string; origin: string }> {
  const vsUrl = buildVsSrcUrl(media)
  if (!vsUrl) throw new Error("Invalid TMDB id")
  const referer = embedReferer(media)

  const vsHit = await fetchTextSmart(vsUrl, {
    Accept: "application/json",
    Referer: referer,
  })
  if (!vsHit.ok) {
    throw new Error(`vs_src.php HTTP ${vsHit.status || 0}: ${vsHit.text.slice(0, 80)}`)
  }
  let vsJson: { src?: string }
  try {
    vsJson = JSON.parse(vsHit.text) as { src?: string }
  } catch {
    throw new Error("vs_src.php returned non-JSON")
  }
  if (!vsJson?.src) throw new Error("vs_src.php missing src")

  const embedOrigin = new URL(vsJson.src).origin
  const landHit = await fetchTextSmart(vsJson.src, {
    Accept: "text/html",
    Referer: `${EMBED_HOST}/`,
  })
  if (!landHit.ok) throw new Error(`landing HTTP ${landHit.status || 0}`)
  const cfgMatch = landHit.text.match(/window\.CFG\s*=\s*(\{.*?\});/)
  if (!cfgMatch) throw new Error("landing CFG missing")
  const cfg = JSON.parse(cfgMatch[1]!) as { playerUrl?: string }
  if (!cfg.playerUrl) throw new Error("playerUrl missing")

  const playerUrl = new URL(cfg.playerUrl, embedOrigin).href
  const playerHit = await fetchTextSmart(playerUrl, {
    Accept: "text/html",
    Referer: vsJson.src,
  })
  if (!playerHit.ok) throw new Error(`player HTTP ${playerHit.status || 0}`)
  const token = playerHit.text.match(/"apiToken":"([^"]+)"/)?.[1]
  const apiRaw = playerHit.text.match(/"api":"([^"]+)"/)?.[1]
  if (!token || !apiRaw) throw new Error("apiToken/api missing")
  const api = JSON.parse(`"${apiRaw}"`) as string
  const streamUrl =
    api + (api.includes("?") ? "&" : "?") + "api_token=" + encodeURIComponent(token)

  const streamHit = await fetchTextSmart(streamUrl, {
    Accept: "application/json",
    Referer: playerUrl,
    Origin: embedOrigin,
  })
  let payload: StreamUrlsPayload
  try {
    payload = JSON.parse(streamHit.text) as StreamUrlsPayload
  } catch {
    throw new Error("stream_urls non-JSON")
  }
  if (!streamHit.ok || String(payload.status_code) === "403") {
    throw new Error(`stream_urls failed: ${payload.error || streamHit.status}`)
  }
  return { payload, referer: `${embedOrigin}/`, origin: embedOrigin }
}

async function finalizePayload(scraped: {
  payload: StreamUrlsPayload
  referer: string
  origin: string
}): Promise<VsembedClientResolveResult> {
  const headers = buildVsembedStreamHeaders(scraped.origin)
  const urls = await decryptStreamUrls(scraped.payload)
  if (!urls.length) {
    return {
      streams: [],
      referer: scraped.referer,
      origin: scraped.origin,
      headers,
      failureReason: "vsembed returned no stream URLs",
    }
  }

  let lastError = ""
  for (const playlistUrl of urls) {
    try {
      const stamped = await stampHostToken(playlistUrl, scraped.referer)
      return {
        streams: [
          {
            url: stamped,
            quality: qualityFromFileName(scraped.payload.data?.file_name),
            fileName: scraped.payload.data?.file_name,
          },
        ],
        referer: scraped.referer,
        origin: scraped.origin,
        headers,
      }
    } catch (error) {
      lastError = error instanceof Error ? error.message : String(error)
      if (!/429|generate\.php/i.test(lastError)) break
    }
  }

  return {
    streams: [],
    referer: scraped.referer,
    origin: scraped.origin,
    headers,
    failureReason: lastError || "vsembed token stamp failed",
  }
}


async function resolveFromUnlockApi(
  media: VsembedClientMedia
): Promise<VsembedClientResolveResult> {
  if (typeof window === "undefined") {
    throw new Error("unlock api requires browser")
  }
  const buildUnlockUrl = (path: string) => {
    const url = new URL(path, window.location.origin)
    url.searchParams.set("type", media.type === "tv" ? "tv" : "movie")
    url.searchParams.set("tmdbId", String(media.tmdbId).trim())
    if (media.type === "tv") {
      url.searchParams.set("season", String(Math.max(1, Number(media.season) || 1)))
      url.searchParams.set("episode", String(Math.max(1, Number(media.episode) || 1)))
    }
    return url
  }
  const paths = ["/api/vsembed/unlock", "/player-static/api/vsembed/unlock"]
  let data: {
    ok?: boolean
    error?: string
    apiToken?: string
    referer?: string
    origin?: string
    fileName?: string
    headers?: Record<string, string>
    streams?: Array<{ url?: string; quality?: string; fileName?: string } | string>
  } | null = null
  let lastErr = "unlock failed"
  for (let attempt = 0; attempt < 3; attempt++) {
    for (const path of paths) {
      try {
        const res = await fetch(buildUnlockUrl(path).toString(), {
          headers: { Accept: "application/json" },
          cache: "no-store",
          credentials: "omit",
          signal: AbortSignal.timeout(45_000),
        })
        const parsed = (await res.json().catch(() => null)) as typeof data
        if (res.ok && parsed?.ok) {
          data = parsed
          break
        }
        lastErr = parsed?.error || `unlock HTTP ${res.status}`
        // Queue/busy: brief backoff then retry before falling to scrape.
        if (/busy|inflight|429|cooldown|negative cache/i.test(lastErr)) {
          await new Promise((r) => setTimeout(r, 800 + attempt * 700))
        }
      } catch (error) {
        lastErr = error instanceof Error ? error.message : String(error)
      }
    }
    if (data?.ok) break
  }
  if (!data?.ok) {
    throw new Error(lastErr)
  }
  const origin = data.origin || PLAYER_ORIGIN_FALLBACK
  const referer = data.referer || `${origin}/`
  const headers = data.headers || buildVsembedStreamHeaders(origin)
  const apiToken = data.apiToken || ""
  const rawStreams = Array.isArray(data.streams) ? data.streams : []
  let lastError = ""
  for (const item of rawStreams) {
    const playlistUrl = typeof item === "string" ? item : item?.url
    if (!playlistUrl || !/^https?:\/\//i.test(playlistUrl)) continue
    try {
      const stamped = await stampHostToken(playlistUrl, referer, apiToken || undefined)
      const quality =
        (typeof item === "object" && item?.quality) ||
        qualityFromFileName(data.fileName)
      return {
        streams: [
          {
            url: stamped,
            quality,
            fileName: data.fileName || (typeof item === "object" ? item?.fileName : undefined),
          },
        ],
        referer,
        origin,
        headers,
      }
    } catch (error) {
      lastError = error instanceof Error ? error.message : String(error)
      if (!/429|generate\.php/i.test(lastError)) {
        /* try next mirror */
      }
    }
  }
  throw new Error(lastError || "unlock returned no stampable streams")
}

async function resolveFromChain(media: VsembedClientMedia): Promise<VsembedClientResolveResult> {
  const scraped = await scrapeViaVidsrcSh(media)
  return finalizePayload(scraped)
}

async function resolveFromHiddenEmbed(
  media: VsembedClientMedia
): Promise<VsembedClientResolveResult> {
  const leaked = await scrapeViaHiddenVidsrcEmbed(media)
  if (!leaked?.streams?.length) {
    throw new Error("hidden embed leaked no streams")
  }
  const origin = leaked.origin
  let lastError = ""
  for (const playlistUrl of leaked.streams) {
    try {
      const stamped = /[?&]token=/.test(playlistUrl)
        ? playlistUrl
        : await stampHostToken(playlistUrl, `${origin}/`)
      return {
        streams: [{ url: stamped, quality: "Auto" }],
        referer: `${origin}/`,
        origin,
        headers: buildVsembedStreamHeaders(origin),
      }
    } catch (error) {
      lastError = error instanceof Error ? error.message : String(error)
    }
  }
  throw new Error(lastError || "hidden embed stamp failed")
}

export async function resolveVsembedStreamsClient(
  media: VsembedClientMedia
): Promise<VsembedClientResolveResult> {
  const empty = {
    streams: [] as VsembedClientStream[],
    referer: `${PLAYER_ORIGIN_FALLBACK}/`,
    origin: PLAYER_ORIGIN_FALLBACK,
    headers: buildVsembedStreamHeaders(),
  }

  const tmdbId = String(media.tmdbId || "").trim()
  if (!/^\d+$/.test(tmdbId)) {
    return { ...empty, failureReason: "Invalid TMDB id for VSEmbed" }
  }

  // Prefer server unlock (XFF viewer-IP apiToken) then stamp generate.php in-browser.
  try {
    const unlocked = await resolveFromUnlockApi(media)
    if (unlocked.streams.length) return unlocked
  } catch (error) {
    if (typeof console !== "undefined") {
      console.warn(
        "[vsembed-client] unlock api failed",
        error instanceof Error ? error.message : error
      )
    }
  }

  // Race: chain scrape + hidden embed, first streams win.
  let parsed: VsembedClientResolveResult | null = null
  try {
    parsed = await Promise.any(
      [resolveFromChain(media), resolveFromHiddenEmbed(media)].map((attempt) =>
        attempt.then((value) =>
          value.streams.length ? value : Promise.reject(new Error(value.failureReason || "empty"))
        )
      )
    )
  } catch {
    parsed = null
  }

  if (parsed?.streams?.length) return parsed

  // Collect race rejection reasons for console diagnosis (dev/verify).
  let detail = "This source returned no stream for this title."
  try {
    const results = await Promise.allSettled([
      resolveFromChain(media),
      resolveFromHiddenEmbed(media),
    ])
    const reasons = results.map((r, i) => {
      if (r.status === "fulfilled") {
        return `${i}: streams=${r.value.streams.length} ${r.value.failureReason || "ok"}`
      }
      return `${i}: ${r.reason instanceof Error ? r.reason.message : String(r.reason)}`
    })
    detail = `VSEmbed scrape failed: ${reasons.join(" | ")}`
    if (typeof console !== "undefined") {
      console.warn("[vsembed-client]", detail)
    }
  } catch (e) {
    detail = e instanceof Error ? e.message : String(e)
  }

  return {
    ...empty,
    failureReason: detail,
  }
}
