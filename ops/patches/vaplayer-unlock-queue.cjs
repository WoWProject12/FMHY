/**
 * Disk-backed VAPlayer unlock queue.
 * Resolve enqueues cold/busy titles; vaplayer-unlock-rotator drains them so
 * titles are not abandoned when the in-process slot wait times out.
 */
const fs = require("fs")
const path = require("path")
const crypto = require("crypto")

const QUEUE_DIR =
  process.env.VAPLAYER_UNLOCK_QUEUE_DIR ||
  path.join(process.cwd(), "data", "vaplayer-unlock-queue")

// Soft-timeout Auto walks used to pile up 500+ jobs and starve real remints.
const MAX_KEEP = Math.max(20, Number(process.env.VAPLAYER_UNLOCK_QUEUE_KEEP || 80))
const MAX_AGE_MS = Math.max(
  60_000,
  Number(process.env.VAPLAYER_UNLOCK_QUEUE_MAX_AGE_MS || 10 * 60_000)
)

function jobKey(job) {
  const type = job.type === "tv" ? "tv" : "movie"
  const tmdb = String(job.tmdbId || "").trim()
  if (type === "tv") {
    return `tv:${tmdb}:${Number(job.season) || 1}:${Number(job.episode) || 1}`
  }
  return `movie:${tmdb}`
}

function jobId(job) {
  return crypto.createHash("sha1").update(jobKey(job)).digest("hex")
}

function ensureQueueDir() {
  fs.mkdirSync(QUEUE_DIR, { recursive: true })
}

/**
 * Drop stale / excess jobs so new viewer demand is not starved behind 10k+ soft-timeouts.
 * Newest mtime first; keep at most MAX_KEEP and drop anything older than MAX_AGE_MS.
 */
function pruneUnlockJobs() {
  ensureQueueDir()
  let files
  try {
    files = fs
      .readdirSync(QUEUE_DIR)
      .filter((name) => name.endsWith(".json"))
      .map((name) => {
        const full = path.join(QUEUE_DIR, name)
        try {
          const st = fs.statSync(full)
          return { full, mtime: st.mtimeMs }
        } catch {
          return null
        }
      })
      .filter(Boolean)
      .sort((a, b) => b.mtime - a.mtime)
  } catch {
    return { removed: 0, kept: 0 }
  }
  const cutoff = Date.now() - MAX_AGE_MS
  let removed = 0
  const keep = []
  for (const entry of files) {
    if (entry.mtime < cutoff || keep.length >= MAX_KEEP) {
      try {
        fs.unlinkSync(entry.full)
        removed += 1
      } catch {
        /* ignore */
      }
      continue
    }
    keep.push(entry)
  }
  return { removed, kept: keep.length }
}

/**
 * @param {{ type: string, tmdbId: string, season?: number, episode?: number, force?: boolean, reason?: string }} job
 */
function enqueueUnlockJob(job) {
  const tmdbId = String(job?.tmdbId || "").trim()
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
  ensureQueueDir()
  const id = jobId(payload)
  const file = path.join(QUEUE_DIR, `${id}.json`)
  // Existing job: bump mtime so viewer demand rises to newest-first head.
  if (fs.existsSync(file)) {
    try {
      const existing = JSON.parse(fs.readFileSync(file, "utf8"))
      if (payload.force && !existing.force) existing.force = true
      existing.reason = payload.reason || existing.reason
      existing.enqueuedAt = Date.now()
      fs.writeFileSync(file, JSON.stringify(existing), "utf8")
    } catch {
      fs.writeFileSync(file, JSON.stringify(payload), "utf8")
    }
    return id
  }
  fs.writeFileSync(file, JSON.stringify(payload), "utf8")
  // Opportunistic prune so enqueue storms cannot refill to 10k+.
  if (Math.random() < 0.05) {
    try {
      pruneUnlockJobs()
    } catch {
      /* ignore */
    }
  }
  return id
}

function listUnlockJobs(limit = 50) {
  ensureQueueDir()
  try {
    pruneUnlockJobs()
  } catch {
    /* ignore */
  }
  const files = fs
    .readdirSync(QUEUE_DIR)
    .filter((name) => name.endsWith(".json"))
    .map((name) => {
      const full = path.join(QUEUE_DIR, name)
      try {
        const st = fs.statSync(full)
        return { full, name, mtime: st.mtimeMs }
      } catch {
        return null
      }
    })
    .filter(Boolean)
    // Newest first — active viewers, not ancient unlock-busy spam.
    .sort((a, b) => b.mtime - a.mtime)
  const out = []
  for (const entry of files.slice(0, Math.max(1, limit))) {
    try {
      const job = JSON.parse(fs.readFileSync(entry.full, "utf8"))
      out.push({ ...job, _file: entry.full, _id: entry.name.replace(/\.json$/, "") })
    } catch {
      try {
        fs.unlinkSync(entry.full)
      } catch {
        /* ignore */
      }
    }
  }
  return out
}

function completeUnlockJob(fileOrId) {
  if (!fileOrId) return
  const file =
    String(fileOrId).includes("/") || String(fileOrId).endsWith(".json")
      ? String(fileOrId)
      : path.join(QUEUE_DIR, `${fileOrId}.json`)
  try {
    fs.unlinkSync(file)
  } catch {
    /* ignore */
  }
}

module.exports = {
  QUEUE_DIR,
  enqueueUnlockJob,
  listUnlockJobs,
  completeUnlockJob,
  pruneUnlockJobs,
  jobKey,
  jobId,
}
