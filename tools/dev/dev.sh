#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
if [[ -x "$HOME/.config/herd-lite/bin/php" ]]; then
    export PATH="$HOME/.config/herd-lite/bin:$PATH"
fi
block=${TDS_DEV_PORT_BLOCK:-8300}
if [[ ! "$block" =~ ^[1-9][0-9]{3}$ ]] || (( block < 8300 || block % 10 != 0 )); then
    echo 'TDS_DEV_PORT_BLOCK must be 8300 + 10 times your worker number.' >&2
    exit 2
fi
case "${1:-}" in
    --smoke)
        mode=smoke
        : "${TDS_DEMO_PASSWORD:?Set a disposable password for the smoke test}"
        ;;
    "") mode=dev ;;
    *) echo "Usage: $0 [--smoke]" >&2; exit 2 ;;
esac

binary="$root/runtime-data/downloads/frankenphp"
if [[ ! -x "$binary" ]]; then
    "$root/tools/dev/fetch-assets.sh" linux
fi
if [[ -z "${LARAVEL_PDF_CHROME_BINARY:-}" ]]; then
    shopt -s nullglob
    for browser in "${PLAYWRIGHT_BROWSERS_PATH:-$HOME/.cache/ms-playwright}"/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell; do
        if [[ -x "$browser" ]]; then
            LARAVEL_PDF_CHROME_BINARY=$browser
        fi
    done
    shopt -u nullglob
    export LARAVEL_PDF_CHROME_BINARY
fi

mkdir -p "$root/runtime-data/caddy" "$root/runtime-data/dev"
run_dir=$(mktemp -d "$root/runtime-data/dev/$mode.XXXXXX")
export TDS_CA_STORAGE="$root/runtime-data/caddy"
export TDS_BIND_ADDRESSES=127.0.0.1
export TDS_BUILD_VERSION
TDS_BUILD_VERSION=$(git -C "$root" describe --always --dirty)
export TDS_FRANKENPHP_VERSION
TDS_FRANKENPHP_VERSION=$("$binary" version | head -1)

# Local build artifacts keep Vite's dev server and its relaxed CSP out of the runtime.
for name in service-desk check-collect; do
    if [[ ! -f "$root/apps/$name/public/build/manifest.json" || -e "$root/apps/$name/public/hot" ]]; then
        echo "Build $name with npm run build and stop its Vite hot server first." >&2
        exit 1
    fi
done
pids=()
stop_servers() {
    if (( ${#pids[@]} > 0 )); then
        kill "${pids[@]}" 2>/dev/null || true
        wait "${pids[@]}" 2>/dev/null || true
    fi
}
trap stop_servers EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

start() {
    local name=$1 https_port=$2 http_port=${3:-}
    (
        cd "$root/apps/$name"
        export TDS_PUBLIC_ROOT="$PWD/public"
        export TDS_HTTPS_ORIGIN="https://$TDS_BIND_ADDRESSES:$https_port"
        export TDS_HTTPS_SITES="$TDS_HTTPS_ORIGIN"
        export APP_URL="$TDS_HTTPS_ORIGIN"
        if [[ "$name" == service-desk ]]; then
            export TDS_MOCK_FORM_ORIGIN="https://$TDS_BIND_ADDRESSES:$((block + 4))"
            export TDS_MOCK_SITES="$TDS_MOCK_FORM_ORIGIN"
            export TDS_MOCK_ROOT="$root/infra/mock-form"
            export TDS_DESIGN_ROOT="$root/packages/design"
            export TDS_KIOSK_ANCESTORS="$TDS_HTTPS_ORIGIN"
            export TDS_KIOSK_ORIGINS="$TDS_HTTPS_ORIGIN"
            export TDS_KIOSK_FRAME_ORIGINS="$TDS_MOCK_FORM_ORIGIN${TDS_KIOSK_FRAME_ORIGINS:+,$TDS_KIOSK_FRAME_ORIGINS}"
        fi
        if [[ -n "$http_port" ]]; then
            export TDS_HTTP_SITES="http://$TDS_BIND_ADDRESSES:$http_port"
            export TDS_MEMBER_ORIGINS="${TDS_MEMBER_ORIGINS:-$TDS_HTTP_SITES,$TDS_HTTPS_ORIGIN}"
            export PHP_INI_SCAN_DIR="$PWD/config"
        fi
        if [[ "$mode" == smoke ]]; then
            export APP_ENV=local APP_DEBUG=false APP_DEMO=true
            export DB_DATABASE="$run_dir/$name.sqlite"
            export LARAVEL_STORAGE_PATH="$run_dir/$name"
            mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,framework/{cache/data,sessions,views},logs}
            touch "$DB_DATABASE"
            export APP_KEY
            APP_KEY=$(php artisan key:generate --show --no-ansi)
            php artisan migrate --force --no-ansi
            php artisan db:seed --class=DemoSeeder --force --no-ansi
        fi
        exec "$binary" run --config "$root/infra/caddy/$name.Caddyfile" --adapter caddyfile
    ) >"$run_dir/$name.log" 2>&1 &
    pids+=("$!")
}

start service-desk "$((block + 1))"
# Wait for the first site to initialize the shared TLS authority before another process reads it.
deadline=$((SECONDS + 45))
until curl --insecure --silent --fail --max-time 1 "https://127.0.0.1:$((block + 1))/up" >/dev/null; do
    if ((SECONDS >= deadline)) || ! kill -0 "${pids[0]}" 2>/dev/null; then
        echo "Service Desk did not become ready. Runtime logs: $run_dir" >&2
        exit 1
    fi
    sleep 0.25
done
start check-collect "$((block + 2))" "$((block + 3))"
printf 'Service Desk: https://127.0.0.1:%d\n' "$((block + 1))"
printf 'Check Collect: https://127.0.0.1:%d · member HTTP: http://127.0.0.1:%d/s/\n' "$((block + 2))" "$((block + 3))"
printf 'Mock external form: https://127.0.0.1:%d/mock-form\n' "$((block + 4))"
printf 'Runtime logs: %s\n' "$run_dir"
wait -n "${pids[@]}"
