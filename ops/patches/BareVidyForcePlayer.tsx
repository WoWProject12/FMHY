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
 * Same-origin VidFast via /fast — so we can CSS-mask partner controls.
 *
 * Lightflix leaves VidFast chrome visible in a cross-origin iframe. Chillflix
 * wants Movy only: /fast proxies vidfast.vc, injects hide-chrome CSS, and
 * Movy drives play/seek over postMessage (videasyPlayerSurface).
 *
 * Escape hatch: NEXT_PUBLIC_VIDFAST_DIRECT=1 → bare www.vidfast.pro iframe
 * (Lightflix-style; their controls show).
 */
export function buildVidfastEmbedSrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  const direct =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_DIRECT === "1"

  const params = new URLSearchParams()
  params.set("autoplay", "true")
  params.set("autoPlay", "true")
  params.set("autoNext", "true")
  params.set("theme", "8B5CF6")
  params.set("server", "alfa")
  params.set("title", "false")
  params.set("poster", "false")
  // Extra hide hints (VidFast still draws a bar — /fast CSS finishes the job).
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
    if (direct) return `https://www.vidfast.pro/tv/${id}/${s}/${e}${q}`
    return `/fast/tv/${id}/${s}/${e}${q}`
  }
  if (direct) return `https://www.vidfast.pro/movie/${id}${q}`
  return `/fast/movie/${id}${q}`
}

/** @deprecated Use buildVidfastEmbedSrc — kept as alias for older imports. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  return buildVidfastEmbedSrc(props)
}

/**
 * VidFast video via /fast iframe + Chillflix Movy chrome only.
 * Partner control bar is CSS-masked in-frame; iframe is pointer-events-none.
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidfastEmbedSrc(props)
  const direct =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_DIRECT === "1"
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
          // Same-origin /fast: Movy owns transport; partner chrome hidden.
          videasyPlayerSurface: !direct,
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
