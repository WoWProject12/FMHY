#!/bin/bash
# Keep WARP in local SOCKS proxy mode on :40000 (NovaHD/7Movies/boot depend on it).
set -e
systemctl is-active --quiet warp-svc || systemctl start warp-svc
warp-cli --accept-tos mode proxy >/dev/null 2>&1 || warp-cli --accept-tos set-mode proxy >/dev/null 2>&1 || true
warp-cli --accept-tos proxy-port 40000 >/dev/null 2>&1 || true
warp-cli --accept-tos connect >/dev/null 2>&1 || true
ss -ltn | grep -q ':40000' || exit 1
