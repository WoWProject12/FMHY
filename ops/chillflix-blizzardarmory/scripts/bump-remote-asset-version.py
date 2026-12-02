#!/usr/bin/env python3
"""Update asset_version in a preserved remote config.php."""
from __future__ import annotations

import re
import sys
from pathlib import Path


def main() -> int:
    if len(sys.argv) != 3:
        print("usage: bump-remote-asset-version.py CONFIG.php VERSION", file=sys.stderr)
        return 2
    path = Path(sys.argv[1])
    ver = sys.argv[2]
    text = path.read_text()
    updated, count = re.subn(
        r'(["\']asset_version["\']\s*=>\s*)["\'][^"\']*["\']',
        rf'\1"{ver}"',
        text,
        count=1,
    )
    if not count:
        print("asset_version not found", file=sys.stderr)
        return 1
    path.write_text(updated)
    print(f"asset_version -> {ver}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
