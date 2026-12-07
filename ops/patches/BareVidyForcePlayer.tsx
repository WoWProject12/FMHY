"use client"

import { useEffect } from "react"

type BareVidyForcePlayerProps = {
  mediaType: "movie" | "tv"
  mediaId: number | string
  season?: number | string
  episode?: number | string
  title?: string
}

/** Public Vidrift embed URL — no Chillflix player. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  if (props.mediaType === "tv") {
    const s = Math.max(1, Number(props.season) || 1)
    const e = Math.max(1, Number(props.episode) || 1)
    // Same-origin proxy kills Vidrift popups/ads before playback.
    const base = `/vidrift-proxy/embed/tv/${id}/${s}/${e}`
    return props.title ? `${base}?title=${encodeURIComponent(props.title)}` : base
  }
  const base = `/vidrift-proxy/embed/movie/${id}`
  return props.title ? `${base}?title=${encodeURIComponent(props.title)}` : base
}

/**
 * Vidrift refuses Chillflix iframes ("Remove sandboxing…").
 * Prefer nginx 302 on /movie|/tv|/embed/movie|/embed/tv.
 * This component is a client fallback: navigate THIS frame immediately
 * (location.replace), no iframe, no loading UI.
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
