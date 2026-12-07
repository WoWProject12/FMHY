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
    const base = `https://embed.vidrift.net/embed/tv/${id}/${s}/${e}`
    return props.title ? `${base}?title=${encodeURIComponent(props.title)}` : base
  }
  const base = `https://embed.vidrift.net/embed/movie/${id}`
  return props.title ? `${base}?title=${encodeURIComponent(props.title)}` : base
}

/**
 * Vidrift refuses sandboxed / popup-blocked iframes for Chillflix
 * ("Remove sandboxing to enable playback"). Top-level navigation is
 * exempt from that gate — no iframe, no sandbox.
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidriftEmbedSrc(props)

  useEffect(() => {
    try {
      const w = window.top || window
      w.location.replace(src)
    } catch {
      window.location.replace(src)
    }
  }, [src])

  return <div className="h-full min-h-0 w-full bg-black" aria-hidden="true" />
}
