import { getErrorMessage } from "@/lib/api-error"
import { playbackJsonResponse } from "@/lib/playback-response"
import { assertPlaybackRateLimit } from "@/lib/rate-limit"
import { assertSitePlaybackClient } from "@/lib/playback-guard"
import {
  copyrightUnavailableJson,
  isCopyrightRemoved,
} from "@/lib/copyright-takedowns"
import { createHash } from "node:crypto"
import { spawn } from "node:child_process"
import {
  existsSync,
  mkdirSync,
  readFileSync,
  statSync,
  utimesSync,
  writeFileSync,
} from "node:fs"
import { promises as fs } from "node:fs"
import path from "node:path"

export const runtime = "nodejs"
export const dynamic = "force-dynamic"

const UNLOCK_QUEUE_DIR = path.join(process.cwd(), "data", "vaplayer-unlock-queue")

/** Disk queue so unlock-busy titles are reminted by vaplayer-unlock-rotator. */
function enqueueUnlockJob(job: {
  type: string
  tmdbId: string
  season?: number
  episode?: number
  force?: boolean
  reason?: string
}) {
  try {
    const tmdbId = String(job.tmdbId || "").trim()
    if (!/^\d+$/.test(tmdbId)) return null
    const type = job.type === "tv" ? "tv" : "movie"
    const payload = {
      type,
      tmdbId,
      season: type === "tv" ? Math.max(1, Number(job.season) || 1) : undefined,
      episode: type === "tv" ? Math.max(1, Number(job.episode) || 1) : undefined,
      force: Boolean(job.force),
      reason: String(job.reason || "resolve").slice(0, 80),
      enqueuedAt: Date.now(),
    }
    const raw =
      type === "tv"
        ? `tv:${tmdbId}:${payload.season}:${payload.episode}`
        : `movie:${tmdbId}`
    const id = createHash("sha1").update(raw).digest("hex")
    mkdirSync(UNLOCK_QUEUE_DIR, { recursive: true })
    const file = path.join(UNLOCK_QUEUE_DIR, `${id}.json`)
    // Keep FIFO position if already queued (rewrites would send demand to the back).
    if (existsSync(file)) {
      if (payload.force) {
        try {
          const existing = JSON.parse(readFileSync(file, "utf8")) as Record<string, unknown>
          if (!existing.force) {
            const st = statSync(file)
            writeFileSync(
              file,
              JSON.stringify({ ...existing, force: true, reason: payload.reason })
            )
            utimesSync(file, st.atime, st.mtime)
          }
        } catch {
          /* ignore */
        }
      }
      return id
    }
    writeFileSync(file, JSON.stringify(payload))
    return id
  } catch {
    return null
  }
}

const IFRAME_ORIGIN = "https://nextgencloudfabric.com"
const VAPLAYER_ORIGIN = "https://vaplayer.ru"
const UNLOCK_PY = path.join(process.cwd(), "scripts", "vaplayer-unlock.py")
const CACHE_DIR = path.join(process.cwd(), "data", "vaplayer-unlock-cache")
/** Once SP_CONFIG aggregator is seen, skip captcha unlock for all titles awhile. */
let vaShellDownUntil = 0
let vaShellDownReason = ""
/** Soft TTL for background refresh hints; we still serve while CDN JWT is alive. */
const CACHE_TTL_MS = Number(process.env.VAPLAYER_UNLOCK_CACHE_TTL || 14400) * 1000
/** How often to soft-probe a cached playlist (CF can ban hosts while JWT lives). */
const CACHE_REVALIDATE_MS = Number(process.env.VAPLAYER_CACHE_REVALIDATE_MS || 90 * 1000)

type UnlockResult = {
  ok?: boolean
  streams?: string[]
  fileName?: string | null
  title?: string | null
  referer?: string
  via?: string
  matchedAs?: string
  error?: string
  warning?: string
  apiToken?: string
  needsClientStamp?: boolean
  playbackMode?: "server-proxy" | "client-direct"
  viewerIp?: string
  _ts?: number
  _probedAt?: number
}

