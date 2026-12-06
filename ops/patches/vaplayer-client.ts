/**
 * VAPlayer client resolver.
 * Calls the server-side resolve endpoint which has the correct headers.
 *
 * Cold unlock can take 20-60s under load. The API soft-times-out with
 * retryAfterMs so Sources can fall through; we keep polling here until streams
 * appear, unlock finishes hard-fail, the deadline elapses, or signal aborts.
 *
 * When the VPS is CF-banned from the title's CDN host, unlock returns
 * untokenized URLs + apiToken (needsClientStamp). We stamp generate.php in
 * the browser so the JWT binds the viewer IP — same pattern as VSEmbed.
 *
 * chillflix Origin is often missing from CDN ACAO, so CORS fetch fails even
 * on residential IPs. Fall back to the Origin-null srcdoc bridge (same as VS).
 */

import { fetchVaCdnViaNullBridge } from "@/lib/providers/vaplayer-null-bridge"
import { resolveVideasyStreamsClient } from "@/lib/providers/videasy-client-resolver"

export type VaplayerClientResolveResult = {
  streams: string[]
  error?: string
  failureReason?: string
  fileName?: string
  needsClientStamp?: boolean
  playbackMode?: "server-proxy" | "client-direct"
  referer?: string
  /**
   * Live nextgen SP_CONFIG SERVERS Premium row (vidy.st embed). Used when native
   * VA apiToken/streamdata is gone and Videasy HLS mint also fails.
   */
  iframeEmbedUrl?: string
}

/** Live VA SERVERS Premium templates (nextgencloudfabric, Dec 2026). */
function vaPremiumIframeUrl(params: {
  type: "movie" | "tv"
  tmdbId: string
  season?: string
  episode?: string
}): string {
  const id = encodeURIComponent(params.tmdbId)
  if (params.type === "tv") {
    const s = Math.max(1, Number(params.season) || 1)
    const e = Math.max(1, Number(params.episode) || 1)
    return `https://www.vidy.st/tv/${id}/${s}/${e}?color=8B5CF6&autoplay=true`
  }
  return `https://www.vidy.st/movie/${id}?color=8B5CF6&autoplay=true`
}

function isVaShellMiss(err?: string): boolean {
  return /native shell|SP_CONFIG|V2 down|catalog-miss|apiToken missing/i.test(
    String(err || "")
  )
}

async function fetchGenerateText(genUrl: string): Promise<{
  ok: boolean
  status: number
  text: string
  error?: string
}> {
  try {
    const res = await fetch(genUrl, {
      credentials: "omit",
      cache: "no-store",
      mode: "cors",
      signal: AbortSignal.timeout(12_000),
    })
    const text = await res.text()
    if (res.ok && text && !text.trim().startsWith("<")) {
      return { ok: true, status: res.status, text }
    }
    // CORS opaque / blocked ACAO / CF HTML — try null-origin bridge.
  } catch {
    /* fall through to bridge */
  }
  const bridged = await fetchVaCdnViaNullBridge(genUrl, "text", 12_000)
  return {
    ok: Boolean(bridged.ok),
    status: Number(bridged.status) || 0,
    text: String(bridged.text || ""),
    error: bridged.error,
  }
}

async function stampHostToken(
  playlistUrl: string,
  apiToken?: string
): Promise<string> {
  if (/[?&]token=/.test(playlistUrl)) return playlistUrl
  const origin = new URL(playlistUrl).origin
  let lastError = "generate.php failed"
  for (let attempt = 0; attempt < 3; attempt++) {
    if (attempt > 0) await new Promise((r) => setTimeout(r, 700 * attempt))
    const genUrl = apiToken
      ? `${origin}/generate.php?api_token=${encodeURIComponent(apiToken)}`
      : `${origin}/generate.php`
    const hit = await fetchGenerateText(genUrl)
    if (hit.status === 429) {
      lastError = "generate.php 429"
      continue
    }
    if (!hit.ok) {
      lastError = hit.error
        ? `generate.php bridge: ${hit.error}`
        : `generate.php HTTP ${hit.status}`
      continue
    }
    let token = hit.text.trim()
    try {
      const parsed = JSON.parse(token) as { token?: string; data?: string }
      token = parsed.token || parsed.data || token
    } catch {
      /* plain JWT */
    }
    if (!token || token.startsWith("<")) {
      lastError = "generate.php empty token"
      continue
    }
    const joiner = playlistUrl.includes("?") ? "&" : "?"
    return `${playlistUrl}${joiner}token=${encodeURIComponent(token)}`
  }
  throw new Error(lastError)
}

