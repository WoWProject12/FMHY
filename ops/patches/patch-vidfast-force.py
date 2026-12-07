#!/usr/bin/env python3
"""Hotpatch live embed48 chunks: FORCE iframe → www.vidfast.pro (Lightflix-style)."""
from __future__ import annotations

import pathlib
import time

ROOT = pathlib.Path("/var/www/chillflix.pw/.next-embed48/static/chunks")
PCV = f"vfpro{time.strftime('%Y%m%dT%H%M%SZ')}"
PCV_CONF = pathlib.Path("/etc/nginx/snippets/chillflix-player-pcv.conf")

DIRECT_MOVIE = "https://www.vidfast.pro/movie/"
DIRECT_TV = "https://www.vidfast.pro/tv/"
Q = (
    "?autoplay=true&autoPlay=true&autoNext=true&theme=8B5CF6&server=alfa"
    "&title=false&poster=false&hideServer=true&fullscreenButton=false&chromecast=false"
)


def patch_text(s: str) -> tuple[str, list[str]]:
    notes: list[str] = []

    replacements = [
        ("/fast/movie/", DIRECT_MOVIE, "fast→pro movie"),
        ("/fast/tv/", DIRECT_TV, "fast→pro tv"),
        ("/play/embed/movie/", DIRECT_MOVIE, "play→pro movie"),
        ("/play/embed/tv/", DIRECT_TV, "play→pro tv"),
        ("https://vidfast.vc/movie/", DIRECT_MOVIE, "vc→pro movie"),
        ("https://vidfast.vc/tv/", DIRECT_TV, "vc→pro tv"),
        ("https://www.vidfast.vc/movie/", DIRECT_MOVIE, "www.vc→pro movie"),
        ("https://www.vidfast.vc/tv/", DIRECT_TV, "www.vc→pro tv"),
    ]
    for a, b, label in replacements:
        if a in s:
            s2 = s.replace(a, b)
            if s2 != s:
                s = s2
                notes.append(label)

    # Ensure Movy surface stays on for parent skin
    if "videasyPlayerSurface:!1" in s and "videasyPlayerSurface:!0" not in s:
        s = s.replace("videasyPlayerSurface:!1", "videasyPlayerSurface:!0", 1)
        notes.append("surface on")

    return s, notes


def main() -> None:
    targets = sorted(ROOT.glob("4809-*.js"))
    changed: list[str] = []
    for p in targets:
        if ".bak" in p.name:
            continue
        s = p.read_text(encoding="utf-8", errors="replace")
        if not any(
            x in s
            for x in (
                "/fast/movie/",
                "/fast/tv/",
                "/play/embed/",
                "vidfast.vc",
                "vidfast.pro",
            )
        ):
            continue
        ns, notes = patch_text(s)
        if ns == s:
            continue
        bak = p.with_suffix(p.suffix + f".bak-pre-vfpro-{PCV}")
        if not bak.exists():
            bak.write_text(s, encoding="utf-8")
        p.write_text(ns, encoding="utf-8")
        changed.append(f"{p.name}: {', '.join(notes) or 'patched'}")

    # Keep ops patch copy aligned
    src = pathlib.Path("/var/www/chillflix.pw/ops/patches/BareVidyForcePlayer.tsx")
    if src.exists():
        # Leave TS source to deploy from repo; only note pcv
        pass

    PCV_CONF.write_text(
        f"""# Managed embed48 vidfast.pro direct (Lightflix-style)
sub_filter '.js"' '.js?pcv={PCV}"';
sub_filter ".js'" ".js?pcv={PCV}'";
sub_filter '.css"' '.css?pcv={PCV}"';
sub_filter ".css'" ".css?pcv={PCV}'";
""",
        encoding="utf-8",
    )
    changed.append(f"pcv={PCV}")
    print("\n".join(changed) if changed else "no changes")


if __name__ == "__main__":
    main()
