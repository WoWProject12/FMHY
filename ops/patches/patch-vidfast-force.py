#!/usr/bin/env python3
"""Hotpatch live embed48 4809: FORCE iframe → /fast (wipeChrome + cfplay)."""
from __future__ import annotations

import pathlib
import time

ROOT = pathlib.Path("/var/www/chillflix.pw/.next-embed48/static/chunks")
PCV = f"vfwipe{time.strftime('%Y%m%dT%H%M%SZ')}"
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
    for a, b, label in [
        (DIRECT_MOVIE, FAST_MOVIE, "pro→fast movie"),
        (DIRECT_TV, FAST_TV, "pro→fast tv"),
        ("https://vidfast.vc/movie/", FAST_MOVIE, "vc→fast movie"),
        ("https://vidfast.vc/tv/", FAST_TV, "vc→fast tv"),
        ("https://www.vidfast.vc/movie/", FAST_MOVIE, "www-vc→fast movie"),
        ("https://www.vidfast.vc/tv/", FAST_TV, "www-vc→fast tv"),
        ("/play/embed/movie/", FAST_MOVIE, "play→fast movie"),
        ("/play/embed/tv/", FAST_TV, "play→fast tv"),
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
    conf = (
        PCV_CONF.read_text(encoding="utf-8", errors="replace")
        if PCV_CONF.exists()
        else ""
    )
    # Always bump pcv so clients pick up 4809 + 9915 together.
    PCV_CONF.write_text(
        f"""# Managed /fast wipeChrome force
sub_filter '.js"' '.js?pcv={PCV}"';
sub_filter ".js'" ".js?pcv={PCV}'";
sub_filter '.css"' '.css?pcv={PCV}"';
sub_filter ".css'" ".css?pcv={PCV}'";
""",
        encoding="utf-8",
    )
    changed.append(f"pcv={PCV}")
    # silence unused
    _ = conf
    print("\n".join(changed) if changed else "no 4809 changes")


if __name__ == "__main__":
    main()
