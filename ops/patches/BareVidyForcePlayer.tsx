"use client"

import { useCallback, useEffect, useRef, useState } from "react"

type BareVidyForcePlayerProps = {
  mediaType: "movie" | "tv"
  mediaId: number | string
  season?: number | string
  episode?: number | string
}

function buildVidyProxySrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  if (props.mediaType === "tv") {
    const s = Math.max(1, Number(props.season) || 1)
    const e = Math.max(1, Number(props.episode) || 1)
    return `/vidy-proxy/tv/${id}/${s}/${e}?color=8B5CF6&autoplay=true`
  }
  return `/vidy-proxy/movie/${id}?color=8B5CF6&autoplay=true`
}

/** Full-bleed Vidy player (proxied) + auto-hiding Back. No Chillflix chrome. */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidyProxySrc(props)
  const [backVisible, setBackVisible] = useState(true)
  const hideTimer = useRef<number | null>(null)

  const bumpBack = useCallback(() => {
    setBackVisible(true)
    if (hideTimer.current) window.clearTimeout(hideTimer.current)
    hideTimer.current = window.setTimeout(() => setBackVisible(false), 2500)
  }, [])

  useEffect(() => {
    bumpBack()
    return () => {
      if (hideTimer.current) window.clearTimeout(hideTimer.current)
    }
  }, [bumpBack, src])

  return (
    <div
      className="relative h-full min-h-0 w-full overflow-hidden bg-black"
      onMouseMove={bumpBack}
      onTouchStart={bumpBack}
    >
      <iframe
        title="Playback"
        src={src}
        className="h-full w-full border-0 bg-black"
        allowFullScreen
        referrerPolicy="origin"
        allow="accelerometer; autoplay *; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen *"
        onLoad={bumpBack}
      />
      <button
        type="button"
        aria-label="Back"
        onClick={() => {
          if (window.history.length > 1) window.history.back()
          else window.location.href = "/"
        }}
        className="absolute left-3 top-3 z-[10060] rounded-md bg-black/70 px-3 py-1.5 text-sm font-medium text-white shadow-lg backdrop-blur-sm transition-opacity duration-300 hover:bg-black/85"
        style={{
          opacity: backVisible ? 1 : 0,
          pointerEvents: backVisible ? "auto" : "none",
        }}
      >
        Back
      </button>
    </div>
  )
}
