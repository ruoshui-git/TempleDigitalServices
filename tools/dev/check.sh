#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
if [[ -x "$HOME/.config/herd-lite/bin/php" ]]; then
    export PATH="$HOME/.config/herd-lite/bin:$PATH"
fi

check() (
    cd "$root/apps/$1"
    printf '\n== %s ==\n' "$1"
    printf '\nMago format\n'
    vendor/bin/mago fmt --check
    printf '\nMago lint\n'
    vendor/bin/mago lint
    printf '\nLarastan level 6\n'
    vendor/bin/phpstan analyse --no-progress --memory-limit=512M
    printf '\nOxfmt\n'
    npm run format:check
    printf '\nOxlint\n'
    npm run lint
    printf '\nShared design format and lint\n'
    (
        cd "$root"
        "apps/$1/node_modules/.bin/oxfmt" --config "apps/$1/.oxfmtrc.json" --check packages/design
        "apps/$1/node_modules/.bin/oxlint" --config "apps/$1/.oxlintrc.json" --deny-warnings packages/design
    )
    printf '\nVue TypeScript\n'
    npm run types:check
    printf '\nPest\n'
    vendor/bin/pest --compact
)

case "${1:-}" in
    service-desk|check-collect) check "$1" ;;
    all) check service-desk; check check-collect ;;
    *) echo "Usage: $0 <service-desk|check-collect|all>" >&2; exit 2 ;;
esac
