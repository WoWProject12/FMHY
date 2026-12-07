"use client"

import { BareVidyForcePlayer } from "@/components/player/BareVidyForcePlayer"
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from "@/components/ui/dialog"

type SitePlayerModalProps = {
    isOpen: boolean
    onClose: () => void
    mediaId: string | number
    mediaType: "movie" | "tv"
    title: string
    description?: string
    currentSeason?: number
    currentEpisode?: number
    episodes?: unknown
    onEpisodeChange?: (season: number, episode: number) => void
    posterPath?: string
    initialResumeTime?: number
    prefer4k?: boolean
    runtimeMinutes?: number
}

/** Chillflix engine disabled — Vidy only (proxied). */
export function SitePlayerModal(props: SitePlayerModalProps) {
    if (!props.isOpen) return null

    return (
        <Dialog open onOpenChange={(open) => !open && props.onClose()}>
            <DialogContent
                hideCloseButton
                overlayClassName="bg-black"
                className="fixed inset-0 z-[10001] flex h-[100dvh] w-full max-h-[100dvh] max-w-none translate-x-0 translate-y-0 flex-col overflow-hidden rounded-none border-0 bg-black p-0 text-white shadow-none"
            >
                <DialogTitle className="sr-only">{props.title}</DialogTitle>
                <DialogDescription className="sr-only">
                    {props.description || "Player"}
                </DialogDescription>
                <div className="min-h-0 flex-1 bg-black">
                    <BareVidyForcePlayer
                        mediaType={props.mediaType}
                        mediaId={props.mediaId}
                        season={props.currentSeason}
                        episode={props.currentEpisode}
                    />
                </div>
            </DialogContent>
        </Dialog>
    )
}