function cacheKey(
  type: "movie" | "tv",
  tmdbId: string,
  season?: number,
  episode?: number,
  viewerIp?: string
) {
  let raw =
    type === "tv"
      ? `tv:${tmdbId}:${season || ""}:${episode || ""}`
      : `movie:${tmdbId}::`
  if (viewerIp) raw += `:ip:${viewerIp}`
  return createHash("sha1").update(raw).digest("hex")
}

function streamNeedsCdnToken(url: string): boolean {
  try {
    const parsed = new URL(url)
    const host = parsed.hostname.toLowerCase()
    const pathQ = parsed.pathname + parsed.search
    if (/(?:^|\.)stellarconductornexus\.com$/i.test(host)) return true
    if (host.endsWith(".site") && /\/pl\//i.test(pathQ)) return true
    if (host.endsWith(".space") && /\/(pl|pla)\//i.test(pathQ)) return true
    if (
      /(?:^|\.)(strategicgrowthpartners|influencerstrategygroup|nicheauthorityengine|remoteconsultinggroup|boldvisionstrategy|onlinecoachingacademy|onlinecoursecreator|scalablecontentengine|modernconsultinglab)\.site$/i.test(
        host
      )
    ) {
      return true
    }
  } catch {
    return /[?&]token=/.test(url) || /\.site\/.*\/pl\//i.test(url) || /\.space\/.*\/pla?\//i.test(url)
  }
  return false
}

function streamsTokenAlive(
  streams: unknown,
  skewSec = 90,
  opts?: { needsClientStamp?: boolean }
): boolean {
  const now = Date.now() / 1000
  if (!Array.isArray(streams) || !streams.length) return false
  // Viewer will stamp generate.php — bare CDN URLs are intentionally alive.
  if (opts?.needsClientStamp) return true
  let sawToken = false
  let needsToken = false
  let minLeft: number | null = null
  for (const u of streams) {
    const url = String(u || "")
    if (streamNeedsCdnToken(url)) needsToken = true
    const m = url.match(/[?&]token=([^&]+)/)
    if (!m) continue
    sawToken = true
    try {
      const tok = decodeURIComponent(m[1])
      const parts = tok.split(".")
      if (parts.length < 2) return false
      const payload = JSON.parse(
        Buffer.from(parts[1].replace(/-/g, "+").replace(/_/g, "/"), "base64").toString("utf8")
      ) as { exp?: number }
      const exp = Number(payload.exp || 0)
      if (exp) {
        const left = exp - now
        if (minLeft == null || left < minLeft) minLeft = left
        if (left <= skewSec) return false
      }
    } catch {
      return false
    }
  }
  // Tokenized VA CDN hosts must carry a live JWT — bare URLs after generate.php
  // failure used to look "alive" forever and play black after a few hours.
  if (needsToken && !sawToken) return false
  return true
}

/** Seconds until the soonest CDN JWT expires; null if unknown/missing. */
function streamsTokenTtlSec(streams: unknown): number | null {
  const now = Date.now() / 1000
  if (!Array.isArray(streams) || !streams.length) return null
  let minLeft: number | null = null
  for (const u of streams) {
    const m = String(u || "").match(/[?&]token=([^&]+)/)
    if (!m) continue
    try {
      const tok = decodeURIComponent(m[1])
      const parts = tok.split(".")
      if (parts.length < 2) continue
      const payload = JSON.parse(
        Buffer.from(parts[1].replace(/-/g, "+").replace(/_/g, "/"), "base64").toString("utf8")
      ) as { exp?: number }
      const exp = Number(payload.exp || 0)
      if (!exp) continue
      const left = exp - now
      if (minLeft == null || left < minLeft) minLeft = left
    } catch {
      /* ignore */
    }
  }
  return minLeft
}

async function readUnlockCacheFile(key: string): Promise<UnlockResult | null> {
  try {
    const raw = await fs.readFile(path.join(CACHE_DIR, `${key}.json`), "utf8")
    return JSON.parse(raw) as UnlockResult
  } catch {
    return null
  }
}

/** Serve any cached unlock while CDN JWTs are still valid (cache-until-broken). */
async function readUnlockCacheAlive(key: string): Promise<UnlockResult | null> {
  const data = await readUnlockCacheFile(key)
  if (!data?.ok || !Array.isArray(data.streams) || !data.streams.length) return null
  if (
    !streamsTokenAlive(data.streams, 90, {
      needsClientStamp: Boolean(data.needsClientStamp),
    })
  ) {
    return null
  }
  // Missing _ts used to become age≈Date.now() (epoch 0) and drop every
  // needsClientStamp row as "expired", so Auto saw perpetual unlock-pending.
  const tsRaw = Number(data._ts || (data as { cachedAt?: number }).cachedAt || 0)
  const tsMs = tsRaw > 1e12 ? tsRaw : tsRaw * 1000
  const ageMs = tsMs > 0 ? Date.now() - tsMs : 0
  // Client-stamp rows carry a short-lived apiToken — don't reuse for hours.
  if (data.needsClientStamp && ageMs > 20 * 60 * 1000) return null
  const via = ageMs <= CACHE_TTL_MS ? "cache" : "cache-reuse"
  return { ...data, via }
}

async function playlistReachable(url: string): Promise<boolean> {
  try {
    const ctrl = new AbortController()
    const timer = setTimeout(() => ctrl.abort(), 2500)
    const res = await fetch(url, {
      headers: {
        "User-Agent":
          "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        Referer: `${IFRAME_ORIGIN}/`,
        Origin: IFRAME_ORIGIN,
        Accept: "*/*",
      },
      signal: ctrl.signal,
      cache: "no-store",
    })
    clearTimeout(timer)
    const body = (await res.text()).slice(0, 800)
    const head = body.toLowerCase()
    if (
      head.includes("website access blocked") ||
      head.includes("cf-error-details") ||
      head.includes("attention required") ||
      head.includes("you have been blocked")
    ) {
      return false
    }
    if (!res.ok) return false
    return /#EXTM3U/i.test(body.slice(0, 240))
  } catch {
    return false
  }
}

async function invalidateUnlockCache(key: string): Promise<void> {
  try {
    await fs.unlink(path.join(CACHE_DIR, `${key}.json`))
  } catch {
    /* ignore */
  }
}

/** JWT-alive cache that fails a soft CDN probe must not be served (black screen). */
async function readUnlockCachePlayable(key: string): Promise<UnlockResult | null> {
  const data = await readUnlockCacheAlive(key)
  if (!data) return null
  // Client-stamp rows are intentionally unfetchable from this VPS — skip probe.
  if (data.needsClientStamp || data.playbackMode === "client-direct") {
    return data
  }
  const streams = Array.isArray(data.streams) ? data.streams : []
  const url = String(streams[0] || "")
  if (!url.startsWith("http")) return data
  const probedAt = Number(data._probedAt || 0) * 1000
  const due = !probedAt || Date.now() - probedAt >= CACHE_REVALIDATE_MS
  if (!due) return data
  const ok = await playlistReachable(url)
  if (ok) {
    try {
      const raw = await readUnlockCacheFile(key)
      if (raw) {
        const next = { ...raw, _probedAt: Date.now() / 1000 }
        await fs.writeFile(path.join(CACHE_DIR, `${key}.json`), JSON.stringify(next))
      }
    } catch {
      /* ignore */
    }
    return data
  }
  await invalidateUnlockCache(key)
  return null
}

/** Cap concurrent unlock Pythons.
 *  Upstream captcha uses a global flock, so >2 workers mostly sleep on the
 *  mutex while still occupying slots — that starved titles like 969681.
 */
const UNLOCK_MAX_INFLIGHT = Math.max(
  1,
  Number(process.env.VAPLAYER_UNLOCK_MAX_INFLIGHT || 2)
)
/** How long a title may wait for a free unlock slot before deferring to the rotator. */
const UNLOCK_SLOT_WAIT_MS = Math.max(
  2_000,
  Number(process.env.VAPLAYER_UNLOCK_SLOT_WAIT_MS || 45_000)
)
const UNLOCK_WAITERS_MAX = Math.max(
  4,
  Number(process.env.VAPLAYER_UNLOCK_WAITERS_MAX || 64)
)
let unlockInflight = 0
const unlockWaiters: Array<() => void> = []
const unlockSingleflight = new Map<string, Promise<UnlockResult>>()
/** Keys that have acquired a slot and spawned Python (vs still queued). */
const unlockSpawned = new Set<string>()

class UnlockSlotTimeout extends Error {
  constructor() {
    super("VAPlayer unlock busy (slot wait timeout)")
    this.name = "UnlockSlotTimeout"
  }
}

async function acquireUnlockSlot(): Promise<() => void> {
  const release = () => {
    unlockInflight = Math.max(0, unlockInflight - 1)
    const next = unlockWaiters.shift()
    if (next) next()
  }
  if (unlockInflight < UNLOCK_MAX_INFLIGHT) {
    unlockInflight += 1
    return release
  }
  await new Promise<void>((resolve, reject) => {
    let settled = false
    const timer = setTimeout(() => {
      if (settled) return
      settled = true
      const idx = unlockWaiters.indexOf(wake)
      if (idx >= 0) unlockWaiters.splice(idx, 1)
      reject(new UnlockSlotTimeout())
    }, UNLOCK_SLOT_WAIT_MS)
    const wake = () => {
      if (settled) return
      settled = true
      clearTimeout(timer)
      unlockInflight += 1
      resolve()
    }
    // Allow a larger waiter backlog so load doesn't fail instantly; hard-cap at 2x.
    if (unlockWaiters.length >= UNLOCK_WAITERS_MAX) {
      unlockWaiters.shift() // oldest keeps its timer and becomes UnlockSlotTimeout
    }
    if (unlockWaiters.length >= UNLOCK_WAITERS_MAX * 2) {
      clearTimeout(timer)
      reject(new UnlockSlotTimeout())
      return
    }
    unlockWaiters.push(wake)
  })
  return release
}

function clientIpFromRequest(request: Request): string {
  const xff = request.headers.get("x-forwarded-for") || ""
  const first = xff.split(",")[0]?.trim() || ""
  if (first && /^[0-9a-fA-F:.]+$/.test(first) && first.length <= 64) return first
  const real = (request.headers.get("x-real-ip") || "").trim()
  if (real && /^[0-9a-fA-F:.]+$/.test(real) && real.length <= 64) return real
  return ""
}

/**
 * nextgencloudfabric replaced native VA CONFIG/apiToken with window.SP_CONFIG +
 * third-party SERVERS (Premium→vidy.st). Detect once and short-circuit unlock.
 */
async function probeVaNativeShell(
  type: "movie" | "tv",
  tmdbId: string,
  season: number,
  episode: number
): Promise<string | null> {
  if (Date.now() < vaShellDownUntil && vaShellDownReason) {
    return vaShellDownReason
  }
  try {
    const embedPath =
      type === "tv"
        ? `/embed/tv/${tmdbId}/${season}/${episode}`
        : `/embed/movie/${tmdbId}`
    const vsRes = await fetch(
      `${VAPLAYER_ORIGIN}/embed/va_src.php?path=${encodeURIComponent(embedPath)}`,
      {
        headers: {
          Accept: "application/json",
          Referer: `${VAPLAYER_ORIGIN}${embedPath}`,
          Origin: VAPLAYER_ORIGIN,
          "User-Agent":
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        },
        signal: AbortSignal.timeout(10_000),
        cache: "no-store",
      }
    )
    if (!vsRes.ok) return null
    const vsJson = (await vsRes.json()) as { src?: string }
    const src = String(vsJson?.src || "")
    if (!src.startsWith("http")) return null
    const landRes = await fetch(src, {
      headers: {
        Referer: `${VAPLAYER_ORIGIN}/`,
        "User-Agent":
          "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
      },
      signal: AbortSignal.timeout(10_000),
      cache: "no-store",
    })
    if (!landRes.ok) return null
    const html = await landRes.text()
    if (
      /window\.SP_CONFIG\s*=/i.test(html) ||
      /SP_CONFIG/i.test(html) ||
      (/currently down/i.test(html) && /vaplayer\.ru/i.test(html))
    ) {
      vaShellDownUntil = Date.now() + 30 * 60 * 1000
      vaShellDownReason = "VA native shell (V2 down — SP_CONFIG aggregator)"
      return vaShellDownReason
    }
  } catch {
    /* probe only — fall through to unlock */
  }
  return null
}

function runUnlock(params: {
  type: "movie" | "tv"
  tmdbId: string
  season?: number
  episode?: number
  force?: boolean
  viewerIp?: string
  /** Same key as unlockSingleflight / unlockSpawned. */
  spawnKey: string
}): Promise<UnlockResult> {
  const args = [UNLOCK_PY, "--type", params.type, "--tmdb", params.tmdbId]
  if (params.type === "tv") {
    args.push("--season", String(params.season || 1), "--episode", String(params.episode || 1))
  }
  if (params.force) args.push("--force")
  if (params.viewerIp) args.push("--viewer-ip", params.viewerIp)
  return new Promise((resolve) => {
    void (async () => {
      let release: (() => void) | null = null
      const flightKey = params.spawnKey
      try {
        release = await acquireUnlockSlot()
      } catch (err) {
        resolve({
          ok: false,
          error:
            err instanceof Error
              ? err.message
              : "VAPlayer unlock busy (slot wait timeout)",
          streams: [],
          via: "unlock-busy",
        })
        return
      }
      unlockSpawned.add(flightKey)
      const child = spawn("python3", args, {
        env: {
          ...process.env,
          ...(params.viewerIp ? { VAPLAYER_VIEWER_IP: params.viewerIp } : {}),
        },
        stdio: ["ignore", "pipe", "pipe"],
      })
      let stdout = ""
      let stderr = ""
      const timer = setTimeout(() => {
        child.kill("SIGKILL")
      }, 90_000)
      const finish = (result: UnlockResult) => {
        unlockSpawned.delete(flightKey)
        release?.()
        resolve(result)
      }
      child.stdout.on("data", (chunk) => {
        stdout += String(chunk)
        if (stdout.length > 4 * 1024 * 1024) child.kill("SIGKILL")
      })
      child.stderr.on("data", (chunk) => {
        stderr += String(chunk)
      })
      child.on("error", (err) => {
        clearTimeout(timer)
        finish({ ok: false, error: err.message, streams: [] })
      })
      child.on("close", () => {
        clearTimeout(timer)
        const raw = stdout.trim()
        if (!raw) {
          finish({
            ok: false,
            error: (stderr || "unlock produced no output").slice(0, 300),
            streams: [],
          })
          return
        }
        const line = raw.split("\n").filter(Boolean).at(-1) || raw
        try {
          finish(JSON.parse(line) as UnlockResult)
        } catch {
          finish({ ok: false, error: `unlock bad json: ${line.slice(0, 180)}`, streams: [] })
        }
      })
    })()
  })
}

function runUnlockSingleflight(
  key: string,
  params: {
    type: "movie" | "tv"
    tmdbId: string
    season?: number
    episode?: number
    force?: boolean
    viewerIp?: string
  }
): Promise<UnlockResult> {
  // Viewer-IP remints must not share singleflight with a different viewer.
  const ipPart = params.viewerIp ? `:ip:${params.viewerIp}` : ""
  const flightKey = `${params.force ? `${key}:force` : key}${ipPart}`
  const existing = unlockSingleflight.get(flightKey)
  if (existing) return existing
  const p = runUnlock({ ...params, spawnKey: flightKey }).finally(() => {
    unlockSingleflight.delete(flightKey)
    unlockSpawned.delete(flightKey)
  })
  unlockSingleflight.set(flightKey, p)
  return p
}

function okStreams(unlocked: UnlockResult | null | undefined): string[] {
  return Array.isArray(unlocked?.streams)
    ? unlocked!.streams.filter((u) => typeof u === "string" && u.startsWith("http"))
    : []
}

export async function GET(request: Request) {
  console.log("[VA-RESOLVE] hit", request.url)
  const rateLimited = assertPlaybackRateLimit(request, "sources")
  if (rateLimited) return rateLimited

  const denied = assertSitePlaybackClient(request)
  if (denied) return denied

  const { searchParams } = new URL(request.url)
  const typeRaw = String(searchParams.get("type") || "").toLowerCase()
  const type = typeRaw === "tv" || typeRaw === "show" ? "tv" : "movie"
  const tmdbId = String(
    searchParams.get("tmdbId") || searchParams.get("tmdb") || ""
  ).trim()
  const season = searchParams.get("season") ?? undefined
  const episode = searchParams.get("episode") ?? undefined
  const force = searchParams.get("refresh") === "1"

  if (!/^\d+$/.test(tmdbId)) {
    return playbackJsonResponse({ ok: false, error: "Missing tmdbId." }, { status: 400 })
  }

  if (isCopyrightRemoved(type, tmdbId)) {
    return playbackJsonResponse(copyrightUnavailableJson(), { status: 410 })
  }

  if (type === "tv" && (!season || !episode)) {
    return playbackJsonResponse(
      { ok: false, error: "Missing season or episode." },
      { status: 400 }
    )
  }

  const seasonN = Math.max(1, Number(season) || 1)
  const episodeN = Math.max(1, Number(episode) || 1)
  const viewerIp = clientIpFromRequest(request)

  try {
    const key = cacheKey(
      type,
      tmdbId,
      type === "tv" ? seasonN : undefined,
      type === "tv" ? episodeN : undefined
    )
    const viewerKey = viewerIp
      ? cacheKey(
          type,
          tmdbId,
          type === "tv" ? seasonN : undefined,
          type === "tv" ? episodeN : undefined,
          viewerIp
        )
      : null

    // 1) Serve cached streams while JWT still valid — soft-probe CDN every
    // CACHE_REVALIDATE_MS so CF host bans cannot stick behind a live JWT.
    // Client/playback errors can pass ?refresh=1 to force remint.
    if (!force) {
      // Prefer per-viewer client-stamp cache, then shared VPS-stamped masters.
      const cached =
        (viewerKey ? await readUnlockCachePlayable(viewerKey) : null) ||
        (await readUnlockCachePlayable(key))
      const cachedStreams = okStreams(cached)
      if (cached && cachedStreams.length) {
        const ttl = streamsTokenTtlSec(cachedStreams)
        // Remint before the ~4h CDN JWT dies — rotator was starved under load.
        if (ttl != null && ttl < 25 * 60) {
          enqueueUnlockJob({
            type,
            tmdbId,
            season: seasonN,
            episode: episodeN,
            force: true,
            reason: `expire-in-${Math.max(0, Math.floor(ttl))}s`,
          })
          void runUnlockSingleflight(key, {
            type,
            tmdbId,
            season: seasonN,
            episode: episodeN,
            force: true,
            viewerIp: viewerIp || undefined,
          }).catch(() => undefined)
        }
        const clientStamp = Boolean(cached.needsClientStamp)
        // needsClientStamp apiTokens must match the stamper. Shared/VPS rows
        // (no viewerIp) must NOT be handed to phones — generate.php then mints
        // a dead JWT and playback stays black.
        const stampViewerOk =
          !clientStamp ||
          (Boolean(viewerIp) &&
            Boolean(cached.viewerIp) &&
            cached.viewerIp === viewerIp)
        if (stampViewerOk) {
          return playbackJsonResponse({
            ok: true,
            streams: cachedStreams,
            fileName: cached.fileName || undefined,
            referer: cached.referer || `${IFRAME_ORIGIN}/`,
            via: cached.via || "cache",
            matchedAs: cached.matchedAs || `tmdb:${type}:${tmdbId}`,
            title: cached.title || undefined,
            playbackMode: clientStamp
              ? "client-direct"
              : cached.playbackMode || "server-proxy",
            needsClientStamp: clientStamp || undefined,
            apiToken: clientStamp ? cached.apiToken || undefined : undefined,
            tried: [`unlock:tmdb:${type}:${tmdbId}`],
          })
        }
      }
    }

    // 1b) Native V2 down → SP_CONFIG shell. Don't burn unlock slots on captcha.
    // Hand the live SERVERS Premium (vidy.st) iframe URL so the client can
    // fulfill Alpha without apiToken/streamdata.
    const shellErr = await probeVaNativeShell(type, tmdbId, seasonN, episodeN)
    if (shellErr) {
      const iframeEmbedUrl =
        type === "tv"
          ? `https://www.vidy.st/tv/${encodeURIComponent(tmdbId)}/${Math.max(1, seasonN || 1)}/${Math.max(1, episodeN || 1)}?color=8B5CF6&autoplay=true`
          : `https://www.vidy.st/movie/${encodeURIComponent(tmdbId)}?color=8B5CF6&autoplay=true`
      return playbackJsonResponse({
        ok: false,
        error: shellErr,
        retryAfterMs: 0,
        streams: [],
        iframeEmbedUrl,
        via: "va-premium-shell",
        referer: "https://www.vidy.st/",
        playbackMode: "client-direct",
        tried: [`unlock:tmdb:${type}:${tmdbId}`],
      })
    }

    // 2) Remint with soft timeout so Sources can fall through (~45s client budget).
    // Unlock keeps running in singleflight for the next viewer / retry.
    // Auto passes budgetMs≈4000 so Sources can leave VA after one row budget.
    // Manual taps omit it and keep the longer unlock soft-timeout.
    const budgetRaw = Number(
      searchParams.get("budgetMs") || searchParams.get("waitMs") || 0
    )
    // Cap HTTP wait hard — long budgetMs (e.g. 60s) was holding nginx max_conns
    // slots and cascading 503 "no live upstreams" across the player.
    // Keep HTTP soft-wait tiny — long waits saturated nginx max_conns and made
    // even warm-cache titles return the @vaplayer_resolve_busy fake pending.
    // Unlock keeps running in singleflight; client already polls retryAfterMs.
    const SOFT_MS = Math.max(
      500,
      Math.min(
        1_500,
        budgetRaw > 0
          ? budgetRaw
          : Number(process.env.VAPLAYER_RESOLVE_SOFT_MS || 1_500)
      )
    )
    const unlockPromise = runUnlockSingleflight(key, {
      type,
      tmdbId,
      season: seasonN,
      episode: episodeN,
      force,
      viewerIp: viewerIp || undefined,
    })
    const softTimer = new Promise<"soft-timeout">((resolve) => {
      setTimeout(() => resolve("soft-timeout"), SOFT_MS)
    })
    const raced = await Promise.race([
      unlockPromise.then((u) => ({ kind: "unlock" as const, u })),
      softTimer.then((k) => ({ kind: k, u: null as UnlockResult | null })),
    ])

    let unlocked: UnlockResult | null =
      raced.kind === "unlock" ? raced.u : null
    let streams = okStreams(unlocked)

    // Soft-timeout: prefer any still-alive cache rather than hanging the player.
    if (!streams.length) {
      const fallback = await readUnlockCacheAlive(key)
      const fbStreams = okStreams(fallback)
      if (fallback && fbStreams.length) {
        unlocked = {
          ...fallback,
          via: raced.kind === "soft-timeout" ? "cache-soft" : "cache-fallback",
        }
        streams = fbStreams
      }
    }

    if (streams.length) {
      const clientStamp = Boolean(unlocked?.needsClientStamp)
      return playbackJsonResponse({
        ok: true,
        streams,
        fileName: unlocked?.fileName || undefined,
        referer: unlocked?.referer || `${IFRAME_ORIGIN}/`,
        via: unlocked?.via || "unlock",
        matchedAs: unlocked?.matchedAs || `tmdb:${type}:${tmdbId}`,
        title: unlocked?.title || undefined,
        playbackMode: clientStamp
          ? "client-direct"
          : unlocked?.playbackMode || "server-proxy",
        needsClientStamp: clientStamp || undefined,
        apiToken: clientStamp ? unlocked?.apiToken || undefined : undefined,
        tried: [`unlock:tmdb:${type}:${tmdbId}`],
      })
    }

    // Still unlocking / queued — keep client polling. Also enqueue on disk so the
    // rotator remints even if this request's slot wait expires.
    if (raced.kind === "soft-timeout") {
      const flightKey = `${key}${force ? ":force" : ""}`
      if (!unlockSpawned.has(flightKey)) {
        enqueueUnlockJob({
          type,
          tmdbId,
          season: seasonN,
          episode: episodeN,
          force,
          reason: "soft-timeout-queued",
        })
      }
      return playbackJsonResponse({
        ok: false,
        error: unlockSpawned.has(flightKey)
          ? "VAPlayer unlock still running — retry"
          : "VAPlayer unlock queued — retry",
        retryAfterMs: 4000,
        streams: [],
        via: "unlock-pending",
        tried: [`unlock:tmdb:${type}:${tmdbId}`],
      })
    }

    // Slot/mutex saturation — hand off to rotator and keep client retrying.
    if (unlocked?.via === "unlock-busy" || /unlock busy/i.test(unlocked?.error || "")) {
      enqueueUnlockJob({
        type,
        tmdbId,
        season: seasonN,
        episode: episodeN,
        force,
        reason: "unlock-busy",
      })
      // Only serve still-alive CDN JWTs when busy. Dead/expired tokens here are
      // why VA "returned sources" after a few hours then played black.
      const stale = await readUnlockCacheAlive(key)
      const staleStreams = okStreams(stale)
      if (stale && staleStreams.length) {
        const clientStamp = Boolean(stale.needsClientStamp)
        return playbackJsonResponse({
          ok: true,
          streams: staleStreams,
          fileName: stale.fileName || undefined,
          referer: stale.referer || `${IFRAME_ORIGIN}/`,
          via: "cache-busy",
          matchedAs: stale.matchedAs || `tmdb:${type}:${tmdbId}`,
          title: stale.title || undefined,
          playbackMode: clientStamp
            ? "client-direct"
            : stale.playbackMode || "server-proxy",
          needsClientStamp: clientStamp || undefined,
          apiToken: clientStamp ? stale.apiToken || undefined : undefined,
          tried: [`unlock:tmdb:${type}:${tmdbId}`],
        })
      }
      return playbackJsonResponse({
        ok: false,
        error: unlocked?.error || "VAPlayer unlock busy — queued",
        retryAfterMs: 4000,
        streams: [],
        via: "unlock-pending",
        tried: [`unlock:tmdb:${type}:${tmdbId}`],
      })
    }

    // Rate-limit: do NOT force-remint (that worsens 429). Keep client polling.
    const unlockErr = String(unlocked?.error || "")
    if (/429|Too Many Requests|rate.?limit/i.test(unlockErr)) {
      enqueueUnlockJob({
        type,
        tmdbId,
        season: seasonN,
        episode: episodeN,
        force: false,
        reason: "429",
      })
      return playbackJsonResponse({
        ok: false,
        error: "VAPlayer rate limited — retry",
        retryAfterMs: 8_000,
        streams: [],
        via: "unlock-pending",
        tried: [`unlock:tmdb:${type}:${tmdbId}`],
      })
    }

    // Hard empty (unlock finished, no streams) — queue remint unless catalog miss.
    // iframe redirects (vidfast/etc.) mean VA no longer hosts this title —
    // treat as catalog miss so Auto stops polling and falls through.
    // SP_CONFIG aggregator = native V2 down (Premium→vidy.st shell). Not remintable.
    const catalogMiss =
      /404|catalog-miss|streamdata failed|no stream_urls|redirected to|no CONFIG|apiToken missing|native shell|SP_CONFIG|V2 down/i.test(
        unlockErr
      )
    enqueueUnlockJob({
      type,
      tmdbId,
      season: seasonN,
      episode: episodeN,
      force: !catalogMiss,
      reason: catalogMiss ? "catalog-miss" : "empty-result",
    })
    return playbackJsonResponse({
      ok: false,
      error: unlocked?.error || "no streams for this title/episode",
      retryAfterMs: catalogMiss ? 0 : 6000,
      streams: [],
      via: catalogMiss ? "catalog-miss" : "unlock-pending",
      tried: [`unlock:tmdb:${type}:${tmdbId}`],
    })
  } catch (error) {
    return playbackJsonResponse(
      {
        ok: false,
        error: getErrorMessage(error, "VAPlayer resolve failed"),
        streams: [],
      },
      { status: 500 }
    )
  }
}
