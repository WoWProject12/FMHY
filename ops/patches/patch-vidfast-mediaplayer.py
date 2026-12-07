#!/usr/bin/env python3
"""Hotpatch 9915: VidFast PLAYER_EVENT sync, Sources seed, seek startAt, no blank pause."""
from __future__ import annotations

import pathlib
import subprocess
import time

PCV = f"vffull{time.strftime('%Y%m%dT%H%M%SZ')}"
FILES = [
    pathlib.Path(
        "/var/www/chillflix.pw/.next-embed48/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"
    ),
    pathlib.Path(
        "/var/www/chillflix.pw/.next-embed48/static/chunks/9915-10f4cae6f324b3a8.js"
    ),
]
PCV_CONF = pathlib.Path("/etc/nginx/snippets/chillflix-player-pcv.conf")
CLEAN_BAK_SUFFIX = ".bak-pre-vfsrc20261207T062210Z"

SEED_HELPER = r"""window.__cfSeedVidfastSources=function(url){try{var names=["alfa","bravo","charlie","delta","echo","fox","golf","hotel"];var active="alfa";try{active=String(new URL(String(url||""),location.origin).searchParams.get("server")||"alfa").toLowerCase()}catch(e){}window.__cfPlaySources=names.map(function(n,i){return{id:"cfplay-"+i,label:n.charAt(0).toUpperCase()+n.slice(1),quality:n.charAt(0).toUpperCase()+n.slice(1),provider:n,providerId:n,active:n===active}});window.__cfPlayProviders=names.slice();var hit=window.__cfPlaySources.find(function(x){return x.active});window.__cfPlaySourceId=hit?hit.id:window.__cfPlaySources[0].id;window.__cfPlayRev=(window.__cfPlayRev|0)+1}catch(e){}};window.__cfRetargetVidfastServer=function(srv){try{var f=document.querySelector('iframe[src*="vidfast"],iframe[src*="/fast/"]');if(!f||!f.src||f.src==="about:blank")return;var u=new URL(f.src,location.origin);u.searchParams.set("server",String(srv||"alfa").toLowerCase());f.src=u.toString();window.__cfSeedVidfastSources(f.src)}catch(e){}};window.__cfIsVidfastDirect=function(url){try{url=String(url||"");return /vidfast\.(pro|vc|ac)/i.test(url)&&!/\/fast\//i.test(url)}catch(e){return!1}};window.__cfSeekVidfastDirect=function(fr,fallbackUrl,t){try{var raw=(fr&&fr.src&&fr.src!=="about:blank")?fr.src:String(fallbackUrl||"");if(!raw)return!1;var u=new URL(raw,location.origin);u.searchParams.set("startAt",String(Math.max(0,Math.floor(Number(t)||0))));u.searchParams.set("autoplay","true");u.searchParams.set("autoPlay","true");if(fr)fr.src=u.toString();return!0}catch(e){return!1}};try{if(!document.getElementById("cf-movy-fs-css")){var _s=document.createElement("style");_s.id="cf-movy-fs-css";_s.textContent=".movy-embed-host:fullscreen,.movy-embed-host:-webkit-full-screen,:fullscreen .movy-embed-host,:-webkit-full-screen .movy-embed-host{position:fixed!important;inset:0!important;width:100vw!important;height:100vh!important;height:100dvh!important;max-width:none!important;max-height:none!important;margin:0!important;border:0!important;border-radius:0!important;z-index:2147483000!important;background:#000!important;overflow:hidden!important}.movy-embed-host iframe{position:absolute!important;inset:0!important;width:100%!important;height:100%!important;border:0!important;max-width:none!important;max-height:none!important}.movy-embed-host iframe[src*=\"vidfast\"],.movy-embed-host iframe[src*=\"/fast/\"]{inset:0!important;width:100%!important;height:100%!important;pointer-events:auto!important;z-index:1!important}.movy-embed-host:has(iframe[src*='vidfast'])::after,.movy-embed-host:has(iframe[src*='/fast/'])::after{content:'';position:absolute;left:0;right:0;bottom:0;z-index:2;height:calc(5.75rem + env(safe-area-inset-bottom,0px));background:#000;pointer-events:none}.movy-embed-host:has(iframe[src*='vidfast']) [data-movy-skin='1'],.movy-embed-host:has(iframe[src*='/fast/']) [data-movy-skin='1']{z-index:20!important}.movy-embed-host:has(iframe[src*='vidfast']) [data-movy-bottom='1'],.movy-embed-host:has(iframe[src*='/fast/']) [data-movy-bottom='1'],.movy-embed-host:has(iframe[src*='vidfast']) [class*='inset-x-0'][class*='bottom-0'],.movy-embed-host:has(iframe[src*='/fast/']) [class*='inset-x-0'][class*='bottom-0']{z-index:30!important;pointer-events:auto!important;background:#000!important}.movy-embed-host:has(iframe[src*='vidfast']) [aria-label='Back 10 seconds'],.movy-embed-host:has(iframe[src*='/fast/']) [aria-label='Back 10 seconds'],.movy-embed-host:has(iframe[src*='vidfast']) [aria-label='Forward 10 seconds'],.movy-embed-host:has(iframe[src*='/fast/']) [aria-label='Forward 10 seconds'],.movy-embed-host:has(iframe[src*='vidfast']) [aria-label='Play'],.movy-embed-host:has(iframe[src*='/fast/']) [aria-label='Play'],.movy-embed-host:has(iframe[src*='vidfast']) [aria-label='Pause'],.movy-embed-host:has(iframe[src*='/fast/']) [aria-label='Pause']{display:none!important}body:fullscreen,body:-webkit-full-screen,html:fullscreen,html:-webkit-full-screen{background:#000!important;margin:0!important;overflow:hidden!important}body:fullscreen #__next,body:-webkit-full-screen #__next,:fullscreen #__next{height:100%!important;min-height:100%!important}";(document.head||document.documentElement).appendChild(_s)}}catch(_fs){}"""


