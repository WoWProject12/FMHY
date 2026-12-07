"use client"

import { useEffect } from "react"

type BareVidyForcePlayerProps = {
  mediaType: "movie" | "tv"
  mediaId: number | string
  season?: number | string
  episode?: number | string
  title?: string
  /** Continue-watching / ?startAt= seconds */
  startAt?: number
}

/** Public same-origin /play (Vidrift). Chillflix chrome is injected on that document. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  const params = new URLSearchParams()
  if (props.title) params.set("title", props.title)
  const start =
    typeof props.startAt === "number" && Number.isFinite(props.startAt) && props.startAt > 0.5
      ? Math.floor(props.startAt)
      : 0
  if (start > 0) params.set("startAt", String(start))

  const qs = params.toString()
  const q = qs ? `?${qs}` : ""

  if (props.mediaType === "tv") {
    const s = Math.max(1, Number(props.season) || 1)
    const e = Math.max(1, Number(props.episode) || 1)
    return `/play/embed/tv/${id}/${s}/${e}${q}`
  }
  return `/play/embed/movie/${id}${q}`
}

/**
 * Navigate to /play. Do NOT mount MediaPlayer here — an early return before
 * CinePro hooks blacks the page. UI chrome lives on the /play document.
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidriftEmbedSrc(props)

  if (typeof window !== "undefined") {
    try {
      window.location.replace(src)
    } catch {
      try {
        ;(window.top || window).location.replace(src)
      } catch {
        /* ignore */
      }
    }
  }

  useEffect(() => {
    try {
      window.location.replace(src)
    } catch {
      try {
        ;(window.top || window).location.replace(src)
      } catch {
        /* ignore */
      }
    }
  }, [src])

  return <div className="h-full min-h-0 w-full bg-black" aria-hidden="true" />
}
