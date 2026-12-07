#!/usr/bin/env python3
"""Hotpatch live embed48 chunks: FORCE iframe /play → /fast (VidFast)."""
from __future__ import annotations

import pathlib
import re
import time

ROOT = pathlib.Path("/var/www/chillflix.pw/.next-embed48/static/chunks")
PCV = f"vidfast{time.strftime('%Y%m%dT%H%M%SZ')}"
PCV_CONF = pathlib.Path("/etc/nginx/snippets/chillflix-player-pcv.conf")


def patch_text(s: str) -> tuple[str, list[str]]:
    notes: list[str] = []
    before = s

    # BareVidy / FORCE embed URL
    for a, b, label in [
        ("/play/embed/movie/", "/fast/movie/", "movie path"),
        ("/play/embed/tv/", "/fast/tv/", "tv path"),
        ("`cf-play-", "`cf-fast-", "source id"),
        ('"cf-play-', '"cf-fast-', "source id dq"),
        ("/\\/play\\//i", "/\\/play\\/|\\/fast\\//i", "origin regex esc"),
    ]:
        if a in s and b not in s.replace(a, b, 1) if False else a in s:
            if a in s and b not in s:
                s = s.replace(a, b)
                notes.append(label)
            elif a in s and s.count(a) > 0 and b not in before:
                # allow replace even if somehow present elsewhere
                s2 = s.replace(a, b)
                if s2 != s:
                    s = s2
                    notes.append(label)

    # Broader: any remaining play/embed → fast
    if "/play/embed/" in s:
        s = s.replace("/play/embed/", "/fast/")
        notes.append("play/embed residual")

    # Ensure /fast/ accepted in origin check alongside /play/
    if "/\\/play\\//i" in s and "/fast" not in s[s.find("/\\/play\\//i") : s.find("/\\/play\\//i") + 40]:
        s = s.replace("/\\/play\\//i", "/\\/play\\/|\\/fast\\//i")
        notes.append("origin /fast")
    if "/\\/play\\//i.test" in s and "|\\/fast\\/" not in s:
        s = s.replace("/\\/play\\//i.test", "/\\/play\\/|\\/fast\\//i.test")
        notes.append("origin test /fast")

    # Accept VidFast playing boolean if still raw paused-only
    old = "msg.data?.paused??!0"
    # minified variants vary; leave if not found

    return s, notes


def main() -> None:
    targets = sorted(ROOT.glob("4809-*.js")) + sorted(ROOT.glob("9915-*.js"))
    # also server chunk if present
    server = pathlib.Path("/var/www/chillflix.pw/.next-embed48/server/chunks/7149.js")
    changed = []
    for p in targets:
        if ".bak" in p.name:
            continue
        s = p.read_text(encoding="utf-8", errors="replace")
        if "/play/embed/" not in s and "cf-play-" not in s and "/\\/play\\/" not in s:
            continue
        ns, notes = patch_text(s)
        if ns == s:
            continue
        bak = p.with_suffix(p.suffix + f".bak-pre-vidfast-{PCV}")
        if not bak.exists():
            bak.write_text(s, encoding="utf-8")
        p.write_text(ns, encoding="utf-8")
        changed.append(f"{p.name}: {', '.join(notes) or 'patched'}")

    if server.exists():
        s = server.read_text(encoding="utf-8", errors="replace")
        if "/play/embed/" in s or "cf-play-" in s:
            ns, notes = patch_text(s)
            if ns != s:
                bak = server.with_suffix(server.suffix + f".bak-pre-vidfast-{PCV}")
                if not bak.exists():
                    bak.write_text(s, encoding="utf-8")
                server.write_text(ns, encoding="utf-8")
                changed.append(f"server/7149.js: {', '.join(notes) or 'patched'}")

    # Also patch live source copies used for reference
    for src in [
        pathlib.Path("/var/www/chillflix.pw/components/player/BareVidyForcePlayer.tsx"),
        pathlib.Path("/var/www/chillflix.pw/ops/patches/BareVidyForcePlayer.tsx"),
    ]:
        if not src.exists():
            continue
        s = src.read_text(encoding="utf-8", errors="replace")
        if "/play/embed/" in s:
            ns = s.replace("/play/embed/movie/", "/fast/movie/").replace(
                "/play/embed/tv/", "/fast/tv/"
            )
            # Prefer VidFast query defaults if still old builder
            if "autoPlay" not in ns and "buildVid" in ns:
                pass
            src.write_text(ns, encoding="utf-8")
            changed.append(f"src {src}")

    PCV_CONF.write_text(
        f"""# Managed embed48 vidfast force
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
