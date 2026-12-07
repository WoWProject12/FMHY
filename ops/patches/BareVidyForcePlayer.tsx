"use client"

import { MediaPlayer } from "@/components/player/MediaPlayer"

type BareVidyForcePlayerProps = {
  mediaType: "movie" | "tv"
  mediaId: number | string
  season?: number | string
  episode?: number | string
  title?: string
  /** Continue-watching / ?startAt= seconds */
  startAt?: number
}

/**
 * Lightflix-style default: browser → www.vidfast.pro directly.
 * Movy overlays as parent skin (videasyPlayerSurface); no SOCKS proxy, so no
 * WARP/CF 401 on vm-key. Optional same-origin strip: NEXT_PUBLIC_VIDFAST_PROXY=1 → /fast.
 */
export function buildVidfastEmbedSrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  const useProxy =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_PROXY === "1"

  const params = new URLSearchParams()
  params.set("autoplay", "true")
  params.set("autoPlay", "true")
  params.set("autoNext", "true")
  params.set("theme", "8B5CF6")
  params.set("server", "alfa")
  params.set("title", "false")
  params.set("poster", "false")
  // Ask VidFast to drop chrome; Movy covers the rest on the parent.
  params.set("hideServer", "true")
  params.set("fullscreenButton", "false")
  params.set("chromecast", "false")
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
    if (useProxy) return `/fast/tv/${id}/${s}/${e}${q}`
    return `https://www.vidfast.pro/tv/${id}/${s}/${e}${q}`
  }
  if (useProxy) return `/fast/movie/${id}${q}`
  return `https://www.vidfast.pro/movie/${id}${q}`
}

/** @deprecated Use buildVidfastEmbedSrc — kept as alias for older imports. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  return buildVidfastEmbedSrc(props)
}

/**
 * VidFast embed + Chillflix Movy chrome on top (pointer-events-none iframe).
 * Default is cross-origin vidfast.pro (Lightflix reliability).
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidfastEmbedSrc(props)
  const start =
    typeof props.startAt === "number" && Number.isFinite(props.startAt) && props.startAt > 0.5
      ? props.startAt
      : undefined

  return (
    <div className="relative h-full min-h-0 w-full bg-black">
      <MediaPlayer
        source={{
          id: `cf-fast-${props.mediaType}-${props.mediaId}`,
          url: src,
          type: "embed",
          iframeEmbed: true,
          // Movy owns chrome; iframe is video surface only.
          videasyPlayerSurface: true,
        }}
        parentHostedEmbed
        resumeTime={start}
        forceAutoplay
        embedMediaType={props.mediaType}
        embedSeason={
          props.mediaType === "tv" ? Math.max(1, Number(props.season) || 1) : undefined
        }
        embedEpisode={
          props.mediaType === "tv" ? Math.max(1, Number(props.episode) || 1) : undefined
        }
        watchMeta={{
          id: Number(props.mediaId) || 0,
          type: props.mediaType,
          title: props.title || "Playback",
          season:
            props.mediaType === "tv" ? Math.max(1, Number(props.season) || 1) : undefined,
          episode:
            props.mediaType === "tv" ? Math.max(1, Number(props.episode) || 1) : undefined,
        }}
      />
    </div>
  )
}
