#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
if [[ -x "$HOME/.config/herd-lite/bin/php" ]]; then
    export PATH="$HOME/.config/herd-lite/bin:$PATH"
fi
export LARAVEL_PDF_CHROME_BINARY=${LARAVEL_PDF_CHROME_BINARY:-"$HOME/.cache/ms-playwright/chromium_headless_shell-1254/chrome-headless-shell-linux64/chrome-headless-shell"}
export APP_DEMO=true

tools/dev/fetch-assets.sh fonts
mkdir -p artifacts
output=$(mktemp -d "$PWD/artifacts/pdf-smokes.XXXXXX")
uv venv "$output/.venv"
uv pip install --python "$output/.venv/bin/python" 'pymupdf==2.2' 'fonttools==4.69.1'

php tools/dev/pdf-smokes/render.php check-collect "$output"
php tools/dev/pdf-smokes/render.php service-desk "$output"
"$output/.venv/bin/python" tools/dev/pdf-smokes/verify.py "$output"
printf 'Evidence directory: %s\n' "$output"