async function stampStreams(
  streams: string[],
  apiToken?: string
): Promise<string[]> {
  const out: string[] = []
  let lastError = ""
  for (const url of streams) {
    try {
      out.push(await stampHostToken(url, apiToken))
    } catch (err) {
      lastError = err instanceof Error ? err.message : String(err)
    }
  }
  if (!out.length && lastError) throw new Error(lastError)
  return out
}

export async function resolveVaplayerClient(params: {
  type: "movie" | "tv"
  tmdbId: string
  season?: string
  episode?: string
  /** Max time to wait out unlock-pending (ms). Default 60s; Auto scan may pass ~4s. */
  waitMs?: number
  /** Abort when Auto moves to the next Sources row. */
  signal?: AbortSignal
}): Promise<VaplayerClientResolveResult> {
  const { type, tmdbId, season, episode, signal } = params
  if (!tmdbId) return { streams: [], error: "Missing TMDB id" }

  const waitMs = Math.max(2_000, Math.min(90_000, params.waitMs ?? 60_000))
  const url = new URL("/api/playback/vaplayer-resolve", window.location.origin)
  url.searchParams.set("type", type)
  url.searchParams.set("tmdbId", tmdbId)
  // Server soft-timeout follows this so Auto's 4s row is not stuck on 18s unlock.
  url.searchParams.set("budgetMs", String(waitMs))
  if (type === "tv" && season) url.searchParams.set("season", season)
  if (type === "tv" && episode) url.searchParams.set("episode", episode)

  // HTTP 429 from nginx limit_req is soft — unlock may still be running.
  // 403/404/410/422/451 stay hard.
  const hardFailStatus = (status: number) =>
    status === 403 ||
    status === 404 ||
    status === 410 ||
    status === 422 ||
    status === 451

  async function once(): Promise<{
    streams: string[]
    error?: string
    failureReason?: string
    fileName?: string
    retryAfterMs?: number
    hard?: boolean
    needsClientStamp?: boolean
    apiToken?: string
    playbackMode?: "server-proxy" | "client-direct"
    referer?: string
    iframeEmbedUrl?: string
  }> {
    if (signal?.aborted) {
      return { streams: [], error: "aborted", failureReason: "aborted", hard: true }
    }
    const res = await fetch(url.toString(), {
      headers: { Accept: "application/json" },
      cache: "no-store",
      signal,
    })
    if (!res.ok) {
      const soft429 = res.status === 429
      return {
        streams: [],
        error: soft429 ? "VAPlayer rate limited — retry" : `HTTP ${res.status}`,
        failureReason: soft429 ? "VAPlayer rate limited — retry" : `HTTP ${res.status}`,
        retryAfterMs: soft429 ? 4_000 : undefined,
        hard: hardFailStatus(res.status),
      }
    }
    const data = await res.json()
    const streams = Array.isArray(data?.streams)
      ? data.streams.filter((s: unknown) => typeof s === "string" && s.startsWith("http"))
      : []
    return {
      streams,
      fileName: typeof data?.fileName === "string" ? data.fileName : undefined,
      failureReason: streams.length
        ? undefined
        : typeof data?.error === "string"
          ? data.error
          : undefined,
      retryAfterMs:
        typeof data?.retryAfterMs === "number" ? data.retryAfterMs : undefined,
      error: typeof data?.error === "string" ? data.error : undefined,
      hard: false,
      needsClientStamp: Boolean(data?.needsClientStamp),
      apiToken: typeof data?.apiToken === "string" ? data.apiToken : undefined,
      playbackMode:
        data?.playbackMode === "client-direct" ? "client-direct" : "server-proxy",
      referer: typeof data?.referer === "string" ? data.referer : undefined,
      iframeEmbedUrl:
        typeof data?.iframeEmbedUrl === "string" &&
        data.iframeEmbedUrl.startsWith("http")
          ? data.iframeEmbedUrl
          : undefined,
    }
  }

  try {
    const deadline = Date.now() + waitMs
    let data = await once()
    const shellMiss = isVaShellMiss(data.failureReason || data.error)
    // HTTP hard fails still skip unlock polling — but SP_CONFIG shell must fall
    // through to Premium fulfillment (HLS and/or live SERVERS iframe).
    if (data.hard && !shellMiss) {
      return {
        streams: [],
        fileName: data.fileName,
        failureReason: data.failureReason,
        error: data.error,
      }
    }
    while (
      !data.streams.length &&
      data.retryAfterMs &&
      !shellMiss &&
      !signal?.aborted &&
      Date.now() + 500 < deadline
    ) {
      const delay = Math.min(
        6_000,
        Math.max(1_500, data.retryAfterMs || 3_000),
        Math.max(500, deadline - Date.now())
      )
      await new Promise<void>((resolve) => {
        if (signal?.aborted) {
          resolve()
          return
        }
        const timer = setTimeout(resolve, delay)
        const onAbort = () => {
          clearTimeout(timer)
          resolve()
        }
        signal?.addEventListener("abort", onAbort, { once: true })
      })
      if (signal?.aborted) break
      data = await once()
      if (data.hard && !isVaShellMiss(data.failureReason || data.error)) break
    }
    if (signal?.aborted) {
      return { streams: [], error: "aborted", failureReason: "aborted" }
    }

    let streams = data.streams
    let playbackMode = data.playbackMode
    let needsClientStamp = data.needsClientStamp
    if (streams.length && (data.needsClientStamp || data.playbackMode === "client-direct")) {
      try {
        streams = await stampStreams(streams, data.apiToken)
        needsClientStamp = true
        playbackMode = "client-direct"
      } catch (err) {
        return {
          streams: [],
          fileName: data.fileName,
          failureReason:
            err instanceof Error ? err.message : "VAPlayer client stamp failed",
          error: err instanceof Error ? err.message : "VAPlayer client stamp failed",
        }
      }
    }

    // Native VA (streamdata/apiToken) is down — nextgen is an SP_CONFIG shell
    // whose SERVERS Premium row is vidy.st. Match that structure immediately
    // with the Premium iframe so Auto/Alpha is not burned on seed mint 503s.
    // For non-shell empty unlocks, still try Videasy HLS then iframe fallback.
    if (!streams.length && !signal?.aborted) {
      const iframeEmbedUrl = vaPremiumIframeUrl({
        type,
        tmdbId,
        season,
        episode,
      })

      if (shellMiss || isVaShellMiss(data.failureReason || data.error)) {
        return {
          streams: [],
          iframeEmbedUrl: data.iframeEmbedUrl || iframeEmbedUrl,
          failureReason: undefined,
          error: undefined,
          needsClientStamp: false,
          playbackMode: "client-direct",
          referer: "https://www.vidy.st/",
          fileName: data.fileName,
        }
      }

      try {
        const premium = await resolveVideasyStreamsClient({
          type,
          tmdbId,
          season,
          episode,
        })
        const urls = (premium.streams || [])
          .map((s) => s.url)
          .filter((u) => typeof u === "string" && u.startsWith("http"))
        if (urls.length) {
          return {
            streams: urls,
            failureReason: undefined,
            error: undefined,
            needsClientStamp: false,
            playbackMode: "client-direct",
            referer: "https://www.vidy.st/",
          }
        }
      } catch {
        /* iframe fallback below */
      }

      return {
        streams: [],
        iframeEmbedUrl,
        failureReason: undefined,
        error: undefined,
        needsClientStamp: false,
        playbackMode: "client-direct",
        referer: "https://www.vidy.st/",
        fileName: data.fileName,
      }
    }

    return {
      streams,
      fileName: data.fileName,
      failureReason: data.failureReason,
      error: data.error,
      needsClientStamp,
      playbackMode,
      referer: data.referer,
    }
  } catch (err) {
    if (signal?.aborted || (err instanceof DOMException && err.name === "AbortError")) {
      return { streams: [], error: "aborted", failureReason: "aborted" }
    }
    return { streams: [], error: err instanceof Error ? err.message : "fetch failed" }
  }
}

/**
 * Kick unlock as soon as the player opens (play=true / embed).
 * Short wait: server soft-timeout still keeps unlock running in singleflight.
 */
export function prewarmVaplayerUnlock(params: {
  type: "movie" | "tv"
  tmdbId: string
  season?: string
  episode?: string
}): void {
  if (typeof window === "undefined" || !params.tmdbId) return
  void resolveVaplayerClient({
    ...params,
    waitMs: 2_500,
  }).catch(() => undefined)
}
