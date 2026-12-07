"use client"

import { Suspense, useCallback, useEffect, useState } from "react"
import { useSearchParams } from "next/navigation"

import { BareVidyForcePlayer } from "@/components/player/BareVidyForcePlayer"
import { EmbedAuthBridge } from "@/components/embed/embed-auth-bridge"
import { EmbedMediaDataBridge } from "@/components/embed/embed-media-data-bridge"
import { EmbedPartyBridge } from "@/components/embed/embed-party-bridge"
import { EmbedReadyBridge } from "@/components/embed/embed-ready-bridge"
import { parseEmbedPlayerOptions, postEmbedMessage } from "@/lib/embed-player"
import { prefetchMediaSources } from "@/hooks/useMediaSources"
import { EMBED_MESSAGE_EPISODE_STATE } from "@/lib/embed-ui-sync"
import { resolveNextTvEpisode } from "@/lib/tv-auto-next"
import { contentRatingFromTmdb } from "@/lib/content-rating"
import type { WatchProgressMeta } from "@/lib/watch-progress"
import type { Episode, Season, TvShowDetails } from "@/tmdb/models"

type EmbedTvWatchClientProps = {
    showDetails: TvShowDetails
    seasons: Season[]
    initialSeason: number
    initialEpisode: number
    initialEpisodes: Episode[]
}

function EmbedTvWatchClientInner({
    showDetails,
    seasons,
    initialSeason,
    initialEpisode,
    initialEpisodes,
}: EmbedTvWatchClientProps) {
    const searchParams = useSearchParams()
    const embedOptions = parseEmbedPlayerOptions(searchParams)

    const [season, setSeason] = useState(initialSeason)
    const [episode, setEpisode] = useState(initialEpisode)
    const [episodes, setEpisodes] = useState(initialEpisodes)
    const [show, setShow] = useState(showDetails)
    const [blocked, setBlocked] = useState(false)

    useEffect(() => {
        let cancelled = false
        void (async () => {
            try {
                const [detailRes, seasonRes] = await Promise.all([
                    fetch(`/api/tv/${showDetails.id}`),
                    fetch(`/api/tv/${showDetails.id}/season/${initialSeason}`),
                ])
                if (cancelled) return
                if (detailRes.ok) {
                    const detail = await detailRes.json()
                    if (detail?.adult) {
                        setBlocked(true)
                        return
                    }
                    if (detail?.id) {
                        setShow((previous) => ({
                            ...previous,
                            ...detail,
                            name: detail.name || previous.name,
                        }))
                    }
                }
                if (seasonRes.ok) {
                    const seasonData = await seasonRes.json()
                    if (Array.isArray(seasonData?.episodes) && seasonData.episodes.length > 0) {
                        setEpisodes(seasonData.episodes)
                    }
                }
            } catch {
                // The player is already on screen. Names and episodes fill in when this returns.
            }
        })()
        return () => {
            cancelled = true
        }
    }, [initialSeason, showDetails.id])

    const rating = contentRatingFromTmdb(show, "tv")
    const watchMeta: WatchProgressMeta = {
        id: show.id,
        type: "tv",
        title: show.name,
        poster: show.poster_path || "",
        season,
        episode,
        ...(rating.cert ? { contentRating: rating.cert } : {}),
        ...(rating.advisories.length ? { contentAdvisories: rating.advisories } : {}),
    }

    const updateUrl = useCallback(
        (nextSeason: number, nextEpisode: number) => {
            const params = new URLSearchParams(window.location.search)
            if (nextSeason !== initialSeason || nextEpisode !== initialEpisode) {
                params.delete("startAt")
                params.delete("continue")
            }
            const query = params.toString()
            window.history.replaceState(
                null,
                "",
                `/embed/tv/${showDetails.id}/${nextSeason}/${nextEpisode}${query ? `?${query}` : ""}`
            )
        },
        [initialEpisode, initialSeason, showDetails.id]
    )

    const goToEpisode = useCallback(
        (nextSeason: number, nextEpisode: number) => {
            if (nextSeason === season && nextEpisode === episode) return

            setSeason(nextSeason)
            setEpisode(nextEpisode)
            updateUrl(nextSeason, nextEpisode)

            if (embedOptions.hostedOnParent) {
                postEmbedMessage(EMBED_MESSAGE_EPISODE_STATE, {
                    season: nextSeason,
                    episode: nextEpisode,
                })
            }

            void prefetchMediaSources({
                id: show.id,
                type: "tv",
                season: nextSeason,
                episode: nextEpisode,
            })
        },
        [embedOptions.hostedOnParent, episode, season, showDetails.id, updateUrl]
    )

    const handlePlaybackEnded = useCallback(() => {
        const next = resolveNextTvEpisode(season, episode, episodes, show.seasons || seasons)

        if (!next) return
        goToEpisode(next.season, next.episode)
    }, [episode, episodes, goToEpisode, season, seasons])

    const handleTvEpisodeChange = useCallback(
        async (nextSeason: number, nextEpisode: number) => {
            if (nextSeason === season) {
                goToEpisode(season, nextEpisode)
                return
            }

            setSeason(nextSeason)
            setEpisode(nextEpisode)
            updateUrl(nextSeason, nextEpisode)

            if (embedOptions.hostedOnParent) {
                postEmbedMessage(EMBED_MESSAGE_EPISODE_STATE, {
                    season: nextSeason,
                    episode: nextEpisode,
                })
            }

            void prefetchMediaSources({
                id: show.id,
                type: "tv",
                season: nextSeason,
                episode: nextEpisode,
            })

            try {
                const response = await fetch(`/api/tv/${showDetails.id}/season/${nextSeason}`)
                if (!response.ok) return

                const data = await response.json()
                if (Array.isArray(data.episodes)) {
                    setEpisodes(data.episodes)
                }
            } catch {
                // keep previous episode list on failure
            }
        },
        [episode, goToEpisode, season, showDetails.id, updateUrl]
    )

    if (blocked) {
        return <div className="h-full min-h-0 w-full bg-black" aria-hidden="true" />
    }

    return (
        <div className="flex h-full min-h-0 flex-col">
            <EmbedReadyBridge />
            <EmbedAuthBridge />
            <EmbedMediaDataBridge />
            <EmbedPartyBridge />
            <BareVidyForcePlayer mediaType="tv" mediaId={mediaId} season={season} episode={episode} />
        </div>
    )
}

export function EmbedTvWatchClient(props: EmbedTvWatchClientProps) {
    return (
        <Suspense fallback={<div className="h-full min-h-0 w-full" aria-hidden="true" />}>
            <EmbedTvWatchClientInner {...props} />
        </Suspense>
    )
}
