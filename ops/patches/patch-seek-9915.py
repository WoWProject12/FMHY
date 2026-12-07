#!/usr/bin/env python3
"""Wire Movy timeline scrub → cfplay seek on videasy /play surface."""
from __future__ import annotations

import shutil
import subprocess
import time
from pathlib import Path

STAMP = time.strftime("%Y%m%dT%H%M%SZ")
PCV = f"cfplayseek{STAMP}"

PATHS = [
    Path("/var/www/chillflix.pw/.next-embed48/static/chunks/9915-10f4cae6f324b3a8.js"),
    Path("/var/www/chillflix.pw/.next-embed48/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"),
    Path("/var/www/chillflix.pw/.next-embed45/static/chunks/9915-10f4cae6f324b3a8.js"),
    Path("/var/www/chillflix.pw/.next-embed45/static/chunks/9915-titlemask-20261207T021124Z-cd1e.js"),
]

OLD = (
    "nk=(0,i.useCallback)(e=>{var t;if(eN||!e2.current)return;let r=e2.current,"
    "n=Math.max(0,Number.isFinite(e)?e:0),i=t9>1?Math.max(0,t9-.5):n,l=Math.min(n,i),"
    "a=!r.paused&&!r.ended;r.currentTime=l,t8.current=l,null===(t=th.current)||void 0===t||t.call(th,l),"
    "t3(l),tS(),a&&r.play().catch(()=>void 0)},[t9,tS,eN])"
)

NEW = (
    "nk=(0,i.useCallback)(e=>{var t;if(eN)return;"
    "let n=Math.max(0,Number.isFinite(e)?e:0),i=t9>1?Math.max(0,t9-.5):n,l=Math.min(n,i);"
    "if(e1&&D.videasyPlayerSurface){try{var fr=e5.current&&e5.current.querySelector(\"iframe\");"
    "fr&&fr.contentWindow&&fr.contentWindow.postMessage({type:\"cfplay\",action:\"seek\",time:l},\"*\");"
    "t8.current=l;null===(t=th.current)||void 0===t||t.call(th,l);t3(l);tS();}catch(eS){}return;}"
    "if(!e2.current)return;let r=e2.current,a=!r.paused&&!r.ended;"
    "r.currentTime=l,t8.current=l,null===(t=th.current)||void 0===t||t.call(th,l),"
    "t3(l),tS(),a&&r.play().catch(()=>void 0)},[t9,tS,eN,e1,D.videasyPlayerSurface])"
)


def main() -> None:
    for p in PATHS:
        if not p.exists():
            print("missing", p)
            continue
        s = p.read_text(encoding="utf-8", errors="ignore")
        if 'action:"seek",time:l' in s or "action:\"seek\",time:l" in s:
            print(p.name, "already seek-patched")
            continue
        if OLD not in s:
            print(p.name, "OLD pattern miss")
            i = s.find("nk=(0,i.useCallback)")
            print(repr(s[i : i + 280]) if i >= 0 else "no nk")
            continue
        shutil.copy2(p, str(p) + f".bak-seek-{STAMP}")
        s = s.replace(OLD, NEW, 1)
        p.write_text(s, encoding="utf-8")
        print(p.name, "OK", 'action:"seek"' in s or 'action:\\"seek\\"' in s)

    Path("/etc/nginx/snippets/chillflix-player-pcv.conf").write_text(
        f"# Managed embed48 cfplay seek\n"
        f'sub_filter \'.js"\' \'.js?pcv={PCV}"\';\n'
        f"sub_filter \".js'\" \".js?pcv={PCV}'\";\n"
        f'sub_filter \'.css"\' \'.css?pcv={PCV}"\';\n'
        f"sub_filter \".css'\" \".css?pcv={PCV}'\";\n",
        encoding="utf-8",
    )
    r = subprocess.run(["nginx", "-t"], capture_output=True, text=True)
    print(r.stderr)
    if r.returncode != 0:
        raise SystemExit("nginx -t failed")
    subprocess.run(["systemctl", "reload", "nginx"], check=True)
    print("NGINX_OK", PCV)


if __name__ == "__main__":
    main()
