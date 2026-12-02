#!/usr/bin/env bash
# Write only validated, aggregate Pest results to stdout.
set -euo pipefail
umask 077

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
if [[ -x "$HOME/.config/herd-lite/bin/php" ]]; then
    export PATH="$HOME/.config/herd-lite/bin:$PATH"
fi
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR
export GIT_CEILING_DIRECTORIES
GIT_CEILING_DIRECTORIES=$(dirname "$root")
export GIT_OPTIONAL_LOCKS=0
app=${1:-}
if [[ $# -ne 1 || ( "$app" != service-desk && "$app" != check-collect ) ]]; then
    echo "Usage: $0 <service-desk|check-collect>" >&2
    exit 2
fi

clean_head() {
    local sha status
    [[ -e "$root/.git" ]] || return 1
    sha=$(git -C "$root" rev-parse --verify 'HEAD^{commit}') || return 1
    [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || return 1
    status=$(git -C "$root" -c core.fsmonitor=false status --porcelain=v1 --untracked-files=normal) || return 1
    [[ -z "$status" && "$(git -C "$root" rev-parse --verify 'HEAD^{commit}')" == "$sha" ]] || return 1
    printf '%s\n' "$sha"
}

sha=$(clean_head) || { echo 'Evidence requires a clean Git checkout.' >&2; exit 2; }
scratch=$(mktemp -d)
trap 'rm -rf -- "$scratch"' EXIT
mkdir -p "$scratch"/storage/{app/private,framework/{cache/data,sessions,views},logs}
touch "$scratch/.env"
cd "$root/apps/$app"
if [[ ! -f vendor/bin/pest || ! -f public/build/manifest.json || -e public/hot ]]; then
    echo 'Install development dependencies, build frontend assets and stop the Vite hot server first.' >&2
    exit 2
fi

key=$(php -r 'echo "base64:", base64_encode(random_bytes(32));')
exit_code=0
env -i PATH="$PATH" HOME="$HOME" APP_ENV=testing APP_KEY="$key" APP_DEBUG=false \
    TDS_ENV_PATH="$scratch" LARAVEL_STORAGE_PATH="$scratch/storage" APP_CONFIG_CACHE="$scratch/config.php" \
    DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' \
    php -d memory_limit=512M vendor/bin/pest --configuration phpunit.xml --do-not-record-test-run-history \
        --fail-on-all-issues --do-not-fail-on-skipped --fail-on-empty-test-suite \
        --log-junit "$scratch/junit.xml" >"$scratch/pest.log" 2>&1 || exit_code=$?

if [[ "$(clean_head)" != "$sha" ]]; then
    echo 'The source checkout changed during the test run.' >&2
    exit 2
fi

python3 - "$scratch/junit.xml" "$app" "$sha" "$exit_code" <<'PY'
import json
from pathlib import Path
import sys
import xml.etree.ElementTree as ET

path, app, sha, exit_code_text = sys.argv[1:]
exit_code = int(exit_code_text)
try:
    # Binary validation fixtures can put invalid UTF-8 in JUnit test names.
    suites = ET.fromstring(Path(path).read_text(encoding="utf-8", errors="replace")).findall("testsuite")
    fields = ("tests", "failures", "errors", "skipped")
    if len(suites) != 1:
        raise ValueError
    counts = {field: int(suites[0].attrib[field]) for field in fields}
    if (
        exit_code not in (0, 1, 2)
        or any(not 0 <= value <= 1_000_000 for value in counts.values())
        or counts["tests"] == 0
        or counts["failures"] + counts["errors"] + counts["skipped"] > counts["tests"]
        or (exit_code == 0 and (counts["failures"] or counts["errors"] or counts["skipped"] == counts["tests"]))
    ):
        raise ValueError
except (OSError, ET.ParseError, KeyError, ValueError):
    sys.exit("Pest did not produce a valid aggregate test report.")

print(json.dumps({"schema": 1, "app": app, "source": "pest", "commit_sha": sha, "exit_code": exit_code, **counts}))
PY