def install_helpers(s: str, notes: list[str]) -> str:
    markers = ("(self.webpackChunk", "self.webpackChunk", "(globalThis.webpackChunk")
    if s.startswith('"use strict";'):
        body = s[len('"use strict";') :]
        cut = -1
        if body.startswith("window.__cf"):
            for m in markers:
                idx = body.find(m, 100)
                if idx > 0:
                    cut = idx
                    break
        if cut > 0:
            body = body[cut:]
        s = '"use strict";' + SEED_HELPER + body
        notes.append("helpers")
        return s
    s = SEED_HELPER + s
    notes.append("helpers prepended")
    return s


def patch(s: str) -> tuple[str, list[str]]:
    notes: list[str] = []
    s = install_helpers(s, notes)

    # --- PLAYER_EVENT: allow VidFast origins + all transport events + playing field ---
    old_origin = (
        'if("https://www.vidy.st"!==e.origin&&"https://vidy.st"!==e.origin&&'
        "e.origin!==window.location.origin)return;"
    )
    new_origin = (
        'if("https://www.vidy.st"!==e.origin&&"https://vidy.st"!==e.origin&&'
        '"https://www.vidfast.pro"!==e.origin&&"https://vidfast.pro"!==e.origin&&'
        '"https://vidfast.vc"!==e.origin&&"https://www.vidfast.vc"!==e.origin&&'
        "e.origin!==window.location.origin&&"
        '!/vidfast\\.(pro|vc|ac)/i.test(String(D.url||""))&&'
        '!/\\/fast\\//i.test(String(D.url||""))&&'
        '!/\\/play\\//i.test(String(D.url||"")))return;'
    )
    if old_origin in s:
        s = s.replace(old_origin, new_origin, 1)
        notes.append("vidfast origins")

    old_evt = (
        'if((null==a?void 0:a.type)!=="PLAYER_EVENT"||'
        '(null===(t=a.data)||void 0===t?void 0:t.event)!=="timeupdate")return;'
    )
    new_evt = (
        'if((null==a?void 0:a.type)!=="PLAYER_EVENT")return;'
        'var _evt=String((null===(t=a.data)||void 0===t?void 0:t.event)||"");'
        'if(!(_evt==="timeupdate"||_evt==="play"||_evt==="pause"||_evt==="seeked"||_evt==="playerstatus"))return;'
    )
    if old_evt in s:
        s = s.replace(old_evt, new_evt, 1)
        notes.append("accept play/pause/seeked/status")

    # VidFast uses player_progress / player_duration on some events.
    old_time = (
        "let s=Number(null===(r=a.data)||void 0===r?void 0:r.currentTime)||0,"
        "o=Number(null===(n=a.data)||void 0===n?void 0:n.duration)||0;"
    )
    new_time = (
        "let _pd=a.data||{},"
        "s=Number(_pd.currentTime!=null?_pd.currentTime:_pd.player_progress)||0,"
        "o=Number(_pd.duration!=null?_pd.duration:_pd.player_duration)||0;"
    )
    if old_time in s and "player_progress" not in s[s.find("PLAYER_EVENT") : s.find("PLAYER_EVENT") + 900]:
        s = s.replace(old_time, new_time, 1)
        notes.append("player_progress fields")

    # Replace paused-only isPlaying + auto-force-play with playing-aware sync
    old_playstate = (
        "o>0&&t7(o),t3(s),tF(!(null==a.data?void 0:a.data.paused)),"
        "(!!(null==a.data?void 0:a.data.ready)||s>0.15||(!(null==a.data?void 0:a.data.paused)&&o>1))"
        "&&(tH(!1),null===(i=tp.current)||void 0===i||i.call(tp,{currentTime:s,bufferedSeconds:Math.max(1,s+1)}),"
        "(!(null==a.data?void 0:a.data.paused))||(function(){try{var fr=e5.current&&e5.current.querySelector(\"iframe\");"
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"play"},"*")}catch(e){}})());'
    )
    new_playstate = (
        "o>0&&t7(o);"
        "t3(s);"
        "var _hasPS=typeof (null==a.data?void 0:a.data.paused)===\"boolean\"||"
        "typeof (null==a.data?void 0:a.data.playing)===\"boolean\"||_evt===\"play\"||_evt===\"pause\";"
        "var _paused=typeof (null==a.data?void 0:a.data.paused)===\"boolean\"?(null==a.data?void 0:a.data.paused):"
        "typeof (null==a.data?void 0:a.data.playing)===\"boolean\"?!(null==a.data?void 0:a.data.playing):"
        "_evt===\"pause\"?!0:_evt===\"play\"?!1:!1;"
        "if(_hasPS)tF(!_paused);"
        "(!!(null==a.data?void 0:a.data.ready)||s>0.15||o>1||_evt===\"play\"||_evt===\"timeupdate\"||_evt===\"playerstatus\")"
        "&&(tH(!1),tq(!_paused||s>0.15),null===(i=tp.current)||void 0===i||i.call(tp,{currentTime:s,bufferedSeconds:Math.max(1,s+1)}));"
    )
    if old_playstate in s:
        s = s.replace(old_playstate, new_playstate, 1)
        notes.append("PLAYER_EVENT playing sync, no auto-play")

    # Seed sources
    old_src = (
        "sources:(D.videasyPlayerSurface&&window.__cfPlaySources&&"
        "window.__cfPlaySources.length?window.__cfPlaySources:H)"
    )
    new_src = (
        "sources:(D.videasyPlayerSurface?(window.__cfPlaySources&&window.__cfPlaySources.length?"
        "window.__cfPlaySources:(window.__cfSeedVidfastSources&&window.__cfSeedVidfastSources(D.url),"
        "window.__cfPlaySources&&window.__cfPlaySources.length?window.__cfPlaySources:H)):H)"
    )
    if old_src in s and "__cfSeedVidfastSources&&window.__cfSeedVidfastSources(D.url)" not in s:
        s = s.replace(old_src, new_src, 1)
        notes.append("seed sources")

    # Partner iframe pe-auto — VidFast center −10/pause/+10 must receive taps.
    old_pe_none = (
        'videasyPlayerSurface?"h-full w-full border-0 bg-black pointer-events-none"'
        ':"h-full w-full border-0 bg-black"'
    )
    new_pe_open = (
        'videasyPlayerSurface?"h-full w-full border-0 bg-black"'
        ':"h-full w-full border-0 bg-black"'
    )
    if old_pe_none in s:
        s = s.replace(old_pe_none, new_pe_open, 1)
        notes.append("iframe pe-auto for partner center")
    # Do NOT collapse to a bare string — that leaves a dangling `D.` (`D."h-full..."`)
    # and blows up the whole chunk with Unexpected string.

    # pickSource / switchProvider retarget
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

    old_sw = 'postMessage({type:"cfplay",action:"switchProvider",provider:String(id)},"*");'
    if old_sw in s and "__cfRetargetVidfastServer(String(id))" not in s:
        s = s.replace(
            old_sw,
            old_sw + "try{window.__cfRetargetVidfastServer(String(id))}catch(_e){}",
            1,
        )
        notes.append("switchProvider retarget")

    for a in [
        'postMessage({type:"cfplay",action:"switchProvider",provider:pid},"*")',
        'postMessage({type:"cfplay",action:"switchProvider",provider:String(pid)},"*")',
    ]:
        if a in s and "__cfRetargetVidfastServer(pid)" not in s:
            s = s.replace(a, a + ";try{window.__cfRetargetVidfastServer(pid)}catch(_e){}", 1)
            notes.append("requestProvider retarget")
            break

    # Seek: startAt remount for direct
    old_seek = (
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"seek",time:l},"*");'
        "t8.current=l;"
    )
    new_seek = (
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"seek",time:l},"*");'
        'try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"seek",time:l},"*");'
        "if(window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect((fr&&fr.src)||D.url))"
        "window.__cfSeekVidfastDirect(fr,D.url,l);"
        'setTimeout(function(){try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"},"*")}catch(e){}},1200)'
        "}catch(_sk){}"
        "t8.current=l;"
    )
    if old_seek in s and "window.__cfSeekVidfastDirect(fr,D.url,l)" not in s:
        s = s.replace(old_seek, new_seek, 1)
        notes.append("seek startAt remount")

    # playPause baseline (non-direct) — remount path applied later after helpers exist
    old_pp = (
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"playPause"},"*");'
        "tF(function(p){return!p});"
    )
    new_pp = (
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"playPause"},"*");'
        'try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"},"*");'
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:t_?"pause":"play"},"*")'
        "}catch(_gs){}"
        "if(!(window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect((fr&&fr.src)||D.url)))"
        "tF(function(p){return!p});"
    )
    if (
        old_pp in s
        and 'command:"getStatus"' not in s[s.find(old_pp) : s.find(old_pp) + 280]
        and "_np=!t_" not in s
    ):
        s = s.replace(old_pp, new_pp, 1)
        notes.append("playPause via getStatus/PLAYER_EVENT")

    # getStatus poll on partner surface effect cleanup
    old_listen = (
        'return window.addEventListener("message",e),()=>window.removeEventListener("message",e)},'
        "[D.videasyPlayerSurface,D.id]"
    )
    new_listen = (
        'try{window.__cfStatusPoll&&clearInterval(window.__cfStatusPoll);'
        'window.__cfStatusPoll=setInterval(function(){try{var f=document.querySelector('
        '\'iframe[src*="vidfast"],iframe[src*="/fast/"]\');'
        'if(f&&f.contentWindow&&f.src&&f.src!=="about:blank")'
        'f.contentWindow.postMessage({command:"getStatus"},"*")}catch(_p){}},1000)}catch(_i){}'
        'return window.addEventListener("message",e),'
        "()=>{try{window.__cfStatusPoll&&clearInterval(window.__cfStatusPoll)}catch(_c){}"
        'window.removeEventListener("message",e)}},'
        "[D.videasyPlayerSurface,D.id]"
    )
    if old_listen in s and "__cfStatusPoll" not in s:
        s = s.replace(old_listen, new_listen, 1)
        notes.append("getStatus poll")

    # Hide Movy center −10/pause/+10 on partner — use VidFast's own center controls.
    if "hideTransportControls:D.videasyPlayerSurface?!1:" in s:
        s = s.replace(
            "hideTransportControls:D.videasyPlayerSurface?!1:",
            "hideTransportControls:D.videasyPlayerSurface?!0:",
            1,
        )
        notes.append("hide Movy center transport")
    elif "hideTransportControls:D.videasyPlayerSurface?!!tO&&!(t4>.5):" in s:
        s = s.replace(
            "hideTransportControls:D.videasyPlayerSurface?!!tO&&!(t4>.5):",
            "hideTransportControls:D.videasyPlayerSurface?!0:",
            1,
        )
        notes.append("hide Movy center transport")

    # nM = controlsOverlayVisible — force true for videasy
    if ",nM=D.videasyPlayerSurface||rc||!t_||nR;" not in s:
        if ",nM=rc||!t_||nR;" in s:
            s = s.replace(
                ",nM=rc||!t_||nR;",
                ",nM=D.videasyPlayerSurface||rc||!t_||nR;",
                1,
            )
            notes.append("chrome always on for videasy")

    # Skip 3s auto-hide timer on partner surface
    old_timer = (
        "rd(!0),tu.current&&clearTimeout(tu.current),r2.current||"
        "(tu.current=window.setTimeout(()=>rd(!1),3e3))"
    )
    new_timer = (
        "rd(!0),tu.current&&clearTimeout(tu.current),"
        "D.videasyPlayerSurface||r2.current||"
        "(tu.current=window.setTimeout(()=>rd(!1),3e3))"
    )
    if old_timer in s and "D.videasyPlayerSurface||r2.current||" not in s:
        s = s.replace(old_timer, new_timer, 1)
        notes.append("no auto-hide on partner")

    # Drop Movy "Starting playback…" overlay — partner already shows FETCHING.
    old_start = (
        "!tO||t_||!(t4<.15)||tZ||np>.5||t8.current>.5?null:"
        '(0,n.jsxs)("div",{className:"pointer-events-none absolute inset-0 z-10 bg-black/60"'
    )
    new_start = (
        "!tO||t_||!(t4<.15)||tZ||np>.5||t8.current>.5||D.videasyPlayerSurface?null:"
        '(0,n.jsxs)("div",{className:"pointer-events-none absolute inset-0 z-10 bg-black/60"'
    )
    if old_start in s and "t8.current>.5||D.videasyPlayerSurface?null:" not in s:
        s = s.replace(old_start, new_start, 1)
        notes.append("hide starting playback on partner")

    # Direct play/pause: remount with startAt + autoplay flag (stubs ignore commands)
    old_pp_block = (
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"playPause"},"*");'
        'try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"},"*");'
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:t_?"pause":"play"},"*")'
        "}catch(_gs){}"
        "if(!(window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect((fr&&fr.src)||D.url)))"
        "tF(function(p){return!p});"
    )
    new_pp_block = (
        'try{if(window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect((fr&&fr.src)||D.url)){'
        'var _raw=(fr&&fr.src&&fr.src!=="about:blank")?fr.src:String(D.url||"");'
        "var _u=new URL(_raw,location.origin);"
        "var _t=Math.max(0,Math.floor(Number(t4)||0));"
        'if(_t>0)_u.searchParams.set("startAt",String(_t));'
        "var _np=!t_;"
        '_u.searchParams.set("autoplay",_np?"true":"false");'
        '_u.searchParams.set("autoPlay",_np?"true":"false");'
        "if(fr)fr.src=_u.toString();tF(_np);rd(!0);"
        "}else{"
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"playPause"},"*");'
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"},"*");'
        'fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:t_?"pause":"play"},"*");'
        "tF(function(p){return!p})"
        "}}catch(_gs){}"
    )
    if old_pp_block in s:
        s = s.replace(old_pp_block, new_pp_block, 1)
        notes.append("direct playPause remount")
    elif (
        'action:"playPause"},"*");try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"}'
        in s
        and "autoPlay\",_np" not in s
        and "_np=!t_" not in s
    ):
        # try looser replace of the try/getStatus block only when helpers exist
        loose_old = (
            'try{fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:"getStatus"},"*");'
            'fr&&fr.contentWindow&&fr.contentWindow.postMessage({command:t_?"pause":"play"},"*")'
            "}catch(_gs){}"
            "if(!(window.__cfIsVidfastDirect&&window.__cfIsVidfastDirect((fr&&fr.src)||D.url)))"
            "tF(function(p){return!p});"
        )
        if loose_old in s:
            s = s.replace(
                'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"playPause"},"*");'
                + loose_old,
                new_pp_block,
                1,
            )
            notes.append("direct playPause remount")

    # Movy owns center transport — solid discs cover partner −10/pause/+10.
    play_variants = [
        '"aria-label":e.isPlaying?"Pause":"Play",className:"pointer-events-none grid h-16 w-16 place-items-center text-[#f6f1e8] active:scale-95"',
        '"aria-label":e.isPlaying?"Pause":"Play",className:"pointer-events-auto grid h-16 w-16 place-items-center text-[#f6f1e8] active:scale-95"',
        '"aria-label":e.isPlaying?"Pause":"Play",className:"grid h-16 w-16 place-items-center text-[#f6f1e8] active:scale-95"',
        '"aria-label":e.isPlaying?"Pause":"Play",className:"pointer-events-auto grid h-20 w-20 place-items-center rounded-full bg-[#100c09]/92 text-[#f6f1e8] active:scale-95"',
    ]
    play_own = (
        '"aria-label":e.isPlaying?"Pause":"Play",className:"pointer-events-auto grid h-20 w-20 place-items-center rounded-full bg-[#100c09]/92 text-[#f6f1e8] active:scale-95"'
    )
    for play_pass in play_variants:
        if play_pass in s and play_pass != play_own:
            s = s.replace(play_pass, play_own, 1)
            notes.append("play solid disc")
            break

    row_old = (
        'className:"".concat(e6?"pointer-events-none":"pointer-events-auto"," absolute left-1/2 top-1/2 z-[1] flex -translate-x-1/2 -translate-y-1/2 items-center gap-7")'
    )
    row_new = (
        'className:"pointer-events-none absolute left-1/2 top-1/2 z-[1] flex -translate-x-1/2 -translate-y-1/2 items-center gap-7"'
    )
    if row_old in s:
        s = s.replace(row_old, row_new, 1)
        notes.append("center row shell pe-none")

    for label, old_c, new_c in [
        (
            "back10",
            '"aria-label":"Back 10 seconds",className:"text-[15px]',
            '"aria-label":"Back 10 seconds",className:"pointer-events-auto grid h-14 w-14 place-items-center rounded-full bg-[#100c09]/90 text-[15px]',
        ),
        (
            "back10b",
            '"aria-label":"Back 10 seconds",className:"pointer-events-auto text-[15px]',
            '"aria-label":"Back 10 seconds",className:"pointer-events-auto grid h-14 w-14 place-items-center rounded-full bg-[#100c09]/90 text-[15px]',
        ),
        (
            "fwd10",
            '"aria-label":"Forward 10 seconds",className:"text-[15px]',
            '"aria-label":"Forward 10 seconds",className:"pointer-events-auto grid h-14 w-14 place-items-center rounded-full bg-[#100c09]/90 text-[15px]',
        ),
        (
            "fwd10b",
            '"aria-label":"Forward 10 seconds",className:"pointer-events-auto text-[15px]',
            '"aria-label":"Forward 10 seconds",className:"pointer-events-auto grid h-14 w-14 place-items-center rounded-full bg-[#100c09]/90 text-[15px]',
        ),
    ]:
        if old_c in s and new_c not in s:
            s = s.replace(old_c, new_c, 1)
            notes.append(label)

    # enabledProviderIds from seed
    if (
        "enabledProviderIds:D.videasyPlayerSurface&&window.__cfPlayProviders" not in s
        and "enabledProviderIds:eU" in s
    ):
        target = "enabledProviderIds:eU,mobileControlsTopInset:eV"
        if target in s:
            s = s.replace(
                target,
                "enabledProviderIds:D.videasyPlayerSurface&&window.__cfPlayProviders&&window.__cfPlayProviders.length?window.__cfPlayProviders:eU,mobileControlsTopInset:eV",
                1,
            )
            notes.append("enabledProviderIds from seed")

    # Strip parent black partner-masks — /fast wipeChrome removes chrome for real.
    if "data-cf-partner-mask" in s:
        import re as _re

        # children:[(0,n.jsx)("iframe",{...},D.id), mask, mask, ...]}):
        # → children:(0,n.jsx)("iframe",{...},D.id)}):
        m = _re.search(
            r'children:\[\(0,n\.jsx\)\("iframe",\{(.*?)\},D\.id\),'
            r'(?:D\.videasyPlayerSurface\?\(0,n\.jsx\)\("div",\{"aria-hidden":!0,'
            r'"data-cf-partner-mask":"[^"]+".*?\}\):null,?)+\]\}\):',
            s,
        )
        if m:
            s = (
                s[: m.start()]
                + 'children:(0,n.jsx)("iframe",{'
                + m.group(1)
                + "},D.id)}):"
                + s[m.end() :]
            )
            notes.append("removed partner black masks")
        else:
            # Fallback: drop mask JSX nodes only
            s2, nsub = _re.subn(
                r',?D\.videasyPlayerSurface\?\(0,n\.jsx\)\("div",\{"aria-hidden":!0,'
                r'"data-cf-partner-mask":"[^"]+".*?\}\):null',
                "",
                s,
                count=8,
            )
            if nsub:
                s = s2
                notes.append(f"stripped {nsub} partner masks")

    # Solid bottom pad — fully black out partner purple commands
    for old_grad in [
        'px-5 pb-[max(6px,env(safe-area-inset-bottom))] pt-2 md:px-8".concat(" bg-[#100c09]")',
        'px-5 pb-[max(6px,env(safe-area-inset-bottom))] pt-2 md:px-8".concat('
        '" bg-gradient-to-t from-[#100c09] from-35% via-[#100c09]/95 to-transparent")',
        'px-5 pb-[max(6px,env(safe-area-inset-bottom))] pt-2 md:px-8".concat('
        '" bg-gradient-to-t from-[#100c09]/90 via-[#100c09]/40 to-transparent")',
        'px-5 pb-[max(6px,env(safe-area-inset-bottom))] pt-2 md:px-8".concat('
        '" bg-gradient-to-t from-[#100c09] from-40% via-[#100c09]/88 to-transparent")',
        'bg-gradient-to-t from-[#100c09] from-40% via-[#100c09]/88 to-transparent',
        'bg-gradient-to-t from-[#100c09] via-[#100c09]/92 to-transparent',
        'bg-gradient-to-t from-[#100c09] via-[#100c09]/25 to-transparent',
        'bg-[#100c09]',
        '".concat(" bg-[#100c09]")',
    ]:
        if old_grad in s:
            if old_grad.startswith("px-5"):
                repl = 'px-5 pb-[max(6px,env(safe-area-inset-bottom))] pt-2 md:px-8".concat(" bg-black")'
            elif old_grad.startswith('".concat'):
                repl = '".concat(" bg-black")'
            else:
                repl = "bg-black"
            s = s.replace(old_grad, repl, 1)
            notes.append("solid bottom blackout")
            break

    return s, notes


