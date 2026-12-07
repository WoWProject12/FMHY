#!/usr/bin/env python3
"""Hotpatch live embed48 4809: FORCE iframe → direct www.vidfast.pro (viewer IP).

Direct pro is the default: plays without WARP 401/429, Movy PLAYER_EVENT syncs
transport state. /fast is an opt-in path only when NEXT_PUBLIC_VIDFAST_PROXY=1.
"""
from __future__ import annotations

import pathlib
import time

ROOT = pathlib.Path("/var/www/chillflix.pw/.next-embed48/static/chunks")
PCV = f"vffull{time.strftime('%Y%m%dT%H%M%SZ')}"
PCV_CONF = pathlib.Path("/etc/nginx/snippets/chillflix-player-pcv.conf")

FAST_MOVIE = "/fast/movie/"
FAST_TV = "/fast/tv/"
DIRECT_MOVIE = "https://www.vidfast.pro/movie/"
DIRECT_TV = "https://www.vidfast.pro/tv/"

HIDE_QS = (
    "title=false&poster=false&hideServer=true&hideTitle=true&hidePoster=true"
    "&fullscreenButton=false&chromecast=false&controls=false"
)
OLD_HIDE_QS = "title=false&poster=false&hideServer=true&fullscreenButton=false&chromecast=false"


def patch_text(s: str) -> tuple[str, list[str]]:
    notes: list[str] = []
    # Revert any previous /fast routing back to direct pro
    for a, b, label in [
        (FAST_MOVIE, DIRECT_MOVIE, "fast→pro movie"),
        (FAST_TV, DIRECT_TV, "fast→pro tv"),
        ("https://vidfast.vc/movie/", DIRECT_MOVIE, "vc→pro movie"),
        ("https://vidfast.vc/tv/", DIRECT_TV, "vc→pro tv"),
        ("/play/embed/movie/", DIRECT_MOVIE, "play→pro movie"),
        ("/play/embed/tv/", DIRECT_TV, "play→pro tv"),
    ]:
        if a in s:
            s2 = s.replace(a, b)
            if s2 != s:
                s = s2
                notes.append(label)
    if "videasyPlayerSurface:!1" in s:
        s = s.replace("videasyPlayerSurface:!1", "videasyPlayerSurface:!0")
        notes.append("surface on")
    if OLD_HIDE_QS in s and "hideTitle=true" not in s:
        s = s.replace(OLD_HIDE_QS, HIDE_QS)
        notes.append("extra hide flags")
    return s, notes


def main() -> None:
    changed: list[str] = []
    for p in sorted(ROOT.glob("4809-*.js")):
        if ".bak" in p.name:
            continue
        s = p.read_text(encoding="utf-8", errors="replace")
        ns, notes = patch_text(s)
        if ns == s:
            continue
        bak = p.with_suffix(p.suffix + f".bak-pre-{PCV}")
        if not bak.exists():
            bak.write_text(s, encoding="utf-8")
        p.write_text(ns, encoding="utf-8")
        changed.append(f"{p.name}: {', '.join(notes)}")
    PCV_CONF.write_text(
        f"""# Managed /fast full-bleed + wipeChrome
sub_filter '.js"' '.js?pcv={PCV}"';
sub_filter ".js'" ".js?pcv={PCV}'";
sub_filter '.css"' '.css?pcv={PCV}"';
sub_filter ".css'" ".css?pcv={PCV}'";
""",
        encoding="utf-8",
    )
    changed.append(f"pcv={PCV}")
    print("\n".join(changed) if changed else "no 4809 changes")


if __name__ == "__main__":
    main()
