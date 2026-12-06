#!/usr/bin/env node
/**
 * VAPlayer unlock rotator.
 * 1) Drain disk queue (cold titles that hit unlock-busy).
 * 2) Remint cache entries whose CDN JWT expires within REFRESH_WITHIN_SEC.
 *
 * One unlock at a time — captcha flock is global. Keeps the site following
 * token rotation so resolves keep returning streams.
 */
import { spawn } from "node:child_process"
import { createRequire } from "node:module"
import fs from "node:fs"
import path from "node:path"
import { fileURLToPath } from "node:url"

const require = createRequire(import.meta.url)
const __dirname = path.dirname(fileURLToPath(import.meta.url))
const ROOT = process.env.VAPLAYER_ROOT || path.resolve(__dirname, "..")
const UNLOCK_PY =
  process.env.VAPLAYER_UNLOCK_PY || path.join(ROOT, "scripts", "vaplayer-unlock.py")
const CACHE_DIR =
  process.env.VAPLAYER_UNLOCK_CACHE ||
  path.join(ROOT, "data", "vaplayer-unlock-cache")
const QUEUE_MODULE =
  process.env.VAPLAYER_UNLOCK_QUEUE_MODULE ||
  path.join(ROOT, "scripts", "vaplayer-unlock-queue.cjs")

const {
  enqueueUnlockJob,
  listUnlockJobs,
  completeUnlockJob,
  pruneUnlockJobs,
} = require(QUEUE_MODULE)

const REFRESH_WITHIN_SEC = Math.max(
  300,
  Number(process.env.VAPLAYER_ROTATE_WITHIN_SEC || 25 * 60)
)
const SCAN_EVERY_MS = Math.max(
  30_000,
  Number(process.env.VAPLAYER_ROTATE_SCAN_MS || 120_000)
)
const IDLE_SLEEP_MS = Math.max(
  1_000,
  Number(process.env.VAPLAYER_ROTATE_IDLE_MS || 4_000)
)
const UNLOCK_TIMEOUT_MS = Math.max(
  60_000,
  Number(process.env.VAPLAYER_ROTATE_UNLOCK_MS || 120_000)
)
const MAX_REFRESH_PER_SCAN = Math.max(
  1,
  Number(process.env.VAPLAYER_ROTATE_MAX_REFRESH || 40)
)
const PROBE_EVERY_MS = Math.max(
  30_000,
  Number(process.env.VAPLAYER_ROTATE_PROBE_MS || 60_000)
)
const PROBE_BATCH = Math.max(
  3,
  Number(process.env.VAPLAYER_ROTATE_PROBE_BATCH || 12)
)
const IFRAME_ORIGIN = "https://nextgencloudfabric.com"

function log(...args) {
  console.log(new Date().toISOString(), "[va-rotator]", ...args)
}

function tokenExpLeft(streams) {
  const now = Date.now() / 1000
  let best = null
  for (const u of streams || []) {
    const m = String(u || "").match(/[?&]token=([^&]+)/)
    if (!m) continue
    try {
      const tok = decodeURIComponent(m[1])
      const parts = tok.split(".")
      if (parts.length < 2) continue
      const pad = "=".repeat((4 - (parts[1].length % 4)) % 4)
      const payload = JSON.parse(
        Buffer.from(parts[1].replace(/-/g, "+").replace(/_/g, "/") + pad, "base64").toString(
          "utf8"
        )
      )
      const exp = Number(payload.exp || 0)
      if (!exp) continue
      const left = exp - now
      if (best == null || left < best) best = left
    } catch {
      /* ignore */
    }
  }
  return best
}

function mediaFromCache(data) {
  const tmdbId = String(data?.tmdbId || "").trim()
  const mediaType = String(data?.mediaType || "").toLowerCase()
  if (/^\d+$/.test(tmdbId) && (mediaType === "movie" || mediaType === "tv")) {
    return {
      type: mediaType,
      tmdbId,
      season: mediaType === "tv" ? Math.max(1, Number(data.season) || 1) : undefined,
      episode: mediaType === "tv" ? Math.max(1, Number(data.episode) || 1) : undefined,
    }
  }
  const m = String(data?.matchedAs || "").match(/^tmdb:(movie|tv):(\d+)/i)
  if (!m) return null
  // Legacy cache rows: movies only (TV needs season/episode).
  if (m[1].toLowerCase() === "tv") return null
  return { type: "movie", tmdbId: m[2] }
}

function scanCacheForRefresh() {
  let files
  try {
    files = fs.readdirSync(CACHE_DIR).filter((n) => n.endsWith(".json"))
  } catch {
    return []
  }
  const due = []
  for (const name of files) {
    try {
      const data = JSON.parse(fs.readFileSync(path.join(CACHE_DIR, name), "utf8"))
      if (!data?.ok || !Array.isArray(data.streams) || !data.streams.length) continue
      const left = tokenExpLeft(data.streams)
      if (left == null) continue
      if (left > REFRESH_WITHIN_SEC) continue
      const meta = mediaFromCache(data)
      if (!meta) continue
      due.push({
        ...meta,
        force: true,
        reason: `expire-in-${Math.floor(left)}s`,
        left,
      })
    } catch {
      /* ignore */
    }
  }
  due.sort((a, b) => a.left - b.left)
  return due.slice(0, MAX_REFRESH_PER_SCAN)
}

