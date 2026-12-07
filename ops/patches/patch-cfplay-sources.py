#!/usr/bin/env python3
"""Hotpatch live 9915: partner sources → Movy PlayerSettings + play nudge."""
from __future__ import annotations

import shutil
import subprocess
import time
from pathlib import Path

STAMP = time.strftime("%Y%m%dT%H%M%SZ")
PCV = f"cfplaysources{STAMP}"

CHUNK_PATHS = [
    Path("/var/www/chillflix.pw/.next-embed48/static/chunks/9915-10f4cae6f324b3a8.js"),
    Path("/var/www/chillflix.pw/.next-embed48/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"),
    Path("/var/www/chillflix.pw/.next-embed45/static/chunks/9915-10f4cae6f324b3a8.js"),
    Path("/var/www/chillflix.pw/.next-embed45/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"),
]

OLD_SRCS = (
    'try{var srcs=(a.data&&a.data.sources)||[];if(srcs&&srcs.length){window.__cfPlaySources=srcs.map(function(x,i){var ix=Number.isFinite(Number(x.index))?Number(x.index):i;return{id:"cfplay-"+ix,label:String(x.label||("Server "+(ix+1))),provider:x.provider?String(x.provider):void 0,active:!!x.active}});var act=srcs.find(function(x){return x.active});window.__cfPlaySourceId=act?"cfplay-"+(Number.isFinite(Number(act.index))?Number(act.index):srcs.indexOf(act)):window.__cfPlaySourceId}}catch(eSrc){}'
)

NEW_SRCS = (
    'try{var srcs=(a.data&&a.data.sources)||[];'
    'var provs=(a.data&&a.data.providers)||[];'
    'if(provs&&provs.length){window.__cfPlayProviders=provs.map(function(p){return String(p||"").toLowerCase()}).filter(Boolean)}'
    'if(srcs&&srcs.length){window.__cfPlaySources=srcs.map(function(x,i){var ix=Number.isFinite(Number(x.index))?Number(x.index):i;var prov=x.provider?String(x.provider).toLowerCase():"";var lab=String(x.label||("Server "+(ix+1)));return{id:"cfplay-"+ix,label:lab,quality:lab,provider:prov||void 0,providerId:prov||("cfplay-"+ix),active:!!x.active}});'
    'var act=srcs.find(function(x){return x.active});window.__cfPlaySourceId=act?"cfplay-"+(Number.isFinite(Number(act.index))?Number(act.index):srcs.indexOf(act)):window.__cfPlaySourceId;'
    'var seen={},fromSrc=[];srcs.forEach(function(x){var p=String(x.provider||"").toLowerCase();if(p&&!seen[p]){seen[p]=1;fromSrc.push(p)}});'
    'if(fromSrc.length){var cur=window.__cfPlayProviders||[];fromSrc.forEach(function(p){if(cur.indexOf(p)<0)cur.push(p)});window.__cfPlayProviders=cur};'
    # Force a React re-render so Movy Sources picks up window.__cfPlay* globals
    # even when currentTime stays at 0 (cold start / autoplay block).
    'try{window.__cfPlayRev=(window.__cfPlayRev|0)+1;t3(s>0?s:1e-6*window.__cfPlayRev);if(a.data&&a.data.ready)tq(!0)}catch(eR){}}'
    '}catch(eSrc){}'
)

OLD_PROPS = (
    "showRealProviderNames:eZ,hiddenProviderIds:eq,enabledProviderIds:eU,mobileControlsTopInset:eV,parentHostedEmbed:eF,iframeEmbed:e1&&!D.videasyPlayerSurface"
)

NEW_PROPS = (
    "showRealProviderNames:D.videasyPlayerSurface?!0:eZ,"
    "hiddenProviderIds:D.videasyPlayerSurface?[]:eq,"
    "enabledProviderIds:D.videasyPlayerSurface&&window.__cfPlayProviders&&window.__cfPlayProviders.length?window.__cfPlayProviders:eU,"
    "mobileControlsTopInset:eV,parentHostedEmbed:eF||!!D.videasyPlayerSurface,iframeEmbed:e1&&!D.videasyPlayerSurface"
)

OLD_SELECT = (
    'onSelectSource:function(id){if(D.videasyPlayerSurface&&String(id).indexOf("cfplay-")===0){try{var fr=e5.current&&e5.current.querySelector("iframe");var ix=Number(String(id).slice(7));fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"pickSource",index:ix},"*");window.__cfPlaySourceId=String(id);}catch(e){}return;}if(Z)return Z(id);}'
)

NEW_SELECT = (
    'onSelectSource:function(id){if(D.videasyPlayerSurface&&String(id).indexOf("cfplay-")===0){try{var fr=e5.current&&e5.current.querySelector("iframe");var ix=Number(String(id).slice(7));fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"pickSource",index:ix},"*");window.__cfPlaySourceId=String(id);}catch(e){}return;}'
    'if(D.videasyPlayerSurface&&window.__cfPlayProviders&&window.__cfPlayProviders.indexOf(String(id))>=0){try{var fr2=e5.current&&e5.current.querySelector("iframe");fr2&&fr2.contentWindow&&fr2.contentWindow.postMessage({type:"cfplay",action:"switchProvider",provider:String(id)},"*");}catch(e2){}return;}'
    "if(Z)return Z(id);}"
)

