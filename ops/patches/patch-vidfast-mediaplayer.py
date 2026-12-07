#!/usr/bin/env python3
"""Hotpatch 9915 MediaPlayer: seed VidFast sources + clickable iframe + server retarget + direct play/pause."""
from __future__ import annotations

import pathlib
import re
import subprocess
import time

PCV = f"vfspp{time.strftime('%Y%m%dT%H%M%SZ')}"
FILES = [
    pathlib.Path(
        "/var/www/chillflix.pw/.next-embed48/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"
    ),
    pathlib.Path(
        "/var/www/chillflix.pw/.next-embed48/static/chunks/9915-10f4cae6f324b3a8.js"
    ),
]
PCV_CONF = pathlib.Path("/etc/nginx/snippets/chillflix-player-pcv.conf")

SEED_HELPER = r"""window.__cfSeedVidfastSources=function(url){try{var names=["alfa","bravo","charlie","delta","echo","fox","golf","hotel"];var active="alfa";try{active=String(new URL(String(url||""),location.origin).searchParams.get("server")||"alfa").toLowerCase()}catch(e){}window.__cfPlaySources=names.map(function(n,i){return{id:"cfplay-"+i,label:n.charAt(0).toUpperCase()+n.slice(1),quality:n.charAt(0).toUpperCase()+n.slice(1),provider:n,providerId:n,active:n===active}});window.__cfPlayProviders=names.slice();var hit=window.__cfPlaySources.find(function(x){return x.active});window.__cfPlaySourceId=hit?hit.id:window.__cfPlaySources[0].id;window.__cfPlayRev=(window.__cfPlayRev|0)+1}catch(e){}};window.__cfRetargetVidfastServer=function(srv){try{var f=document.querySelector('iframe[src*="vidfast"],iframe[src*="/fast/"]');if(!f||!f.src)return;var u=new URL(f.src,location.origin);u.searchParams.set("server",String(srv||"alfa").toLowerCase());f.src=u.toString();window.__cfSeedVidfastSources(f.src)}catch(e){}};window.__cfIsVidfastDirect=function(url){try{url=String(url||"");return /vidfast\.(pro|vc|ac)/i.test(url)&&!/\/fast\//i.test(url)}catch(e){return!1}};window.__cfToggleVidfastDirect=function(fr,wantPause,curTime){try{if(!fr)return!1;if(wantPause){var src=fr.src;if(src&&src!=="about:blank"){fr.dataset.cfResumeSrc=src;fr.dataset.cfResumeAt=String(Math.max(0,Math.floor(Number(curTime)||0)))}fr.src="about:blank";return!0}var resume=fr.dataset.cfResumeSrc||fr.src||"";if(!resume||resume==="about:blank")return!1;var at=Number(fr.dataset.cfResumeAt||curTime||0);var u=new URL(resume,location.origin);if(at>0.5)u.searchParams.set("startAt",String(Math.floor(at)));u.searchParams.set("autoplay","true");u.searchParams.set("autoPlay","true");fr.src=u.toString();return!0}catch(e){return!1}};"""


def install_helpers(s: str, notes: list[str]) -> str:
    if "window.__cfToggleVidfastDirect=function" in s:
        return s

    # Prefer cutting back to the webpack/runtime body, then install a fresh helper block.
    markers = (
        "(self.webpackChunk",
        "self.webpackChunk",
        "(globalThis.webpackChunk",
        "(globalThis.",
        "(self.",
        "(()=>{",
        "(function(",
    )
    if s.startswith('"use strict";'):
        body = s[len('"use strict";') :]
        cut = -1
        # If helpers already prefix the file, find first real module marker after them
        search_from = 0
        if body.startswith("window.__cf"):
            search_from = 0
        for m in markers:
            idx = body.find(m, search_from)
            # Ignore tiny false hits inside helper strings
            if idx >= 0 and (idx > 50 or not body.startswith("window.__cf")):
                # When helpers are present, marker should be after them
                if body.startswith("window.__cf") and idx < 200:
                    continue
                cut = idx
                break
        if body.startswith("window.__cf"):
            # Find first marker that isn't inside the helper block — helpers are < ~2.5kb
            for m in markers:
                idx = body.find(m, 100)
                if idx > 0:
                    cut = idx
                    break
        if cut > 0:
            body = body[cut:]
        s = '"use strict";' + SEED_HELPER + body
        notes.append("installed helpers at preamble")
        return s

    s = SEED_HELPER + s
    notes.append("prepended helpers")
    return s