async function masterReachable(url) {
  const ctrl = new AbortController()
  const timer = setTimeout(() => ctrl.abort(), 2500)
  try {
    const res = await fetch(String(url), {
      headers: {
        "User-Agent":
          "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        Referer: `${IFRAME_ORIGIN}/`,
        Origin: IFRAME_ORIGIN,
        Accept: "*/*",
      },
      signal: ctrl.signal,
      redirect: "follow",
    })
    const body = await res.text()
    clearTimeout(timer)
    const head = body.slice(0, 800).toLowerCase()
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
    clearTimeout(timer)
    return false
  }
}

/**
 * CF can IP-ban a VA CDN host while the JWT is still valid for hours.
 * Resolve trusts JWT and would keep returning black streams — purge + remint.
 */
async function purgeDeadCaches() {
  let files
  try {
    files = fs.readdirSync(CACHE_DIR).filter((n) => n.endsWith(".json"))
  } catch {
    return { checked: 0, purged: 0 }
  }
  // Prefer entries not probed recently; fall back to oldest _ts.
  const ranked = []
  for (const name of files) {
    try {
      const full = path.join(CACHE_DIR, name)
      const data = JSON.parse(fs.readFileSync(full, "utf8"))
      if (!data?.ok || !Array.isArray(data.streams) || !data.streams.length) continue
      const left = tokenExpLeft(data.streams)
      if (left == null || left <= 0) continue
      ranked.push({
        name,
        full,
        data,
        probedAt: Number(data._probedAt || 0),
        ts: Number(data._ts || 0),
      })
    } catch {
      /* ignore */
    }
  }
  ranked.sort((a, b) => a.probedAt - b.probedAt || a.ts - b.ts)
  const batch = ranked.slice(0, PROBE_BATCH)
  let purged = 0
  for (const entry of batch) {
    const url = String(entry.data.streams[0] || "")
    if (!url.startsWith("http")) continue
    const ok = await masterReachable(url)
    entry.data._probedAt = Date.now() / 1000
    if (ok) {
      try {
        fs.writeFileSync(entry.full, JSON.stringify(entry.data))
      } catch {
        /* ignore */
      }
      continue
    }
    const meta = mediaFromCache(entry.data)
    log("cdn-dead-purge", entry.name.slice(0, 12), meta?.tmdbId || "?", url.slice(0, 60))
    try {
      fs.unlinkSync(entry.full)
    } catch {
      /* ignore */
    }
    purged += 1
    if (meta) {
      enqueueUnlockJob({
        ...meta,
        force: true,
        reason: "cdn-host-blocked-probe",
      })
    }
  }
  return { checked: batch.length, purged }
}

function runUnlock(job) {
  return new Promise((resolve) => {
    const args = [UNLOCK_PY, "--type", job.type, "--tmdb", String(job.tmdbId)]
    if (job.type === "tv") {
      args.push("--season", String(job.season || 1), "--episode", String(job.episode || 1))
    }
    if (job.force) args.push("--force")
    const child = spawn("python3", args, {
      cwd: ROOT,
      env: process.env,
      stdio: ["ignore", "pipe", "pipe"],
    })
    let stdout = ""
    let stderr = ""
    const timer = setTimeout(() => child.kill("SIGKILL"), UNLOCK_TIMEOUT_MS)
    child.stdout.on("data", (c) => {
      stdout += String(c)
      if (stdout.length > 4 * 1024 * 1024) child.kill("SIGKILL")
    })
    child.stderr.on("data", (c) => {
      stderr += String(c)
    })
    child.on("error", (err) => {
      clearTimeout(timer)
      resolve({ ok: false, error: err.message })
    })
    child.on("close", () => {
      clearTimeout(timer)
      const raw = stdout.trim()
      if (!raw) {
        resolve({ ok: false, error: (stderr || "no output").slice(0, 200) })
        return
      }
      const line = raw.split("\n").filter(Boolean).at(-1) || raw
      try {
        resolve(JSON.parse(line))
      } catch {
        resolve({ ok: false, error: `bad json: ${line.slice(0, 120)}` })
      }
    })
  })
}

let lastScanAt = 0
let lastProbeAt = 0
/** Consecutive full-slot yields; after this many, steal one remint anyway. */
let consecutiveYields = 0
const STEAL_AFTER_YIELDS = Math.max(
  3,
  Number(process.env.VAPLAYER_ROTATE_STEAL_AFTER || 12)
)

