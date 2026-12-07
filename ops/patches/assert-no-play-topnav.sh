#!/usr/bin/env bash
# Guard: embed page / dialog chunks must not hard-navigate top window to /play.
# Those redirects wipe Chillflix MediaPlayer chrome and surface "Something went wrong".
set -euo pipefail
ROOT="${1:-/var/www/chillflix.pw/.next-embed48/static/chunks}"
bad=0
while IFS= read -r -d '' f; do
  if grep -q 'location\.replace' "$f" && grep -q '/play/embed' "$f"; then
    echo "BAD top-nav to /play: $f"
    bad=1
  fi
done < <(find "$ROOT" -type f -name '*.js' -print0)
if [[ "$bad" -ne 0 ]]; then
  echo "Fail: found location.replace + /play/embed (use BareVidyForcePlayer iframe instead)"
  exit 1
fi
echo "OK: no /play top-navigation hotpatches under $ROOT"
