#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
herd_bin="$HOME/.config/herd-lite/bin"
export PATH="$herd_bin:$PATH"
if ! command -v php >/dev/null || ! php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);'; then
    installer=$(mktemp)
    trap 'rm -f "$installer"' EXIT
    curl --fail --silent --show-error --location https://php.new/install/linux --output "$installer"
    bash "$installer"
fi
php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);' ||
    { echo 'PHP 8.5 is required.' >&2; exit 1; }
[[ "$(node -p 'process.versions.node.split(".")[0]')" == 26 ]] ||
    { echo 'Node.js 26 is required.' >&2; exit 1; }

"$root/tools/dev/fetch-assets.sh" linux
for name in service-desk check-collect; do
    (
        cd "$root/apps/$name"
        if [[ ! -f .env ]]; then
            cp .env.example .env
        fi
        php "$root/runtime-data/downloads/composer.phar" install --no-interaction --prefer-dist
        # An empty example key needs initializing. Preserve any existing local key.
        if grep -q '^APP_KEY=[[:space:]]*$' .env; then
            php artisan key:generate --force
        fi
        if [[ ! -f database/database.sqlite ]]; then
            touch database/database.sqlite
        fi
        php artisan migrate --force
        npm ci
        npm run build
    )
done
(cd "$root/tests/e2e" && npm ci)
