#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
selection=${1:-all}
case "$selection" in
    all|fonts|linux) ;;
    *) echo "Usage: $0 [all|fonts|linux]" >&2; exit 2 ;;
esac

fetch() (
    set -euo pipefail
    local key=$1 destination=$2 url checksum temporary
    read -r url checksum < <(python3 - "$key" <<'PY'
import json
import sys

with open("tools/runtime.lock.json", encoding="utf-8") as lock:
    entry = json.load(lock)
for key in sys.argv[1].split("."):
    entry = entry[key]
print(entry["url"], entry["sha256"])
PY
    )
    if [[ -f "$destination" ]] && printf '%s  %s\n' "$checksum" "$destination" | sha256sum --status -c; then
        printf 'Verified %s\n' "$destination"
        return
    fi
    mkdir -p "$(dirname "$destination")"
    temporary=$(mktemp "$destination.XXXXXX")
    trap 'rm -f "$temporary"' EXIT
    curl --fail --silent --show-error --location --retry 3 "$url" --output "$temporary"
    printf '%s  %s\n' "$checksum" "$temporary" | sha256sum --status -c
    chmod 0644 "$temporary"
    mv -f "$temporary" "$destination"
    printf 'Downloaded and verified %s\n' "$destination"
)

fetch fonts.regular packages/design/fonts/NotoSansCJKsc-Regular.otf
fetch fonts.bold packages/design/fonts/NotoSansCJKsc-Bold.otf
if [[ "$selection" != fonts ]]; then
    fetch composer runtime-data/downloads/composer.phar
    fetch frankenphp.linux-x86_64 runtime-data/downloads/frankenphp
    chmod +x runtime-data/downloads/frankenphp
fi
if [[ "$selection" == all ]]; then
    fetch frankenphp.windows-x64 runtime-data/downloads/frankenphp-windows-x86_64.zip
fi
