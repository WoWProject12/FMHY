#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")" && pwd)"
: "${SSHPASS:?SSHPASS required}"
HOST="${DEPLOY_HOST:-192.142.10.200}"
DEST="${DEPLOY_DEST:-/var/www/chillflix-blizzardarmory}"
rsync -az --delete \
  --exclude 'var/cache/*' \
  --exclude '.git' \
  --exclude 'config.php' \
  -e "sshpass -e ssh -o StrictHostKeyChecking=accept-new" \
  "$ROOT/" "root@${HOST}:${DEST}/"

# config.php is preserved (secrets), but asset_version must track the repo or
# browsers/CDN keep serving stale ?v= CSS/JS.
ASSET_VER="$(php -r '$c=include "'"$ROOT"'/config.php"; echo $c["asset_version"] ?? "";')"

sshpass -e ssh -o StrictHostKeyChecking=accept-new "root@${HOST}" \
  "mkdir -p ${DEST}/var/cache/{icons,display,mv,toys,mounts,spells,talents,characters}; \
   # Drop legacy negative display-id caches (failed Wowhead fetches stored as 0). \
   find ${DEST}/var/cache/display -type f -name '*.json' -exec grep -l '\"display_id\":0' {} + 2>/dev/null | xargs -r rm -f; \
   find ${DEST}/var/cache/characters -type f -name '*.json' -delete 2>/dev/null || true; \
   rm -f ${DEST}/var/cache/population/ifp-*.json ${DEST}/var/cache/ifp-*.json; \
   chown -R www-data:www-data ${DEST}; chmod -R ug+rwX ${DEST}/var/cache"

SITE_NAME="$(php -r '$c=include "'"$ROOT"'/config.php"; echo $c["site_name"] ?? "";')"

if [[ -n "${ASSET_VER}" ]]; then
  sshpass -e ssh -o StrictHostKeyChecking=accept-new "root@${HOST}" \
    "python3 ${DEST}/scripts/bump-remote-asset-version.py ${DEST}/config.php ${ASSET_VER}"
fi

if [[ -n "${SITE_NAME}" ]]; then
  sshpass -e ssh -o StrictHostKeyChecking=accept-new "root@${HOST}" \
    "python3 - <<'PY'
from pathlib import Path
import re
path = Path('${DEST}/config.php')
text = path.read_text()
updated, n = re.subn(
    r'([\"\\']site_name[\"\\']\\s*=>\\s*)[\"\\'][^\"\\']*[\"\\']',
    r'\\1\"${SITE_NAME}\"',
    text,
    count=1,
)
if n:
    path.write_text(updated)
    print('site_name -> ${SITE_NAME}')
else:
    print('site_name not found', flush=True)
PY"
fi

echo "Deployed to ${HOST}:${DEST} (config.php preserved, asset_version=${ASSET_VER})"