def syntax_ok(path: pathlib.Path) -> bool:
    r = subprocess.run(
        ["node", "--check", str(path)], capture_output=True, text=True
    )
    if r.returncode != 0:
        print((r.stderr or r.stdout)[:800])
    return r.returncode == 0


def main() -> None:
    out = []
    for p in FILES:
        if not p.exists():
            out.append(f"missing {p}")
            continue
        clean = pathlib.Path(str(p) + CLEAN_BAK_SUFFIX)
        original = (
            clean.read_text(encoding="utf-8", errors="replace")
            if clean.exists()
            else p.read_text(encoding="utf-8", errors="replace")
        )
        if clean.exists():
            out.append(f"{p.name}: from clean bak")
        ns, notes = patch(original)
        bak = p.with_suffix(p.suffix + f".bak-pre-{PCV}")
        if not bak.exists():
            bak.write_text(
                p.read_text(encoding="utf-8", errors="replace"), encoding="utf-8"
            )
        p.write_text(ns, encoding="utf-8")
        if not syntax_ok(p):
            p.write_text(original, encoding="utf-8")
            out.append(f"{p.name}: SYNTAX FAIL — restored ({', '.join(notes)})")
            continue
        out.append(f"{p.name}: {', '.join(notes)}")

    PCV_CONF.write_text(
        f"""# Managed MediaPlayer vidfast PLAYER_EVENT sync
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
