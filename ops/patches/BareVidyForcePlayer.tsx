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

/** Same-origin Vidrift document — chrome comes from Chillflix MediaPlayer, not this URL. */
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
 * Vidrift video via /play iframe + OUR real MediaPlayer/PlayerControls chrome.
 * No handmade overlay — only Chillflix player UI components.
 *
 * Do NOT hotpatch embed page chunks (or other dialogs) with
 * `location.replace('/play/embed/...')`. That replaces the whole Chillflix
 * document with raw Vidrift and triggers the generic error boundary. Only this
 * component (CineProWatchPlayer FORCE → MediaPlayer iframe) should load /play.
 */
export function BareVidyForcePlayer(props: BareVidyForcePlayerProps) {
  const src = buildVidriftEmbedSrc(props)
  const start =
    typeof props.startAt === "number" && Number.isFinite(props.startAt) && props.startAt > 0.5
      ? props.startAt
      : undefined

  return (
    <div className="relative h-full min-h-0 w-full bg-black">
      <MediaPlayer
        source={{
          id: `cf-play-${props.mediaType}-${props.mediaId}`,
          url: src,
          type: "embed",
          iframeEmbed: true,
          // Same path as Videasy surface: real PlayerControls over partner iframe.
          videasyPlayerSurface: true,
        }}
        // Movy "NOW SHOWING" skin (Quality / Sources / Speed) — not the light cf-stage chrome.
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
