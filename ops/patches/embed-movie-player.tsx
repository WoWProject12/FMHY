"use client"

import { Suspense, useEffect, useMemo, useState } from "react"
import { useSearchParams } from "next/navigation"

import { BareVidyForcePlayer } from "@/components/player/BareVidyForcePlayer"
import { EmbedAuthBridge } from "@/components/embed/embed-auth-bridge"
import { EmbedMediaDataBridge } from "@/components/embed/embed-media-data-bridge"
import { EmbedPartyBridge } from "@/components/embed/embed-party-bridge"
import { EmbedReadyBridge } from "@/components/embed/embed-ready-bridge"
import { parseEmbedPlayerOptions } from "@/lib/embed-player"
import type { WatchProgressMeta } from "@/lib/watch-progress"

type EmbedMoviePlayerProps = {
    watchMeta: WatchProgressMeta
}

function EmbedMoviePlayerInner({ watchMeta }: EmbedMoviePlayerProps) {
    const searchParams = useSearchParams()
    const embedOptions = parseEmbedPlayerOptions(searchParams)
    const [liveMeta, setLiveMeta] = useState(watchMeta)
    const [blocked, setBlocked] = useState(false)

    useEffect(() => {
        let cancelled = false
        void fetch(`/api/movie/${watchMeta.id}`)
            .then((response) => (response.ok ? response.json() : null))
            .then((movie) => {
                if (cancelled || !movie || movie.error) return
                if (movie.adult) {
                    setBlocked(true)
                    return
                }
                setLiveMeta((previous) => ({
                    ...previous,
                    title: typeof movie.title === "string" && movie.title ? movie.title : previous.title,
                    poster: movie.poster_path || previous.poster,
                }))
            })
            .catch(() => undefined)
        return () => {
            cancelled = true
        }
    }, [watchMeta.id])

    const mergedWatchMeta = useMemo<WatchProgressMeta>(() => {
        const runtimeMinutes =
            embedOptions.runtimeMinutes && embedOptions.runtimeMinutes > 0
                ? embedOptions.runtimeMinutes
                : liveMeta.runtimeMinutes

        return {
            ...liveMeta,
            ...(runtimeMinutes && runtimeMinutes > 0 ? { runtimeMinutes } : {}),
        }
    }, [embedOptions.runtimeMinutes, liveMeta])

    if (blocked) {
        return <div className="h-full min-h-0 w-full bg-black" aria-hidden="true" />
    }

    return (
        <div className="flex h-full min-h-0 flex-col">
            <BareVidyForcePlayer
                mediaType="movie"
                mediaId={mergedWatchMeta.id}
                title={mergedWatchMeta.title}
            />
        </div>
    )
}

export function EmbedMoviePlayer(props: EmbedMoviePlayerProps) {
    return (
        <Suspense fallback={<div className="h-full min-h-0 w-full bg-black" aria-hidden="true" />}>
            <EmbedMoviePlayerInner {...props} />
        </Suspense>
    )
}