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
 * Lightflix-style VidFast embed (proven on lightflix.app MediaPlayer fallback).
 *
 * They do NOT same-origin-proxy VidFast. After native HLS retries fail they iframe:
 *   https://www.vidfast.pro/movie|{tv}/…?autoplay=true&autoNext=true&theme=4f46e5&server=alfa
 * VidFast chrome stays visible (themed); site chrome wraps the iframe.
 *
 * vidfast.ac has no DNS — use www.vidfast.pro (Lightflix) / vidfast.vc alias.
 * Optional same-origin `/fast/` proxy remains available via VIDFAST_SAME_ORIGIN=1.
 */
export function buildVidfastEmbedSrc(props: BareVidyForcePlayerProps): string {
  const id = encodeURIComponent(String(props.mediaId))
  const sameOrigin =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_SAME_ORIGIN === "1"

  const params = new URLSearchParams()
  // Match Lightflix query set (both casings — VidFast accepts autoplay + autoPlay).
  params.set("autoplay", "true")
  params.set("autoPlay", "true")
  params.set("autoNext", "true")
  params.set("theme", "8B5CF6")
  params.set("server", "alfa")
  params.set("title", "false")
  params.set("poster", "false")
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
    if (sameOrigin) return `/fast/tv/${id}/${s}/${e}${q}`
    return `https://www.vidfast.pro/tv/${id}/${s}/${e}${q}`
  }
  if (sameOrigin) return `/fast/movie/${id}${q}`
  return `https://www.vidfast.pro/movie/${id}${q}`
}

/** @deprecated Use buildVidfastEmbedSrc — kept as alias for older imports. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  return buildVidfastEmbedSrc(props)
}

/**
 * VidFast via Lightflix-style direct iframe + Chillflix MediaPlayer shell.
 *
 * Cross-origin VidFast owns in-frame transport (play/seek) so CDN Referer works.
 * Movy shell still wraps the stage; set NEXT_PUBLIC_VIDFAST_SAME_ORIGIN=1 to use
 * /fast proxy + videasyPlayerSurface (partner chrome stripped) instead.
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidfastEmbedSrc(props)
  const sameOrigin =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_SAME_ORIGIN === "1"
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
          // Same-origin /fast can own transport; direct vidfast.pro cannot (CF/CDN).
          videasyPlayerSurface: sameOrigin,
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
