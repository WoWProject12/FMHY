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

const VIDFAST_SERVERS = [
  "alfa",
  "bravo",
  "charlie",
  "delta",
  "echo",
  "fox",
  "golf",
  "hotel",
] as const

/**
 * Default: same-origin `/fast` so we can CSS-remove VidFast chrome (wipeChrome)
 * and drive <video> via cfplay. Escape hatch: NEXT_PUBLIC_VIDFAST_DIRECT=1 →
 * www.vidfast.pro (plays, but partner UI cannot be stripped cross-origin).
 */
export function buildVidfastEmbedSrc(
  props: BareVidyForcePlayerProps & { server?: string },
): string {
  const id = encodeURIComponent(String(props.mediaId))
  const useDirect =
    typeof process !== "undefined" &&
    process.env.NEXT_PUBLIC_VIDFAST_DIRECT === "1"
  const server = (props.server || "alfa").toLowerCase()

  const params = new URLSearchParams()
  params.set("autoplay", "true")
  params.set("autoPlay", "true")
  params.set("autoNext", "true")
  params.set("theme", "8B5CF6")
  params.set("server", server)
  params.set("title", "false")
  params.set("poster", "false")
  params.set("hideServer", "true")
  params.set("hideTitle", "true")
  params.set("hidePoster", "true")
  params.set("fullscreenButton", "false")
  params.set("chromecast", "false")
  params.set("controls", "false")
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
    if (useDirect) return `https://www.vidfast.pro/tv/${id}/${s}/${e}${q}`
    return `/fast/tv/${id}/${s}/${e}${q}`
  }
  if (useDirect) return `https://www.vidfast.pro/movie/${id}${q}`
  return `/fast/movie/${id}${q}`
}

export function vidfastServerList() {
  return VIDFAST_SERVERS.map((name, index) => ({
    id: `cfplay-${index}`,
    label: name.charAt(0).toUpperCase() + name.slice(1),
    provider: name,
  }))
}

/** @deprecated Use buildVidfastEmbedSrc — kept as alias for older imports. */
export function buildVidriftEmbedSrc(props: BareVidyForcePlayerProps): string {
  return buildVidfastEmbedSrc(props)
}

/**
 * VidFast + Movy chrome. `/fast` by default (chrome wiped); DIRECT=1 → pro.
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