def patch(s: str) -> tuple[str, list[str]]:
    notes: list[str] = []
    s = install_helpers(s, notes)

    # Seed when surface sources are read empty
    old = (
        "sources:(D.videasyPlayerSurface&&window.__cfPlaySources&&"
        "window.__cfPlaySources.length?window.__cfPlaySources:H)"
    )
    new = (
        "sources:(D.videasyPlayerSurface?(window.__cfPlaySources&&window.__cfPlaySources.length?"
        "window.__cfPlaySources:(window.__cfSeedVidfastSources&&window.__cfSeedVidfastSources(D.url),"
        "window.__cfPlaySources&&window.__cfPlaySources.length?window.__cfPlaySources:H)):H)"
    )
    if old in s and "__cfSeedVidfastSources&&window.__cfSeedVidfastSources(D.url)" not in s:
        s = s.replace(old, new, 1)
        notes.append("seed on sources render")

    # Clickable iframe under Movy for direct VidFast
    old_pe = (
        'videasyPlayerSurface?"h-full w-full border-0 bg-black pointer-events-none"'
        ':"h-full w-full border-0 bg-black"'
    )
    new_pe = (
        'videasyPlayerSurface?"h-full w-full border-0 bg-black"'
        ':"h-full w-full border-0 bg-black"'
    )
    if old_pe in s:
        s = s.replace(old_pe, new_pe, 1)
        notes.append("iframe clickable")

    # Retarget on pickSource
    old_pick = (
        'postMessage({type:"cfplay",action:"pickSource",index:ix},"*");'
        "window.__cfPlaySourceId=String(id);"
    )
    new_pick = (
        'postMessage({type:"cfplay",action:"pickSource",index:ix},"*");'
        "window.__cfPlaySourceId=String(id);"
        'try{var _row=(window.__cfPlaySources||[]).find(function(x){return x.id===String(id)});'
        "if(_row&&_row.provider)window.__cfRetargetVidfastServer(_row.provider)}catch(_e){}"
    )
    if old_pick in s and "__cfRetargetVidfastServer(_row" not in s:
        s = s.replace(old_pick, new_pick, 1)
        notes.append("pickSource retarget")

    # Retarget on switchProvider
    old_sw = 'postMessage({type:"cfplay",action:"switchProvider",provider:String(id)},"*");'
    new_sw = (
        'postMessage({type:"cfplay",action:"switchProvider",provider:String(id)},"*");'
        "try{window.__cfRetargetVidfastServer(String(id))}catch(_e){}"
    )
    if old_sw in s and "__cfRetargetVidfastServer(String(id))" not in s:
        s = s.replace(old_sw, new_sw, 1)
        notes.append("switchProvider retarget")

    for a in [
        'postMessage({type:"cfplay",action:"switchProvider",provider:pid},"*")',
        'postMessage({type:"cfplay",action:"switchProvider",provider:String(pid)},"*")',
    ]:
        if (
            a in s
            and "__cfRetargetVidfastServer(pid)" not in s
            and "__cfRetargetVidfastServer(String(pid))" not in s
        ):
            s = s.replace(
                a,
                a + ";try{window.__cfRetargetVidfastServer(pid)}catch(_e){}",
                1,
            )
            notes.append("requestProvider retarget")
            break

    # Direct play/pause: unload iframe to pause, restore with startAt to play
    if "window.__cfToggleVidfastDirect(fr,pausing" not in s:
        loose = (
            'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",'
            'action:"playPause"},"*");tF(function(p){return!p});}catch(eP){}return;}'
        )
        loose_new = (
            "if(fr&&window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect(fr.src||D.url)){"
            "var pausing=!!t_;window.__cfToggleVidfastDirect(fr,pausing,t4);tF(!pausing);"
            "}else{fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:\"cfplay\","
            'action:"playPause"},"*");tF(function(p){return!p});}'
            "}catch(eP){}return;}"
        )
        if loose in s:
            s = s.replace(loose, loose_new, 1)
            notes.append("direct unload/resume playPause")

    # Always show transport over partner surface
    old_hide = "hideTransportControls:D.videasyPlayerSurface?!!tO&&!(t4>.5):"
    new_hide = "hideTransportControls:D.videasyPlayerSurface?!1:"
    if old_hide in s:
        s = s.replace(old_hide, new_hide, 1)
        notes.append("always show transport")

    # Don't force-hide chrome overlay while partner is loading
    old_show = "show:D.videasyPlayerSurface&&tO&&t4<.5?!1:nM"
    new_show = "show:nM"
    if old_show in s:
        s = s.replace(old_show, new_show, 1)
        notes.append("chrome show not gated on partner load")

    return s, notes


def syntax_ok(path: pathlib.Path) -> bool:
    r = subprocess.run(
        ["node", "--check", str(path)],
        capture_output=True,
        text=True,
    )
    return r.returncode == 0


def main() -> None:
    out = []
    for p in FILES:
        if not p.exists():
            out.append(f"missing {p}")
            continue
        original = p.read_text(encoding="utf-8", errors="replace")
        ns, notes = patch(original)
        if ns == original:
            out.append(
                f"{p.name}: no changes ({', '.join(notes) if notes else 'nothing matched'})"
            )
            continue
        bak = p.with_suffix(p.suffix + f".bak-pre-{PCV}")
        if not bak.exists():
            bak.write_text(original, encoding="utf-8")
        p.write_text(ns, encoding="utf-8")
        if not syntax_ok(p):
            p.write_text(original, encoding="utf-8")
            out.append(f"{p.name}: SYNTAX FAIL — restored ({', '.join(notes)})")
            continue
        out.append(f"{p.name}: {', '.join(notes)}")

    PCV_CONF.write_text(
        f"""# Managed MediaPlayer vidfast sources + play/pause
sub_filter '.js"' '.js?pcv={PCV}"';
sub_filter ".js'" ".js?pcv={PCV}'";
sub_filter '.css"' '.css?pcv={PCV}"';
sub_filter ".css'" ".css?pcv={PCV}'";
""",
        encoding="utf-8",
    )
    out.append(f"pcv={PCV}")
    print("\n".join(out))


if __name__ == "__main__":
    main()