# Display names for partner providers in Movy Sources sheet
OLD_REAL = '"02moviedownloader":"02MovieDownloader"}'
NEW_REAL = (
    '"02moviedownloader":"02MovieDownloader",'
    'titan:"Titan",lyra:"Lyra",orion:"Orion",nova:"Nova",ember:"Ember",atlas:"Atlas"}'
)

OLD_ONLOAD = (
    'onLoad:()=>{if(D.videasyPlayerSurface){try{var fr=e5.current&&e5.current.querySelector("iframe");'
    'fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:"cfplay",action:"getState"},"*");'
    "if(!window.cfUnstickPlay){window.cfUnstickPlay=1;setTimeout(function(){try{tH(!1);"
    'var f2=e5.current&&e5.current.querySelector("iframe");'
    'f2&&f2.contentWindow&&(f2.contentWindow.postMessage({type:"cfplay",action:"play"},"*"),'
    'f2.contentWindow.postMessage({type:"cfplay",action:"getState"},"*"))}catch(e1){}},1e4)}}catch(e0){}return;'
)

NEW_ONLOAD = (
    'onLoad:()=>{if(D.videasyPlayerSurface){try{var fr=e5.current&&e5.current.querySelector("iframe");'
    'fr&&fr.contentWindow&&(fr.contentWindow.postMessage({type:"cfplay",action:"getState"},"*"),'
    'fr.contentWindow.postMessage({type:"cfplay",action:"play"},"*"));'
    "if(!window.cfUnstickPlay){window.cfUnstickPlay=1;"
    "setTimeout(function(){try{tH(!1);"
    'var f2=e5.current&&e5.current.querySelector("iframe");'
    "if(f2&&f2.contentWindow){f2.contentWindow.postMessage({type:\"cfplay\",action:\"play\"},\"*\");"
    "f2.contentWindow.postMessage({type:\"cfplay\",action:\"getState\"},\"*\")}"
    "}catch(e1){}},5e3);"
    "setTimeout(function(){try{tH(!1);"
    'var f3=e5.current&&e5.current.querySelector("iframe");'
    "if(f3&&f3.contentWindow){f3.contentWindow.postMessage({type:\"cfplay\",action:\"play\"},\"*\");"
    "f3.contentWindow.postMessage({type:\"cfplay\",action:\"getState\"},\"*\")}"
    "}catch(e2){}},12e3)}"
    "}catch(e0){}return;"
)


def patch_one(path: Path) -> None:
    if not path.exists():
        print("missing", path)
        return
    s = path.read_text(encoding="utf-8", errors="ignore")
    if "providerId:prov||(" in s and "titan:\"Titan\"" in s and "__cfPlayProviders" in s:
        print(path, "already patched")
        return
    bak = Path(str(path) + f".bak-cfplaysources-{STAMP}")
    shutil.copy2(path, bak)
    print("backup", bak)

    missing = []
    for name, old in [
        ("srcs", OLD_SRCS),
        ("props", OLD_PROPS),
        ("select", OLD_SELECT),
        ("real", OLD_REAL),
        ("onload", OLD_ONLOAD),
    ]:
        if old not in s:
            missing.append(name)
    if missing:
        print(path, "MISSING patterns:", missing)
        # still try partial applies
    reps = [
        (OLD_SRCS, NEW_SRCS, "srcs"),
        (OLD_PROPS, NEW_PROPS, "props"),
        (OLD_SELECT, NEW_SELECT, "select"),
        (OLD_REAL, NEW_REAL, "real"),
        (OLD_ONLOAD, NEW_ONLOAD, "onload"),
    ]
    for old, new, name in reps:
        if old in s:
            s = s.replace(old, new, 1)
            print(path.name, "OK", name)
        else:
            print(path.name, "SKIP", name)

    path.write_text(s, encoding="utf-8")
    print(
        "wrote",
        path,
        "len",
        len(s),
        "hasProviders",
        "__cfPlayProviders" in s,
        "hasTitan",
        'titan:"Titan"' in s,
    )


def bump_pcv() -> None:
    pcv = Path("/etc/nginx/snippets/chillflix-player-pcv.conf")
    pcv.parent.mkdir(parents=True, exist_ok=True)
    pcv.write_text(
        f"# Managed embed48 cfplay sources → Movy PlayerSettings\n"
        f'sub_filter \'.js"\' \'.js?pcv={PCV}"\';\n'
        f"sub_filter \".js'\" \".js?pcv={PCV}'\";\n"
        f'sub_filter \'.css"\' \'.css?pcv={PCV}"\';\n'
        f"sub_filter \".css'\" \".css?pcv={PCV}'\";\n",
        encoding="utf-8",
    )
    print("pcv", PCV)
    r = subprocess.run(["nginx", "-t"], capture_output=True, text=True)
    print(r.stderr)
    if r.returncode != 0:
        raise SystemExit("nginx -t failed")
    subprocess.run(["systemctl", "reload", "nginx"], check=True)
    print("NGINX_OK")


def main() -> None:
    # Deduplicate by resolving same inode targets carefully — patch each existing path.
    seen: set[str] = set()
    for p in CHUNK_PATHS:
        key = str(p.resolve()) if p.exists() else str(p)
        if key in seen:
            continue
        seen.add(key)
        patch_one(p)
    bump_pcv()
    print("REMOTE_PATCH_OK", STAMP)


if __name__ == "__main__":
    main()