function countUnlockPy() {
  try {
    const out = require("node:child_process")
      .execFileSync("pgrep", ["-c", "-f", "vaplayer-unlock.py"], { encoding: "utf8" })
      .trim()
    return Math.max(0, Number(out) || 0)
  } catch {
    return 0
  }
}


function demandScore(job) {
  const reason = String(job.reason || "")
  // Viewer-facing demand first; expiry rotation last.
  if (/soft-timeout|unlock-busy|empty-result|resolve/i.test(reason)) return 0
  if (/retry-busy/i.test(reason)) return 1
  if (/expire-in/i.test(reason)) return 5
  return 3
}

async function tick() {
  // Player unlocks use up to 2 Python workers. Yield only when both slots are
  // busy — yielding on any live>0 starved CDN JWT remints for hours.
  const live = countUnlockPy()
  const maxLive = Math.max(
    1,
    Number(process.env.VAPLAYER_UNLOCK_MAX_INFLIGHT || 2)
  )
  if (live >= maxLive) {
    consecutiveYields += 1
    if (consecutiveYields < STEAL_AFTER_YIELDS) {
      log("yield-to-player", live)
      await new Promise((r) => setTimeout(r, 5_000))
      return
    }
    // Captcha slots stayed full for ~1min — still remint one due CDN JWT or
    // demand job so tokens are not left dead for hours.
    log("steal-slot-after-yield", live, "yields=", consecutiveYields)
    consecutiveYields = 0
  } else {
    consecutiveYields = 0
  }
  // Prefer viewer-demand queue jobs over proactive expiry refresh.
  let jobs = listUnlockJobs(80).sort((a, b) => {
    const ds = demandScore(a) - demandScore(b)
    if (ds !== 0) return ds
    // Newest viewer demand first
    return Number(b.enqueuedAt || 0) - Number(a.enqueuedAt || 0)
  })
  // One player unlock running: still drain demand, skip expire-* rotation.
  if (live > 0) {
    jobs = jobs.filter((j) => demandScore(j) <= 1)
  }
  if (jobs.length) {
    const job = jobs[0]
    log(
      "drain",
      job.type,
      job.tmdbId,
      job.reason || "",
      "force=",
      Boolean(job.force),
      "q=",
      jobs.length
    )
    const result = await runUnlock(job)
    const streams = Array.isArray(result?.streams) ? result.streams.length : 0
    log(
      "drain-result",
      job.tmdbId,
      "ok=",
      Boolean(result?.ok),
      "streams=",
      streams,
      result?.error || result?.via || ""
    )
    const err = String(result?.error || result?.via || "")
    if (result?.ok && streams > 0) {
      completeUnlockJob(job._file)
    } else if (/429|Too Many Requests/i.test(err)) {
      log("drain-429-backoff", job.tmdbId)
      await new Promise((r) => setTimeout(r, 90_000))
    } else if (/busy|lock timeout|slot wait/i.test(err)) {
      log("drain-busy-keep", job.tmdbId)
      await new Promise((r) => setTimeout(r, 8_000))
    } else if (/404|catalog-miss|streamdata failed|cdn-host-blocked/i.test(err)) {
      log("drain-catalog-drop", job.tmdbId, err.slice(0, 80))
      completeUnlockJob(job._file)
    } else {
      completeUnlockJob(job._file)
    }
    return
  }

  // Keep a free captcha slot for live viewers — only scan/refresh when idle.
  if (live > 0) {
    await new Promise((r) => setTimeout(r, IDLE_SLEEP_MS))
    return
  }

  const now = Date.now()
  if (now - lastProbeAt >= PROBE_EVERY_MS) {
    lastProbeAt = now
    try {
      const pruned =
        typeof pruneUnlockJobs === "function" ? pruneUnlockJobs() : null
      if (pruned?.removed) log("queue-prune", pruned)
    } catch {
      /* ignore */
    }
    const probed = await purgeDeadCaches()
    if (probed.checked) log("cdn-probe", probed)
    if (probed.purged) return
  }

  if (now - lastScanAt >= SCAN_EVERY_MS) {
    lastScanAt = now
    // Only schedule expiry remints when the demand queue is idle.
    const due = scanCacheForRefresh()
    if (due.length) {
      log("refresh-enqueue", due.length, "within", REFRESH_WITHIN_SEC, "s")
      for (const job of due) enqueueUnlockJob(job)
      return
    }
  }

  await new Promise((r) => setTimeout(r, IDLE_SLEEP_MS))
}

async function main() {
  log("start", { ROOT, UNLOCK_PY, CACHE_DIR, REFRESH_WITHIN_SEC })
  try {
    const pruned = typeof pruneUnlockJobs === "function" ? pruneUnlockJobs() : null
    if (pruned) log("queue-prune", pruned)
  } catch (e) {
    log("queue-prune-error", e instanceof Error ? e.message : e)
  }
  for (;;) {
    try {
      await tick()
    } catch (err) {
      log("tick-error", err instanceof Error ? err.message : err)
      await new Promise((r) => setTimeout(r, 5_000))
    }
  }
}

main()
