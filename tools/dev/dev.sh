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
    --demo) mode=demo ;;
    "") mode=dev ;;
    *) echo "Usage: $0 [--demo|--smoke]" >&2; exit 2 ;;
esac

member_http="http://127.0.0.1:$((block + 3))"
check_https="https://127.0.0.1:$((block + 2))"
default_member_origin=$check_https
if [[ "$mode" == smoke ]]; then
    default_member_origin=$member_http
fi
member_origin=${TDS_MEMBER_ORIGIN:-$default_member_origin}
member_origins=${TDS_MEMBER_ORIGINS:-$member_http,$check_https}
if [[ "$member_origin" != "$member_http" && "$member_origin" != "$check_https" ]]; then
    echo 'TDS_MEMBER_ORIGIN must exactly match a Check Collect loopback listener origin.' >&2
    exit 2
fi
IFS=, read -r -a origins <<< "$member_origins"
member_origin_allowed=false
for origin in "${origins[@]}"; do
    read -r origin extra <<< "$origin"
    if [[ "$origin" == "$member_origin" && -z "$extra" ]]; then
        member_origin_allowed=true
        break
    fi
done
if [[ "$member_origin_allowed" != true ]]; then
    echo 'TDS_MEMBER_ORIGIN must be included in TDS_MEMBER_ORIGINS.' >&2
    exit 2
fi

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
declare -A demo_passwords
if [[ "$mode" == demo ]]; then
    for name in service-desk check-collect; do
        app="$root/apps/$name"
        if [[ ! -f "$app/.env" || ! -f "$app/vendor/autoload.php" ]]; then
            echo "Set up $name with tools/dev/setup-wsl.sh before starting the demo." >&2
            exit 1
        fi
        demo_passwords[$name]=$(php "$root/tools/demo-password.php" "$app/vendor/autoload.php" "$app/.env")
    done
fi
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
            if [[ "$mode" == smoke ]]; then
                export TDS_CHMEETINGS_URL="$TDS_MOCK_FORM_ORIGIN/fictional/forms/sample"
                export TDS_KIOSK_FRAME_ORIGINS="$TDS_MOCK_FORM_ORIGIN"
            elif [[ "$mode" == demo ]]; then
                unset TDS_CHMEETINGS_URL
            fi
        fi
        if [[ -n "$http_port" ]]; then
            export TDS_HTTP_SITES="http://$TDS_BIND_ADDRESSES:$http_port"
            export TDS_MEMBER_ORIGIN="$member_origin" TDS_MEMBER_ORIGINS="$member_origins"
        fi
        if [[ "$mode" != dev ]]; then
            export APP_ENV=local APP_DEBUG=false APP_DEMO=true
            export DB_CONNECTION=sqlite DB_URL=''
            export TDS_ENV_PATH="$PWD"
            export DB_DATABASE="$run_dir/$name.sqlite"
            export LARAVEL_STORAGE_PATH="$run_dir/$name"
            export APP_CONFIG_CACHE="$run_dir/$name-config.php"
            unset APP_PREVIOUS_KEYS
            if [[ "$mode" == demo ]]; then
                export TDS_DEMO_PASSWORD="${demo_passwords[$name]}"
            fi
            mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,framework/{cache/data,sessions,views},logs}
            touch "$DB_DATABASE"
            export APP_KEY
            APP_KEY=$(php artisan key:generate --show --no-ansi)
            php artisan migrate --force --no-ansi
            php artisan db:seed --class=DemoSeeder --force --no-ansi
        fi
        if [[ "$name" == check-collect ]]; then
            slug_command=(artisan tds:demo-member-slug --no-ansi)
            if [[ "$mode" == dev ]]; then
                slug_command+=(--allow-missing)
            fi
            slug=$(php "${slug_command[@]}")
            if [[ "$slug" =~ ^[a-z2-7]{10}$ ]]; then
                printf '%s/s/%s\n' "$member_origin" "$slug" >"$run_dir/check-collect.member-url"
            elif [[ -n "$slug" || "$mode" != dev ]]; then
                echo 'Check Collect did not return a valid active collection location slug.' >&2
                exit 1
            fi
        fi
        # Apply the HTTP upload settings only to FrankenPHP. The system PHP CLI
        # uses its own scan directory to load modules for migration and seeding.
        if [[ "$name" == check-collect ]]; then export PHP_INI_SCAN_DIR="$PWD/config"; fi
        exec "$binary" run --config "$root/infra/caddy/$name.Caddyfile" --adapter caddyfile
    ) >"$run_dir/$name.log" 2>&1 &
    pids+=("$!")
}

wait_for_health() {
    local name=$1 origin=$2 pid=$3 startup_budget=45
    # Demo and smoke startup also seed the fictional records and render their PDFs.
    if [[ "$mode" != dev ]]; then startup_budget=120; fi
    local deadline=$((SECONDS + startup_budget))
    until curl --insecure --silent --fail --max-time 1 "$origin/up" >/dev/null; do
        if ((SECONDS >= deadline)) || ! kill -0 "$pid" 2>/dev/null; then
            echo "$name did not become ready. Runtime logs: $run_dir" >&2
            exit 1
        fi
        sleep 0.25
    done
}

start service-desk "$((block + 1))"
# Wait for the first site to initialize the shared TLS authority before another process reads it.
wait_for_health 'Service Desk' "https://127.0.0.1:$((block + 1))" "${pids[0]}"
start check-collect "$((block + 2))" "$((block + 3))"
wait_for_health 'Check Collect' "$check_https" "${pids[1]}"
printf 'Service Desk: https://127.0.0.1:%d\n' "$((block + 1))"
printf 'Check Collect: %s\n' "$check_https"
if [[ -f "$run_dir/check-collect.member-url" ]]; then
    printf 'Member submission: %s\n' "$(<"$run_dir/check-collect.member-url")"
else
    printf 'Member submission requires an active collection location. Seed the local demo data or create a location as an admin.\n'
fi
printf 'Mock external form: https://127.0.0.1:%d/mock-form\n' "$((block + 4))"
if [[ "$mode" == demo ]]; then
    qr="$run_dir/member-qr.svg"
    php "$root/tools/windows/lib/member-qr.php" "$root/apps/check-collect/vendor/autoload.php" \
        "$(<"$run_dir/check-collect.member-url")" >"$qr"
    printf 'Member QR (loopback): %s\n' "$qr"
    printf 'Visitor kiosk: https://127.0.0.1:%d/kiosk\n' "$((block + 1))"
    printf '%s\n' 'Kiosk pairing: Sign in to the Employee console as admin, select the demo workstation and click Issue pairing code. Open the Visitor kiosk, enter the code within 10 minutes and click Pair kiosk.'
    printf '%s\n' 'Service Desk accounts: employee@sd.example.test, admin@sd.example.test'
    printf '%s\n' 'Check Collect accounts: collector@cc.example.test, secretary@cc.example.test, admin@cc.example.test'
    if [[ -t 1 ]]; then
        printf 'Local demo passwords: Service Desk %s, Check Collect %s\n' \
            "${demo_passwords[service-desk]}" "${demo_passwords[check-collect]}"
    fi
fi
printf 'Runtime logs: %s\n' "$run_dir"
wait -n "${pids[@]}"
